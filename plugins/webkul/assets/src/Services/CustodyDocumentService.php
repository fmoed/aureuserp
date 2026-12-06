<?php

namespace Webkul\Asset\Services;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Webkul\Asset\Enums\AssetCondition;
use Webkul\Asset\Enums\AssetSiteUsage;
use Webkul\Asset\Enums\AssetSourceType;
use Webkul\Asset\Enums\AssetStatus;
use Webkul\Asset\Enums\CustodyDocumentStatus;
use Webkul\Asset\Enums\CustodyDocumentType;
use Webkul\Asset\Enums\MovementType;
use Webkul\Asset\Models\Asset;
use Webkul\Asset\Models\AssetCustody;
use Webkul\Asset\Models\AssetMovement;
use Webkul\Asset\Models\AssetSite;
use Webkul\Asset\Models\CustodyDocument;
use Webkul\Asset\Models\CustodyDocumentLine;
use Webkul\Asset\Policies\AssetPolicy;
use Webkul\Asset\Settings\AssetSettings;
use Webkul\Employee\Models\Employee;
use Webkul\Support\Services\SequenceService;
use Webkul\Support\Support\CompanyConsistencyGuard;

class CustodyDocumentService
{
    public const SEQUENCE_CODE = 'assets.custody_document';

    public function nextDocumentNumber(int $companyId): string
    {
        $settings = app(AssetSettings::class);
        $prefix = filled($settings->custody_document_prefix ?? null) ? $settings->custody_document_prefix : 'CUS-';
        $padding = max(3, min(8, (int) ($settings->custody_document_padding ?? 5)));

        $defaults = [
            'name'    => 'Asset Custody Document',
            'prefix'  => $prefix,
            'padding' => $padding,
        ];

        $sequence = SequenceService::ensure(static::SEQUENCE_CODE, $companyId, $defaults);

        $updates = [];
        if ($sequence->prefix !== $prefix) {
            $updates['prefix'] = $prefix;
        }
        if ((int) $sequence->padding !== $padding) {
            $updates['padding'] = $padding;
        }
        if ($updates !== []) {
            $sequence->update($updates);
        }

        do {
            $number = SequenceService::next(static::SEQUENCE_CODE, $companyId, $defaults);
        } while (CustodyDocument::withoutGlobalScopes()->where('company_id', $companyId)->where('number', $number)->exists());

        return $number;
    }

    /**
     * @param  array<string, mixed>  $header
     * @param  array<int, array<string, mixed>>  $lines
     */
    public function createAndConfirm(
        array $header,
        array $lines,
        bool $directRegistration = false,
        ?AssetSourceType $movementSourceType = null,
    ): CustodyDocument {
        return DB::transaction(function () use ($header, $lines, $directRegistration, $movementSourceType): CustodyDocument {
            if ($lines === []) {
                $this->fail('lines', 'document-lines-required');
            }

            $document = CustodyDocument::query()->create([
                ...$header,
                'status' => CustodyDocumentStatus::Draft,
            ]);

            foreach ($lines as $lineData) {
                $document->lines()->create($lineData);
            }

            return $this->confirm(
                $document,
                $header['confirmed_by_user_id'] ?? $header['performed_by_user_id'] ?? Auth::id(),
                $directRegistration,
                $movementSourceType,
            );
        });
    }

    public function confirm(
        CustodyDocument $document,
        ?int $performedByUserId = null,
        bool $directRegistration = false,
        ?AssetSourceType $movementSourceType = null,
    ): CustodyDocument {
        return DB::transaction(function () use ($document, $performedByUserId, $directRegistration, $movementSourceType): CustodyDocument {
            $document = CustodyDocument::withoutGlobalScopes()
                ->whereKey($document->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($document->status !== CustodyDocumentStatus::Draft) {
                $this->fail('status', 'document-already-processed');
            }

            $lines = $document->lines()->orderBy('id')->get();

            if ($lines->isEmpty()) {
                $this->fail('lines', 'document-lines-required');
            }

            $assetIds = $lines->pluck('asset_id')->map(fn ($id): int => (int) $id)->unique()->sort()->values()->all();

            $lockedAssets = Asset::withoutGlobalScopes()
                ->with('product')
                ->whereIn('id', $assetIds)
                ->whereNull('deleted_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if ($lockedAssets->count() !== count($assetIds)) {
                $this->fail('asset', 'asset-not-available');
            }

            $performedBy = $performedByUserId ?? $document->creator_id ?? Auth::id();

            match ($document->type) {
                CustodyDocumentType::Issue    => $this->executeIssue($document, $lines, $lockedAssets, $performedBy, $directRegistration, $movementSourceType),
                CustodyDocumentType::Return   => $this->executeReturn($document, $lines, $lockedAssets, $performedBy),
                CustodyDocumentType::Transfer => $this->executeTransfer($document, $lines, $lockedAssets, $performedBy),
                CustodyDocumentType::WriteOff => $this->executeWriteOff($document, $lines, $lockedAssets, $performedBy),
            };

            $document->allowStateTransition = true;
            $document->update([
                'status'               => CustodyDocumentStatus::Confirmed,
                'confirmed_by_user_id' => $performedBy,
                'confirmed_at'         => now(),
            ]);
            $document->allowStateTransition = false;

            return CustodyDocument::withoutGlobalScopes()
                ->with([
                    'lines',
                    'movements' => fn ($query) => $query->withoutGlobalScopes(),
                ])
                ->findOrFail($document->getKey());
        });
    }

    public function cancel(CustodyDocument $document): CustodyDocument
    {
        return DB::transaction(function () use ($document): CustodyDocument {
            $document = CustodyDocument::withoutGlobalScopes()
                ->whereKey($document->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($document->status !== CustodyDocumentStatus::Draft) {
                $this->fail('status', 'document-immutable');
            }

            $document->allowStateTransition = true;
            $document->update([
                'status' => CustodyDocumentStatus::Cancelled,
            ]);
            $document->allowStateTransition = false;

            return CustodyDocument::withoutGlobalScopes()->findOrFail($document->getKey());
        });
    }

    /**
     * @param  Collection<int, CustodyDocumentLine>  $lines
     * @param  Collection<int, Asset>  $lockedAssets
     */
    protected function executeIssue(
        CustodyDocument $document,
        $lines,
        $lockedAssets,
        ?int $performedBy,
        bool $directRegistration = false,
        ?AssetSourceType $movementSourceType = null,
    ): void {
        $settings = app(AssetSettings::class);
        $companyId = (int) $document->company_id;
        $occurredAt = $document->occurred_at ?? now();
        $attachments = $this->normalizeAttachments($document->attachments);

        $allConsumables = $lines->every(fn (CustodyDocumentLine $line): bool => $lockedAssets->get((int) $line->asset_id)->isConsumable());
        $requireSite = $allConsumables
            ? (bool) $settings->require_site_on_consumable_issue
            : (bool) $settings->require_site_on_custody;

        $this->validateHolder(
            companyId: $companyId,
            employeeId: $document->to_employee_id,
            siteId: $document->to_site_id,
            requireSite: $requireSite,
        );

        $expectedReturnAt = blank($document->to_employee_id) || $allConsumables
            ? null
            : $document->expected_return_at;

        $this->assertExpectedReturnNotBeforeIssued($expectedReturnAt, $occurredAt);

        if (! $allConsumables && $settings->require_expected_return_date && filled($document->to_employee_id) && blank($expectedReturnAt)) {
            $this->fail('expected_return_at', 'expected-return-required');
        }

        $requiresAttachment = $allConsumables
            ? (bool) $settings->require_attachments_on_consumable_issue
            : (bool) $settings->require_attachments_on_custody;

        if ($requiresAttachment && $attachments === []) {
            $this->fail('attachments', 'attachments-required');
        }

        if ($settings->prevent_duplicate_product_custody && filled($document->to_employee_id)) {
            $seenUnitProducts = [];

            foreach ($lines as $line) {
                $asset = $lockedAssets->get((int) $line->asset_id);

                if ($asset->isConsumable()) {
                    continue;
                }

                $productId = (int) $asset->product_id;

                if (! $asset->isQuantityTracked() && isset($seenUnitProducts[$productId])) {
                    $this->fail('employee_id', 'duplicate-product-custody');
                }

                $seenUnitProducts[$productId] = true;

                $alreadyHolds = AssetCustody::withoutGlobalScopes()
                    ->where('company_id', $companyId)
                    ->where('employee_id', $document->to_employee_id)
                    ->where('product_id', $productId)
                    ->when($asset->isQuantityTracked(), fn ($q) => $q->where('asset_id', '!=', $asset->id))
                    ->lockForUpdate()
                    ->exists();

                if ($alreadyHolds) {
                    $this->fail('employee_id', 'duplicate-product-custody');
                }
            }
        }

        $requestedByAsset = $lines->groupBy('asset_id')->map(
            fn ($group): float => round((float) $group->sum('quantity'), 4)
        );

        foreach ($requestedByAsset as $assetId => $totalRequested) {
            $asset = $lockedAssets->get((int) $assetId);

            if (! $directRegistration) {
                $available = (float) $asset->available_quantity;

                if ($asset->status !== AssetStatus::Available || $available <= 0) {
                    $this->fail('asset', 'asset-not-available');
                }

                if ($totalRequested > $available) {
                    $this->fail('quantity', 'insufficient-consumable-quantity', [
                        'requested' => $totalRequested,
                        'available' => $available,
                    ]);
                }
            }
        }

        $holder = [
            'employee_id' => $document->to_employee_id,
            'site_id'     => $document->to_site_id,
        ];

        foreach ($lines as $line) {
            $asset = $lockedAssets->get((int) $line->asset_id);
            $qty = round((float) $line->quantity, 4);
            $conditionOut = $line->condition_after ?? $line->condition_before ?? $asset->condition;
            $fromWarehouseId = $directRegistration ? null : ($document->from_warehouse_id ?? $asset->warehouse_id);
            $lineNote = $line->note ?? $document->note;

            if (! $directRegistration) {
                $remaining = max(0.0, round((float) $asset->available_quantity - $qty, 4));
                $asset->available_quantity = $remaining;
            } else {
                $remaining = 0.0;
                $asset->available_quantity = 0;
            }

            if ($asset->isConsumable()) {
                $asset->update([
                    'available_quantity' => $remaining,
                    'status'             => $remaining <= 0 ? AssetStatus::Consumed : AssetStatus::Available,
                    'warehouse_id'       => $remaining <= 0 ? null : $asset->warehouse_id,
                ]);
            } else {
                $custody = $this->upsertCustodySliceLocked(
                    asset: $asset,
                    employeeId: $document->to_employee_id,
                    siteId: $document->to_site_id,
                    condition: $conditionOut,
                    quantity: $qty,
                    issuedAt: $occurredAt,
                    expectedReturnAt: $expectedReturnAt,
                    documentId: $document->id,
                    note: $lineNote,
                );

                $document->allowStateTransition = true;
                $line->update(['custody_id' => $custody->id]);
                $document->allowStateTransition = false;

                $asset->update([
                    'available_quantity' => $remaining,
                    'status'             => $remaining <= 0 ? AssetStatus::Held : AssetStatus::Available,
                    'condition'          => $asset->isQuantityTracked() ? $asset->condition : $conditionOut,
                    'warehouse_id'       => (! $asset->isQuantityTracked() && $remaining <= 0) ? null : $asset->warehouse_id,
                ]);
            }

            AssetMovement::query()->create([
                'company_id'               => $companyId,
                'asset_id'                 => $asset->id,
                'custody_document_id'      => $document->id,
                'custody_document_line_id' => $line->id,
                'type'                     => MovementType::Issued,
                'quantity'                 => $qty,
                'source_type'              => $movementSourceType,
                'from_warehouse_id'        => $fromWarehouseId,
                'to_employee_id'           => $document->to_employee_id,
                'to_site_id'               => $document->to_site_id,
                'condition'                => $conditionOut,
                'occurred_at'              => $occurredAt,
                'expected_return_at'       => $expectedReturnAt,
                'performed_by_user_id'     => $performedBy,
                'note'                     => $lineNote,
                'attachments'              => $attachments ?: null,
            ]);

            $this->logChatter($asset, 'issued', $holder, $lineNote);
        }
    }

    /**
     * @param  Collection<int, CustodyDocumentLine>  $lines
     * @param  Collection<int, Asset>  $lockedAssets
     */
    protected function executeReturn($document, $lines, $lockedAssets, ?int $performedBy): void
    {
        $settings = app(AssetSettings::class);
        $companyId = (int) $document->company_id;
        $occurredAt = $document->occurred_at ?? now();
        $warehouseId = app(AssetCustodyService::class)->resolveWarehouseId($companyId, $document->to_warehouse_id);
        $attachments = $this->normalizeAttachments($document->attachments);

        if ($settings->require_attachments_on_custody && $attachments === []) {
            $this->fail('attachments', 'attachments-required');
        }

        foreach ($lines as $line) {
            $asset = $lockedAssets->get((int) $line->asset_id);

            if ($asset->isConsumable()) {
                $this->fail('asset', 'asset-not-held');
            }

            $custody = $this->resolveLockedSourceCustody($document, $line, $asset);
            $qty = round((float) $line->quantity, 4);
            $heldQty = (float) $custody->quantity;

            if ($qty > $heldQty) {
                $this->fail('quantity', 'insufficient-consumable-quantity', [
                    'requested' => $qty,
                    'available' => $heldQty,
                ]);
            }

            $this->assertNotBeforeIssued($occurredAt, $custody->issued_at, 'ended_at');

            $conditionIn = $line->condition_after ?? $custody->condition ?? $asset->condition;
            $lineNote = $line->note ?? $document->note;
            $isDamaged = in_array($conditionIn, [AssetCondition::Poor, AssetCondition::Damaged], true);

            if ($isDamaged && blank($lineNote)) {
                $this->fail('return_note', 'return-note-required');
            }

            if ($isDamaged && $settings->require_attachments_on_damage && $attachments === []) {
                $this->fail('attachments', 'damage-attachments-required');
            }

            $fromEmployeeId = $custody->employee_id;
            $fromSiteId = $custody->site_id;
            $remainingHeld = round($heldQty - $qty, 4);

            if ($remainingHeld <= 0) {
                $custody->delete();
            } else {
                $custody->update([
                    'quantity'         => $remainingHeld,
                    'last_document_id' => $document->id,
                ]);
            }

            $previousAvailable = (float) $asset->available_quantity;
            $newAvailable = round($previousAvailable + $qty, 4);
            $mergedCondition = ($asset->isQuantityTracked() && $previousAvailable > 0)
                ? $this->worstCondition($asset->condition, $conditionIn)
                : $conditionIn;

            $asset->update([
                'status'             => AssetStatus::Available,
                'condition'          => $mergedCondition,
                'warehouse_id'       => $warehouseId,
                'available_quantity' => $newAvailable,
            ]);

            AssetMovement::query()->create([
                'company_id'               => $companyId,
                'asset_id'                 => $asset->id,
                'custody_document_id'      => $document->id,
                'custody_document_line_id' => $line->id,
                'type'                     => MovementType::Returned,
                'quantity'                 => $qty,
                'from_employee_id'         => $fromEmployeeId,
                'from_site_id'             => $fromSiteId,
                'to_warehouse_id'          => $warehouseId,
                'condition'                => $conditionIn,
                'occurred_at'              => $occurredAt,
                'performed_by_user_id'     => $performedBy,
                'note'                     => $lineNote,
                'attachments'              => $attachments ?: null,
            ]);

            $holder = ($fromEmployeeId || $fromSiteId)
                ? ['employee_id' => $fromEmployeeId, 'site_id' => $fromSiteId]
                : null;

            $this->logChatter($asset, 'returned', $holder, $lineNote, $conditionIn);
        }
    }

    /**
     * @param  Collection<int, CustodyDocumentLine>  $lines
     * @param  Collection<int, Asset>  $lockedAssets
     */
    protected function executeTransfer($document, $lines, $lockedAssets, ?int $performedBy): void
    {
        $settings = app(AssetSettings::class);
        $companyId = (int) $document->company_id;
        $occurredAt = $document->occurred_at ?? now();
        $attachments = $this->normalizeAttachments($document->attachments);

        $this->validateHolder(
            companyId: $companyId,
            employeeId: $document->to_employee_id,
            siteId: $document->to_site_id,
            requireSite: (bool) $settings->require_site_on_custody,
        );

        $expectedReturnAt = blank($document->to_employee_id) ? null : $document->expected_return_at;
        $this->assertExpectedReturnNotBeforeIssued($expectedReturnAt, $occurredAt);

        if ($settings->require_expected_return_date && filled($document->to_employee_id) && blank($expectedReturnAt)) {
            $this->fail('expected_return_at', 'expected-return-required');
        }

        if ($settings->require_attachments_on_custody && $attachments === []) {
            $this->fail('attachments', 'attachments-required');
        }

        $targetHolder = [
            'employee_id' => $document->to_employee_id,
            'site_id'     => $document->to_site_id,
        ];

        foreach ($lines as $line) {
            $asset = $lockedAssets->get((int) $line->asset_id);

            if ($asset->isConsumable()) {
                $this->fail('asset', 'asset-not-held');
            }

            $custody = $this->resolveLockedSourceCustody($document, $line, $asset);

            if (
                (int) ($custody->employee_id ?? 0) === (int) ($document->to_employee_id ?? 0)
                && (int) ($custody->site_id ?? 0) === (int) ($document->to_site_id ?? 0)
            ) {
                $this->fail(blank($document->to_employee_id) ? 'site_id' : 'employee_id', 'same-holder');
            }

            if ($settings->prevent_duplicate_product_custody && filled($document->to_employee_id) && (int) ($custody->employee_id ?? 0) !== (int) $document->to_employee_id) {
                $alreadyHolds = AssetCustody::withoutGlobalScopes()
                    ->where('company_id', $companyId)
                    ->where('employee_id', $document->to_employee_id)
                    ->where('product_id', $asset->product_id)
                    ->when($asset->isQuantityTracked(), fn ($q) => $q->where('asset_id', '!=', $asset->id))
                    ->lockForUpdate()
                    ->exists();

                if ($alreadyHolds) {
                    $this->fail('employee_id', 'duplicate-product-custody');
                }
            }

            $qty = round((float) $line->quantity, 4);
            $heldQty = (float) $custody->quantity;

            if ($qty > $heldQty) {
                $this->fail('quantity', 'insufficient-consumable-quantity', [
                    'requested' => $qty,
                    'available' => $heldQty,
                ]);
            }

            $this->assertNotBeforeIssued($occurredAt, $custody->issued_at, 'issued_at');

            $conditionAfter = $line->condition_after ?? $custody->condition ?? $asset->condition;

            if ($settings->require_attachments_on_damage && in_array($conditionAfter, [AssetCondition::Poor, AssetCondition::Damaged], true) && $attachments === []) {
                $this->fail('attachments', 'damage-attachments-required');
            }

            $fromEmployeeId = $custody->employee_id;
            $fromSiteId = $custody->site_id;
            $lineNote = $line->note ?? $document->note;
            $remainingHeld = round($heldQty - $qty, 4);

            if ($remainingHeld <= 0) {
                $custody->delete();
            } else {
                $custody->update([
                    'quantity'         => $remainingHeld,
                    'last_document_id' => $document->id,
                ]);
            }

            $targetCustody = $this->upsertCustodySliceLocked(
                asset: $asset,
                employeeId: $document->to_employee_id,
                siteId: $document->to_site_id,
                condition: $conditionAfter,
                quantity: $qty,
                issuedAt: $occurredAt,
                expectedReturnAt: $expectedReturnAt,
                documentId: $document->id,
                note: $lineNote,
            );

            $document->allowStateTransition = true;
            $line->update(['custody_id' => $targetCustody->id]);
            $document->allowStateTransition = false;

            if (! $asset->isQuantityTracked()) {
                $asset->update(['condition' => $conditionAfter]);
            }

            AssetMovement::query()->create([
                'company_id'               => $companyId,
                'asset_id'                 => $asset->id,
                'custody_document_id'      => $document->id,
                'custody_document_line_id' => $line->id,
                'type'                     => MovementType::Transferred,
                'quantity'                 => $qty,
                'from_employee_id'         => $fromEmployeeId,
                'from_site_id'             => $fromSiteId,
                'to_employee_id'           => $document->to_employee_id,
                'to_site_id'               => $document->to_site_id,
                'condition'                => $conditionAfter,
                'occurred_at'              => $occurredAt,
                'expected_return_at'       => $expectedReturnAt,
                'performed_by_user_id'     => $performedBy,
                'note'                     => $lineNote,
                'attachments'              => $attachments ?: null,
            ]);

            $this->logChatter($asset, 'transferred', $targetHolder, $lineNote);
        }
    }

    /**
     * @param  Collection<int, CustodyDocumentLine>  $lines
     * @param  Collection<int, Asset>  $lockedAssets
     */
    protected function executeWriteOff($document, $lines, $lockedAssets, ?int $performedBy): void
    {
        $settings = app(AssetSettings::class);
        $companyId = (int) $document->company_id;
        $occurredAt = $document->occurred_at ?? now();
        $attachments = $this->normalizeAttachments($document->attachments);

        $targetStatus = $document->write_off_reason === AssetStatus::Lost
            ? AssetStatus::Lost
            : AssetStatus::Scrapped;

        $movementType = $targetStatus === AssetStatus::Lost
            ? MovementType::Lost
            : MovementType::Scrapped;

        $chatterKey = $targetStatus === AssetStatus::Lost ? 'lost' : 'scrapped';

        if ($settings->require_attachments_on_termination && $attachments === []) {
            $this->fail('attachments', 'termination-attachments-required');
        }

        if ($movementType === MovementType::Scrapped && $settings->require_attachments_on_damage && $attachments === []) {
            $this->fail('attachments', 'damage-attachments-required');
        }

        if ($settings->restrict_termination_to_managers && Auth::check()) {
            $user = Auth::user();
            $totalWriteOffCost = 0.0;

            foreach ($lines as $line) {
                $asset = $lockedAssets->get((int) $line->asset_id);
                $unitCost = (float) ($asset->unit_cost ?? $asset->cost ?? 0);
                $totalWriteOffCost += round($unitCost * (float) $line->quantity, 4);

                if (! $user->can('delete_asset_asset') && ! $user->can('delete_asset_custody::document')) {
                    $this->fail('status', 'termination-manager-required');
                }
            }

            if (! AssetPolicy::passesTerminationGovernance($user, $totalWriteOffCost)) {
                $this->fail('status', 'termination-manager-required');
            }
        }

        foreach ($lines as $line) {
            $asset = $lockedAssets->get((int) $line->asset_id);

            if (! in_array($asset->status, [AssetStatus::Available, AssetStatus::Held], true)) {
                $this->fail('status', 'terminal');
            }

            $qty = round((float) $line->quantity, 4);
            $lineNote = $line->note ?? $document->note;
            $fromWarehouseId = null;
            $fromEmployeeId = null;
            $fromSiteId = null;

            $isFromCustody = filled($line->custody_id)
                || filled($document->from_employee_id)
                || filled($document->from_site_id)
                || ($asset->status === AssetStatus::Held && (float) $asset->available_quantity <= 0);

            if ($isFromCustody) {
                $custody = $this->resolveLockedSourceCustody($document, $line, $asset);
                $heldQty = (float) $custody->quantity;

                if ($qty > $heldQty) {
                    $this->fail('quantity', 'insufficient-consumable-quantity', [
                        'requested' => $qty,
                        'available' => $heldQty,
                    ]);
                }

                $this->assertNotBeforeIssued($occurredAt, $custody->issued_at, 'ended_at');

                $fromEmployeeId = $custody->employee_id;
                $fromSiteId = $custody->site_id;
                $baseCondition = $custody->condition;
                $remainingHeld = round($heldQty - $qty, 4);

                if ($remainingHeld <= 0) {
                    $custody->delete();
                } else {
                    $custody->update([
                        'quantity'         => $remainingHeld,
                        'last_document_id' => $document->id,
                    ]);
                }
            } else {
                $available = (float) $asset->available_quantity;

                if ($qty > $available || $available <= 0) {
                    $this->fail('quantity', 'insufficient-consumable-quantity', [
                        'requested' => $qty,
                        'available' => $available,
                    ]);
                }

                $fromWarehouseId = $document->from_warehouse_id ?? $asset->warehouse_id;
                $baseCondition = $asset->condition;
                $asset->available_quantity = max(0.0, round($available - $qty, 4));
            }

            $condition = $movementType === MovementType::Scrapped ? AssetCondition::Damaged : $baseCondition;
            $remainingAvailable = (float) $asset->available_quantity;
            $remainingCustodyTotal = (float) AssetCustody::withoutGlobalScopes()
                ->where('asset_id', $asset->id)
                ->sum('quantity');

            if ($remainingAvailable <= 0 && $remainingCustodyTotal <= 0) {
                $asset->update([
                    'status'             => $targetStatus,
                    'condition'          => $asset->isQuantityTracked() ? $asset->condition : $condition,
                    'warehouse_id'       => null,
                    'available_quantity' => 0,
                ]);
            } else {
                $asset->update([
                    'status'             => $remainingAvailable > 0 ? AssetStatus::Available : AssetStatus::Held,
                    'available_quantity' => $remainingAvailable,
                ]);
            }

            AssetMovement::query()->create([
                'company_id'               => $companyId,
                'asset_id'                 => $asset->id,
                'custody_document_id'      => $document->id,
                'custody_document_line_id' => $line->id,
                'type'                     => $movementType,
                'quantity'                 => $qty,
                'from_warehouse_id'        => $fromWarehouseId,
                'from_employee_id'         => $fromEmployeeId,
                'from_site_id'             => $fromSiteId,
                'condition'                => $condition,
                'occurred_at'              => $occurredAt,
                'performed_by_user_id'     => $performedBy,
                'note'                     => $lineNote,
                'attachments'              => $attachments ?: null,
            ]);

            $holder = ($fromEmployeeId || $fromSiteId)
                ? ['employee_id' => $fromEmployeeId, 'site_id' => $fromSiteId]
                : null;

            $this->logChatter($asset, $chatterKey, $holder, $lineNote);
        }
    }

    protected function resolveLockedSourceCustody(
        CustodyDocument $document,
        CustodyDocumentLine $line,
        Asset $asset,
    ): AssetCustody {
        if (filled($line->custody_id)) {
            $custody = AssetCustody::withoutGlobalScopes()
                ->whereKey($line->custody_id)
                ->where('asset_id', $asset->id)
                ->lockForUpdate()
                ->first();

            if ($custody) {
                return $custody;
            }
        }

        $query = AssetCustody::withoutGlobalScopes()
            ->where('company_id', $asset->company_id)
            ->where('asset_id', $asset->id);

        $fromEmployeeId = $document->from_employee_id;
        $fromSiteId = $line->from_site_id ?? $document->from_site_id;

        if (filled($fromEmployeeId) || filled($fromSiteId)) {
            $query
                ->when($fromEmployeeId, fn ($q) => $q->where('employee_id', $fromEmployeeId), fn ($q) => $q->whereNull('employee_id'))
                ->when($fromSiteId, fn ($q) => $q->where('site_id', $fromSiteId));
        }

        $matches = $query->lockForUpdate()->get();

        if ($matches->isEmpty()) {
            $this->fail('asset', 'asset-not-held');
        }

        if ($matches->count() > 1 && blank($line->custody_id) && blank($fromEmployeeId) && blank($fromSiteId)) {
            $this->fail('custody_id', 'ambiguous-custody-holder');
        }

        return $matches->first();
    }

    protected function upsertCustodySliceLocked(
        Asset $asset,
        ?int $employeeId,
        ?int $siteId,
        AssetCondition $condition,
        float $quantity,
        mixed $issuedAt,
        mixed $expectedReturnAt,
        int $documentId,
        ?string $note,
    ): AssetCustody {
        $existing = AssetCustody::withoutGlobalScopes()
            ->where('company_id', $asset->company_id)
            ->where('asset_id', $asset->id)
            ->where('condition', $condition)
            ->when($employeeId, fn ($q) => $q->where('employee_id', $employeeId), fn ($q) => $q->whereNull('employee_id'))
            ->when($siteId, fn ($q) => $q->where('site_id', $siteId), fn ($q) => $q->whereNull('site_id'))
            ->lockForUpdate()
            ->first();

        if ($existing) {
            $existing->update([
                'quantity'           => round((float) $existing->quantity + $quantity, 4),
                'issued_at'          => $issuedAt,
                'expected_return_at' => $expectedReturnAt ?? $existing->expected_return_at,
                'last_document_id'   => $documentId,
                'note'               => filled($note) ? $note : $existing->note,
            ]);

            return $existing;
        }

        return AssetCustody::query()->create([
            'company_id'         => $asset->company_id,
            'asset_id'           => $asset->id,
            'product_id'         => $asset->product_id,
            'employee_id'        => $employeeId,
            'site_id'            => $siteId,
            'condition'          => $condition,
            'quantity'           => $quantity,
            'issued_at'          => $issuedAt,
            'expected_return_at' => $expectedReturnAt,
            'last_document_id'   => $documentId,
            'note'               => $note,
        ]);
    }

    public function validateHolder(int $companyId, ?int $employeeId, ?int $siteId, ?bool $requireSite = null): void
    {
        if (blank($employeeId) && blank($siteId)) {
            $this->fail('employee_id', 'employee-required');
        }

        $settings = app(AssetSettings::class);
        $requireSite ??= (bool) $settings->require_site_on_custody;

        if (blank($employeeId) && filled($siteId) && ! $settings->enable_site_assets) {
            $this->fail('site_id', 'site-assets-disabled');
        }

        if (filled($employeeId)) {
            CompanyConsistencyGuard::assert(
                $companyId,
                [['employee_id' => (int) $employeeId]],
                ['employee_id' => Employee::class],
            );

            $employee = Employee::withoutGlobalScopes()
                ->withTrashed()
                ->whereKey($employeeId)
                ->lockForUpdate()
                ->first();

            if (! $employee) {
                $this->fail('employee_id', 'employee-required');
            }

            if ($employee->trashed() || ! $employee->is_active) {
                $this->fail('employee_id', 'employee-inactive');
            }

            if ($requireSite && blank($siteId)) {
                $this->fail('site_id', 'site-required');
            }
        }

        if (filled($siteId)) {
            CompanyConsistencyGuard::assert(
                $companyId,
                [['site_id' => (int) $siteId]],
                ['site_id' => AssetSite::class],
            );

            $site = AssetSite::withoutGlobalScopes()->withTrashed()->find($siteId);

            if (! $site) {
                $this->fail('site_id', 'site-required');
            }

            if ($site->trashed() || ! $site->is_active) {
                $this->fail('site_id', 'site-inactive');
            }

            if (blank($employeeId) && $site->usage_type !== AssetSiteUsage::AssetLocation) {
                $this->fail('site_id', 'fixed-asset-requires-asset-location-site');
            }

            if (filled($employeeId) && $site->usage_type !== AssetSiteUsage::CustodyZone) {
                $this->fail('site_id', 'custody-requires-custody-zone-site');
            }
        }
    }

    protected function worstCondition(AssetCondition $first, AssetCondition $second): AssetCondition
    {
        $rank = [
            AssetCondition::New->value     => 1,
            AssetCondition::Good->value    => 2,
            AssetCondition::Fair->value    => 3,
            AssetCondition::Poor->value    => 4,
            AssetCondition::Damaged->value => 5,
        ];

        return ($rank[$second->value] ?? 1) >= ($rank[$first->value] ?? 1) ? $second : $first;
    }

    /**
     * @return array<int, string>
     */
    public function normalizeAttachments(mixed $attachments): array
    {
        if (blank($attachments)) {
            return [];
        }

        if (is_string($attachments)) {
            $decoded = json_decode($attachments, true);
            $attachments = is_array($decoded) ? $decoded : [$attachments];
        }

        return array_values(array_filter((array) $attachments, fn ($item) => filled($item)));
    }

    /**
     * @param  array{employee_id?: int|null, site_id?: int|null}|null  $holder
     */
    protected function logChatter(
        Asset $asset,
        string $event,
        ?array $holder = null,
        ?string $note = null,
        ?AssetCondition $condition = null,
    ): void {
        $message = __("assets::services/asset-custody.chatter.{$event}", [
            'holder'    => $holder ? $this->holderLabel($holder) : '',
            'condition' => $condition?->getLabel() ?? '',
        ]);

        if (filled($note)) {
            $message .= '<br>'.nl2br(e($note));
        }

        $asset->addMessage([
            'body' => $message,
            'type' => 'comment',
        ]);
    }

    /**
     * @param  array{employee_id?: int|null, site_id?: int|null}  $holder
     */
    protected function holderLabel(array $holder): string
    {
        $employee = filled($holder['employee_id'] ?? null)
            ? Employee::withoutGlobalScopes()->whereKey($holder['employee_id'])->value('name')
            : null;

        $site = filled($holder['site_id'] ?? null)
            ? (AssetSite::withoutGlobalScopes()->whereKey($holder['site_id'])->value('full_name')
                ?? AssetSite::withoutGlobalScopes()->whereKey($holder['site_id'])->value('name'))
            : null;

        if ($employee && $site) {
            return "{$employee} — {$site}";
        }

        return $employee ?: ($site ?: '');
    }

    protected function assertNotBeforeIssued(mixed $endedAt, mixed $issuedAt, string $field = 'ended_at'): void
    {
        if (blank($endedAt) || blank($issuedAt)) {
            return;
        }

        if (Carbon::parse($endedAt)->lt(Carbon::parse($issuedAt))) {
            $this->fail($field, 'ended-before-issued');
        }
    }

    protected function assertExpectedReturnNotBeforeIssued(mixed $expectedReturnAt, mixed $issuedAt): void
    {
        if (blank($expectedReturnAt) || blank($issuedAt)) {
            return;
        }

        if (Carbon::parse($expectedReturnAt)->startOfDay()->lt(Carbon::parse($issuedAt)->startOfDay())) {
            $this->fail('expected_return_at', 'expected-return-before-issued');
        }
    }

    protected function fail(string $field, string $key, array $replace = []): never
    {
        $message = __('assets::services/asset-custody.'.$key, $replace);

        $messages = [
            $field => $message,
        ];

        if (str_contains($field, 'attachments')) {
            $messages['attachments'] = $message;
            $messages['return_attachments'] = $message;
            $messages['issue_attachments'] = $message;
        }

        throw ValidationException::withMessages($messages);
    }
}
