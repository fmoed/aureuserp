<?php

namespace Webkul\Asset\Services;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Webkul\Asset\Enums\AssetCondition;
use Webkul\Asset\Enums\AssetSiteUsage;
use Webkul\Asset\Enums\AssetSourceType;
use Webkul\Asset\Enums\AssetStatus;
use Webkul\Asset\Enums\CustodyDocumentType;
use Webkul\Asset\Models\Asset;
use Webkul\Asset\Models\AssetCustody;
use Webkul\Asset\Models\AssetMovement;
use Webkul\Asset\Models\AssetProduct;
use Webkul\Asset\Models\AssetSite;
use Webkul\Asset\Models\AssetWarehouse;
use Webkul\Asset\Settings\AssetSettings;
use Webkul\Support\Services\SequenceService;
use Webkul\Support\Support\CompanyConsistencyGuard;

class AssetCustodyService
{
    public const SEQUENCE_CODE = 'assets.asset_tag';

    public function __construct(
        protected CustodyDocumentService $documentService,
    ) {}

    public function nextAssetTag(int $companyId): string
    {
        $settings = app(AssetSettings::class);
        $padding = max(3, min(8, (int) ($settings->tag_padding ?? 5)));

        $defaults = [
            'name'    => 'Company Asset Tag',
            'prefix'  => $settings->tag_prefix,
            'padding' => $padding,
        ];

        $sequence = SequenceService::ensure(static::SEQUENCE_CODE, $companyId, $defaults);

        $updates = [];
        if ($sequence->prefix !== $settings->tag_prefix) {
            $updates['prefix'] = $settings->tag_prefix;
        }
        if ((int) $sequence->padding !== $padding) {
            $updates['padding'] = $padding;
        }
        if ($updates !== []) {
            $sequence->update($updates);
        }

        do {
            $tag = SequenceService::next(static::SEQUENCE_CODE, $companyId, $defaults);
        } while (Asset::withTrashed()->where('company_id', $companyId)->where('asset_tag', $tag)->exists());

        return $tag;
    }

    /**
     * Register a single asset or batch, optionally issuing it immediately into custody via a CustodyDocument.
     *
     * @param  array<string, mixed>  $data
     */
    public function register(array $data): Asset
    {
        return DB::transaction(function () use ($data): Asset {
            $placement = $data['initial_placement'] ?? null;
            $directEmployeeId = $data['current_employee_id'] ?? $data['employee_id'] ?? null;
            $directSiteId = $data['current_site_id'] ?? $data['site_id'] ?? null;

            if ($placement === null) {
                if (blank($data['warehouse_id'] ?? null) && (filled($directEmployeeId) || filled($directSiteId))) {
                    $placement = filled($directEmployeeId) ? 'employee_custody' : 'site_asset';
                } else {
                    $placement = 'warehouse';
                }
            }

            $attachments = $this->normalizeAttachments($data['initial_attachments'] ?? $data['attachments'] ?? null);
            $occurredAt = $data['issued_at'] ?? $data['occurred_at'] ?? now();
            $expectedReturnAt = $data['expected_return_at'] ?? null;
            $custodyNote = $data['custody_note'] ?? $data['note'] ?? null;
            $sourceType = $data['source_type'] ?? AssetSourceType::Manual;

            unset(
                $data['initial_placement'],
                $data['current_employee_id'],
                $data['employee_id'],
                $data['current_site_id'],
                $data['site_id'],
                $data['issued_at'],
                $data['occurred_at'],
                $data['expected_return_at'],
                $data['custody_note'],
                $data['initial_attachments'],
                $data['attachments'],
                $data['source_type'],
            );

            if ($placement === 'warehouse') {
                $asset = new Asset([
                    ...$data,
                    'status' => AssetStatus::Available,
                ]);
                $asset->initialSourceType = $sourceType;
                $asset->initialAttachments = $attachments ?: null;
                $asset->save();

                return $asset->fresh();
            }

            $asset = new Asset([
                ...$data,
                'warehouse_id' => null,
                'status'       => AssetStatus::Held,
            ]);
            $asset->initialSourceType = $sourceType;
            $asset->initialAttachments = $attachments ?: null;
            $asset->save();

            $holder = $this->resolvePlacementHolder(
                companyId: (int) $asset->company_id,
                placement: $placement,
                employeeId: $directEmployeeId,
                siteId: $directSiteId,
            );

            $this->documentService->createAndConfirm(
                header: [
                    'company_id'           => $asset->company_id,
                    'type'                 => CustodyDocumentType::Issue,
                    'source'               => 'quick_action',
                    'from_warehouse_id'    => null,
                    'to_employee_id'       => $holder['employee_id'],
                    'to_site_id'           => $holder['site_id'],
                    'occurred_at'          => $occurredAt,
                    'expected_return_at'   => $expectedReturnAt,
                    'note'                 => $custodyNote,
                    'attachments'          => $attachments ?: null,
                    'creator_id'           => $asset->creator_id ?? Auth::id(),
                    'confirmed_by_user_id' => $asset->creator_id ?? Auth::id(),
                ],
                lines: [[
                    'asset_id'         => $asset->id,
                    'product_id'       => $asset->product_id,
                    'quantity'         => $asset->initial_quantity ?? 1,
                    'condition_before' => $asset->condition,
                    'condition_after'  => $asset->condition,
                    'unit_cost'        => $asset->unit_cost ?? $asset->cost,
                    'note'             => $custodyNote,
                ]],
                directRegistration: true,
                movementSourceType: $sourceType,
            );

            return $asset->fresh();
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function issue(Asset $asset, array $data): AssetMovement
    {
        return DB::transaction(function () use ($asset, $data): AssetMovement {
            $asset = $this->lockAsset($asset);
            $settings = app(AssetSettings::class);
            $isConsumable = $asset->isConsumable();
            $isQuantityTracked = $asset->isQuantityTracked();

            if ($asset->status !== AssetStatus::Available || (float) $asset->available_quantity <= 0) {
                $this->fail('asset', 'asset-not-available');
            }

            $recipients = $this->resolveIssueRecipients($asset, $data, $isQuantityTracked, $isConsumable);

            $quantityPerRecipient = 1.0;

            if ($isQuantityTracked) {
                $defaultQty = $isConsumable ? max(1, (int) ($settings->default_consumable_issue_quantity ?? 1)) : 1;
                $quantityPerRecipient = filled($data['quantity'] ?? null)
                    ? (float) $data['quantity']
                    : (float) $defaultQty;

                if ($quantityPerRecipient <= 0) {
                    $this->fail('quantity', 'quantity-must-be-positive');
                }
            }

            $totalRequested = round($quantityPerRecipient * count($recipients), 4);
            $available = (float) $asset->available_quantity;

            if ($totalRequested > $available) {
                $this->fail('quantity', 'insufficient-consumable-quantity', [
                    'requested' => $totalRequested,
                    'available' => $available,
                ]);
            }

            $occurredAt = $data['issued_at'] ?? $data['occurred_at'] ?? now();
            $expectedReturnAt = $data['expected_return_at'] ?? null;
            $conditionOut = $this->resolveCondition($data['condition_out'] ?? $data['condition'] ?? null, $asset->condition);
            $note = $data['note'] ?? $data['issue_note'] ?? null;
            $attachments = $this->normalizeAttachments($data['attachments'] ?? $data['issue_attachments'] ?? null);
            $performedBy = $data['issued_by_user_id'] ?? $data['performed_by_user_id'] ?? Auth::id();

            $lastMovement = null;

            foreach ($recipients as $recipient) {
                $doc = $this->documentService->createAndConfirm(
                    header: [
                        'company_id'           => $asset->company_id,
                        'type'                 => CustodyDocumentType::Issue,
                        'source'               => 'quick_action',
                        'from_warehouse_id'    => $asset->warehouse_id,
                        'to_employee_id'       => $recipient['employee_id'],
                        'to_site_id'           => $recipient['site_id'],
                        'occurred_at'          => $occurredAt,
                        'expected_return_at'   => $expectedReturnAt,
                        'note'                 => $note,
                        'attachments'          => $attachments ?: null,
                        'creator_id'           => $performedBy,
                        'confirmed_by_user_id' => $performedBy,
                    ],
                    lines: [[
                        'asset_id'         => $asset->id,
                        'product_id'       => $asset->product_id,
                        'quantity'         => $quantityPerRecipient,
                        'condition_before' => $asset->condition,
                        'condition_after'  => $conditionOut,
                        'unit_cost'        => $asset->unit_cost ?? $asset->cost,
                        'note'             => $note,
                    ]],
                );

                $lastMovement = $doc->movements->last();
            }

            return $lastMovement;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function transfer(Asset|AssetCustody $subject, array $data): AssetMovement
    {
        return DB::transaction(function () use ($subject, $data): AssetMovement {
            [$asset, $custody] = $this->resolveAssetAndCustody($subject, $data['custody_id'] ?? null);

            $holder = $this->resolveTargetHolder((int) $asset->company_id, $data);
            $qty = $asset->isQuantityTracked() && filled($data['quantity'] ?? null)
                ? (float) $data['quantity']
                : (float) $custody->quantity;

            if ($qty <= 0) {
                $this->fail('quantity', 'quantity-must-be-positive');
            }

            $occurredAt = $data['issued_at'] ?? $data['occurred_at'] ?? now();
            $condition = $this->resolveCondition(
                $data['condition_in'] ?? $data['condition_out'] ?? $data['condition'] ?? null,
                $custody->condition ?? $asset->condition,
            );
            $note = $data['note'] ?? $data['issue_note'] ?? $data['return_note'] ?? null;
            $performedBy = $data['performed_by_user_id'] ?? $data['issued_by_user_id'] ?? Auth::id();

            $mergedAttachments = array_values(array_unique(array_filter(array_merge(
                (array) ($data['return_attachments'] ?? []),
                (array) ($data['issue_attachments'] ?? []),
                (array) ($data['attachments'] ?? []),
            ))));
            $attachments = $this->normalizeAttachments($mergedAttachments ?: null);

            $doc = $this->documentService->createAndConfirm(
                header: [
                    'company_id'           => $asset->company_id,
                    'type'                 => CustodyDocumentType::Transfer,
                    'source'               => 'quick_action',
                    'from_employee_id'     => $custody->employee_id,
                    'from_site_id'         => $custody->site_id,
                    'to_employee_id'       => $holder['employee_id'],
                    'to_site_id'           => $holder['site_id'],
                    'occurred_at'          => $occurredAt,
                    'expected_return_at'   => $data['expected_return_at'] ?? null,
                    'note'                 => $note,
                    'attachments'          => $attachments ?: null,
                    'creator_id'           => $performedBy,
                    'confirmed_by_user_id' => $performedBy,
                ],
                lines: [[
                    'asset_id'         => $asset->id,
                    'product_id'       => $asset->product_id,
                    'custody_id'       => $custody->id,
                    'from_site_id'     => $custody->site_id,
                    'quantity'         => $qty,
                    'condition_before' => $custody->condition,
                    'condition_after'  => $condition,
                    'unit_cost'        => $asset->unit_cost ?? $asset->cost,
                    'note'             => $note,
                ]],
            );

            return $doc->movements->last();
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function return(Asset|AssetCustody $subject, array $data): AssetMovement
    {
        return DB::transaction(function () use ($subject, $data): AssetMovement {
            [$asset, $custody] = $this->resolveAssetAndCustody($subject, $data['custody_id'] ?? null);

            $qty = $asset->isQuantityTracked() && filled($data['quantity'] ?? null)
                ? (float) $data['quantity']
                : (float) $custody->quantity;

            if ($qty <= 0) {
                $this->fail('quantity', 'quantity-must-be-positive');
            }

            $endedAt = $data['ended_at'] ?? $data['occurred_at'] ?? now();
            $conditionIn = $this->resolveCondition(
                $data['condition_in'] ?? $data['condition'] ?? null,
                $custody->condition ?? $asset->condition,
            );
            $note = $data['return_note'] ?? $data['note'] ?? null;
            $attachments = $this->normalizeAttachments($data['attachments'] ?? $data['return_attachments'] ?? null);
            $performedBy = $data['performed_by_user_id'] ?? $data['ended_by_user_id'] ?? Auth::id();
            $warehouseId = $this->resolveWarehouseId((int) $asset->company_id, $data['warehouse_id'] ?? $asset->warehouse_id);

            $doc = $this->documentService->createAndConfirm(
                header: [
                    'company_id'           => $asset->company_id,
                    'type'                 => CustodyDocumentType::Return,
                    'source'               => 'quick_action',
                    'from_employee_id'     => $custody->employee_id,
                    'from_site_id'         => $custody->site_id,
                    'to_warehouse_id'      => $warehouseId,
                    'occurred_at'          => $endedAt,
                    'note'                 => $note,
                    'attachments'          => $attachments ?: null,
                    'creator_id'           => $performedBy,
                    'confirmed_by_user_id' => $performedBy,
                ],
                lines: [[
                    'asset_id'         => $asset->id,
                    'product_id'       => $asset->product_id,
                    'custody_id'       => $custody->id,
                    'from_site_id'     => $custody->site_id,
                    'quantity'         => $qty,
                    'condition_before' => $custody->condition,
                    'condition_after'  => $conditionIn,
                    'unit_cost'        => $asset->unit_cost ?? $asset->cost,
                    'note'             => $note,
                ]],
            );

            return $doc->movements->last();
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function scrap(Asset|AssetCustody $subject, array $data = []): AssetMovement
    {
        return $this->writeOff($subject, AssetStatus::Scrapped, $data);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function markLost(Asset|AssetCustody $subject, array $data = []): AssetMovement
    {
        return $this->writeOff($subject, AssetStatus::Lost, $data);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function writeOff(Asset|AssetCustody $subject, AssetStatus $reason, array $data): AssetMovement
    {
        return DB::transaction(function () use ($subject, $reason, $data): AssetMovement {
            $custody = null;

            if ($subject instanceof AssetCustody) {
                $custody = AssetCustody::withoutGlobalScopes()->whereKey($subject->getKey())->lockForUpdate()->firstOrFail();
                $asset = $this->lockAsset($custody->asset);
            } else {
                $asset = $this->lockAsset($subject);

                if (filled($data['custody_id'] ?? null)) {
                    $custody = AssetCustody::withoutGlobalScopes()
                        ->whereKey($data['custody_id'])
                        ->where('asset_id', $asset->id)
                        ->lockForUpdate()
                        ->firstOrFail();
                } elseif ((float) $asset->available_quantity <= 0 && $asset->status === AssetStatus::Held) {
                    $custodies = AssetCustody::withoutGlobalScopes()
                        ->where('asset_id', $asset->id)
                        ->lockForUpdate()
                        ->get();

                    if ($custodies->count() === 1) {
                        $custody = $custodies->first();
                    } elseif ($custodies->count() > 1) {
                        $this->fail('custody_id', 'ambiguous-custody-holder');
                    }
                }
            }

            if (! in_array($asset->status, [AssetStatus::Available, AssetStatus::Held], true)) {
                $this->fail('status', 'terminal');
            }

            $defaultQty = $custody ? (float) $custody->quantity : (float) $asset->available_quantity;
            $qty = ($asset->isQuantityTracked() && filled($data['quantity'] ?? null))
                ? (float) $data['quantity']
                : $defaultQty;

            if ($qty <= 0) {
                $this->fail('quantity', 'quantity-must-be-positive');
            }

            $endedAt = $data['ended_at'] ?? $data['occurred_at'] ?? now();
            $note = $data['note'] ?? $data['return_note'] ?? null;
            $attachments = $this->normalizeAttachments($data['attachments'] ?? $data['return_attachments'] ?? null);
            $performedBy = $data['performed_by_user_id'] ?? $data['ended_by_user_id'] ?? Auth::id();

            $doc = $this->documentService->createAndConfirm(
                header: [
                    'company_id'           => $asset->company_id,
                    'type'                 => CustodyDocumentType::WriteOff,
                    'write_off_reason'     => $reason,
                    'source'               => 'quick_action',
                    'from_warehouse_id'    => $custody ? null : $asset->warehouse_id,
                    'from_employee_id'     => $custody?->employee_id,
                    'from_site_id'         => $custody?->site_id,
                    'occurred_at'          => $endedAt,
                    'note'                 => $note,
                    'attachments'          => $attachments ?: null,
                    'creator_id'           => $performedBy,
                    'confirmed_by_user_id' => $performedBy,
                ],
                lines: [[
                    'asset_id'         => $asset->id,
                    'product_id'       => $asset->product_id,
                    'custody_id'       => $custody?->id,
                    'from_site_id'     => $custody?->site_id,
                    'quantity'         => $qty,
                    'condition_before' => $custody?->condition ?? $asset->condition,
                    'condition_after'  => $reason === AssetStatus::Scrapped ? AssetCondition::Damaged : ($custody?->condition ?? $asset->condition),
                    'unit_cost'        => $asset->unit_cost ?? $asset->cost,
                    'note'             => $note,
                ]],
            );

            return $doc->movements->last();
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return Collection<int, Asset>
     */
    public function bulkRegister(array $data): Collection
    {
        return DB::transaction(function () use ($data): Collection {
            $settings = app(AssetSettings::class);
            $companyId = (int) ($data['company_id'] ?? current_company_id() ?? 0);

            if ($companyId === 0) {
                $this->fail('company_id', 'company-required');
            }

            $productId = $data['product_id'] ?? null;

            if (blank($productId)) {
                $this->fail('product_id', 'product-required');
            }

            CompanyConsistencyGuard::assert(
                $companyId,
                [['product_id' => (int) $productId]],
                ['product_id' => AssetProduct::class],
            );

            $product = AssetProduct::withoutGlobalScopes()
                ->whereKey($productId)
                ->where('company_id', $companyId)
                ->where('is_active', true)
                ->whereNull('deleted_at')
                ->first();

            if (! $product) {
                $this->fail('product_id', 'product-required');
            }

            if ($product->isQuantityTracked()) {
                $this->fail('product_id', 'bulk-unit-only');
            }

            $mode = $this->bulkMode($data);
            $rows = $this->bulkRows($data, $mode, $settings);

            $this->assertBulkUniqueness($companyId, $rows);

            $condition = $this->resolveCondition(
                $data['condition'] ?? null,
                AssetCondition::tryFrom((string) $settings->default_condition) ?? AssetCondition::New,
            );

            $placement = $data['initial_placement'] ?? 'warehouse';
            $warehouseId = null;
            $holder = null;
            $occurredAt = $data['issued_at'] ?? $data['occurred_at'] ?? now();
            $expectedReturnAt = $data['expected_return_at'] ?? null;
            $attachments = $this->normalizeAttachments($data['attachments'] ?? null);

            if (in_array($placement, ['site_asset', 'employee_custody'], true)) {
                $holder = $this->resolvePlacementHolder(
                    companyId: $companyId,
                    placement: $placement,
                    employeeId: $data['current_employee_id'] ?? $data['employee_id'] ?? null,
                    siteId: $data['current_site_id'] ?? $data['site_id'] ?? null,
                );

                if ($placement === 'employee_custody' && $settings->prevent_duplicate_product_custody && filled($holder['employee_id']) && count($rows) > 1) {
                    $this->fail('employee_id', 'duplicate-product-custody');
                }
            } else {
                $warehouseId = $this->resolveWarehouseId($companyId, $data['warehouse_id'] ?? null);
            }

            $cost = filled($data['cost'] ?? null) && (float) $data['cost'] > 0 ? $data['cost'] : $product->cost;
            $sharedNote = $data['note'] ?? null;
            $creatorId = Auth::id();

            $assets = new Collection;
            $docLines = [];

            foreach ($rows as $row) {
                $rowCondition = filled($row['condition'] ?? null)
                    ? $this->resolveCondition($row['condition'], $condition)
                    : $condition;
                $rowNote = filled($row['note'] ?? null) ? $row['note'] : $sharedNote;

                $asset = new Asset([
                    'company_id'           => $companyId,
                    'product_id'           => (int) $productId,
                    'status'               => $holder ? AssetStatus::Held : AssetStatus::Available,
                    'warehouse_id'         => $warehouseId,
                    'asset_tag'            => $row['asset_tag'],
                    'serial_no'            => $row['serial_no'],
                    'secondary_serial_no'  => $row['secondary_serial_no'],
                    'condition'            => $rowCondition,
                    'accounting_treatment' => $data['accounting_treatment'] ?? null,
                    'purchase_date'        => $data['purchase_date'] ?? null,
                    'warranty_until'       => $data['warranty_until'] ?? null,
                    'cost'                 => $cost,
                    'note'                 => $rowNote,
                    'creator_id'           => $creatorId,
                ]);

                $asset->initialSourceType = AssetSourceType::Bulk;
                $asset->initialAttachments = $attachments ?: null;
                $asset->save();

                $assets->push($asset);

                if ($holder) {
                    $docLines[] = [
                        'asset_id'         => $asset->id,
                        'product_id'       => $asset->product_id,
                        'quantity'         => 1,
                        'condition_before' => $asset->condition,
                        'condition_after'  => $asset->condition,
                        'unit_cost'        => $asset->unit_cost ?? $asset->cost,
                        'note'             => $rowNote,
                    ];
                }
            }

            if ($holder && $docLines !== []) {
                $this->documentService->createAndConfirm(
                    header: [
                        'company_id'           => $companyId,
                        'type'                 => CustodyDocumentType::Issue,
                        'source'               => 'quick_action',
                        'from_warehouse_id'    => null,
                        'to_employee_id'       => $holder['employee_id'],
                        'to_site_id'           => $holder['site_id'],
                        'occurred_at'          => $occurredAt,
                        'expected_return_at'   => $expectedReturnAt,
                        'note'                 => $sharedNote,
                        'attachments'          => $attachments ?: null,
                        'creator_id'           => $creatorId,
                        'confirmed_by_user_id' => $creatorId,
                    ],
                    lines: $docLines,
                    directRegistration: true,
                    movementSourceType: AssetSourceType::Bulk,
                );
            }

            return $assets;
        });
    }

    /**
     * @return array{0: Asset, 1: AssetCustody}
     */
    protected function resolveAssetAndCustody(Asset|AssetCustody $subject, mixed $custodyId = null): array
    {
        if ($subject instanceof AssetCustody) {
            $custody = AssetCustody::withoutGlobalScopes()
                ->whereKey($subject->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            return [$this->lockAsset($custody->asset), $custody];
        }

        $asset = $this->lockAsset($subject);

        if ($asset->isConsumable()) {
            $this->fail('asset', 'asset-not-held');
        }

        if (filled($custodyId)) {
            $custody = AssetCustody::withoutGlobalScopes()
                ->whereKey($custodyId)
                ->where('asset_id', $asset->id)
                ->lockForUpdate()
                ->first();

            if (! $custody) {
                $this->fail('asset', 'asset-not-held');
            }

            return [$asset, $custody];
        }

        $custodies = AssetCustody::withoutGlobalScopes()
            ->where('asset_id', $asset->id)
            ->lockForUpdate()
            ->get();

        if ($custodies->isEmpty()) {
            $this->fail('asset', 'asset-not-held');
        }

        if ($custodies->count() > 1) {
            $this->fail('custody_id', 'ambiguous-custody-holder');
        }

        return [$asset, $custodies->first()];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<int, array{employee_id: int|null, site_id: int|null}>
     */
    protected function resolveIssueRecipients(
        Asset $asset,
        array $data,
        bool $isQuantityTracked,
        bool $isConsumable,
    ): array {
        $settings = app(AssetSettings::class);
        $siteId = filled($data['site_id'] ?? null) ? (int) $data['site_id'] : null;

        if (($data['allocation_mode'] ?? null) === 'site_asset') {
            if (! $settings->enable_site_assets) {
                $this->fail('site_id', 'site-assets-disabled');
            }

            if (blank($siteId)) {
                $this->fail('site_id', 'site-required');
            }

            return [['employee_id' => null, 'site_id' => $siteId]];
        }

        $employeeIds = $data['employee_ids'] ?? null;

        if (! is_array($employeeIds)) {
            $employeeIds = filled($data['employee_id'] ?? null) ? [$data['employee_id']] : [];
        }

        $employeeIds = collect($employeeIds)
            ->map(fn ($id): int => (int) $id)
            ->filter()
            ->unique()
            ->values();

        if ($employeeIds->isEmpty() && filled($siteId)) {
            $site = AssetSite::withoutGlobalScopes()->whereNull('deleted_at')->find($siteId);

            if ($site && filled($site->default_custodian_employee_id)) {
                $employeeIds = collect([(int) $site->default_custodian_employee_id]);
            } elseif ($site && $site->usage_type === AssetSiteUsage::AssetLocation && ! array_key_exists('allocation_mode', $data)) {
                return [['employee_id' => null, 'site_id' => $siteId]];
            }
        }

        if ($employeeIds->isEmpty()) {
            $this->fail('employee_id', 'employee-required');
        }

        if (! $isQuantityTracked && $employeeIds->count() > 1) {
            $this->fail('employee_id', 'single-employee-only-for-assets');
        }

        if ($isConsumable && ! $settings->enable_consumables_batch_issue && $employeeIds->count() > 1) {
            $this->fail('employee_id', 'batch-issue-disabled');
        }

        return $employeeIds
            ->map(fn (int $employeeId): array => [
                'employee_id' => $employeeId,
                'site_id'     => $siteId,
            ])
            ->all();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{employee_id: int|null, site_id: int|null}
     */
    protected function resolveTargetHolder(int $companyId, array $data): array
    {
        $allocationMode = $data['allocation_mode'] ?? null;
        $siteId = filled($data['site_id'] ?? null) ? (int) $data['site_id'] : null;
        $employeeId = filled($data['employee_id'] ?? null) ? (int) $data['employee_id'] : null;

        if ($allocationMode === 'site_asset') {
            if (! app(AssetSettings::class)->enable_site_assets) {
                $this->fail('site_id', 'site-assets-disabled');
            }

            if (blank($siteId)) {
                $this->fail('site_id', 'site-required');
            }

            return ['employee_id' => null, 'site_id' => $siteId];
        }

        if (blank($employeeId) && filled($siteId)) {
            $site = AssetSite::withoutGlobalScopes()->whereNull('deleted_at')->find($siteId);

            if ($site && $site->default_custodian_employee_id) {
                $employeeId = (int) $site->default_custodian_employee_id;
            } elseif ($site && $site->usage_type === AssetSiteUsage::AssetLocation && ! array_key_exists('allocation_mode', $data)) {
                $employeeId = null;
            }
        }

        if (blank($employeeId) && blank($siteId)) {
            $this->fail('employee_id', 'employee-required');
        }

        $this->documentService->validateHolder($companyId, $employeeId, $siteId);

        return ['employee_id' => $employeeId, 'site_id' => $siteId];
    }

    /**
     * @return array{employee_id: int|null, site_id: int|null}
     */
    protected function resolvePlacementHolder(int $companyId, string $placement, mixed $employeeId, mixed $siteId): array
    {
        if ($placement === 'site_asset') {
            if (! app(AssetSettings::class)->enable_site_assets) {
                $this->fail('site_id', 'site-assets-disabled');
            }

            if (blank($siteId)) {
                $this->fail('site_id', 'site-required');
            }

            return ['employee_id' => null, 'site_id' => (int) $siteId];
        }

        return [
            'employee_id' => filled($employeeId) ? (int) $employeeId : null,
            'site_id'     => filled($siteId) ? (int) $siteId : null,
        ];
    }

    public function resolveWarehouseId(int $companyId, mixed $warehouseId): int
    {
        if (blank($warehouseId)) {
            $warehouseId = Asset::resolveDefaultWarehouseId($companyId);
        }

        if (blank($warehouseId)) {
            $this->fail('warehouse_id', 'warehouse-required');
        }

        CompanyConsistencyGuard::assert(
            $companyId,
            [['warehouse_id' => (int) $warehouseId]],
            ['warehouse_id' => AssetWarehouse::class],
        );

        $warehouse = AssetWarehouse::withoutGlobalScopes()
            ->whereKey($warehouseId)
            ->where('company_id', $companyId)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->first();

        if (! $warehouse) {
            $this->fail('warehouse_id', 'warehouse-required');
        }

        return (int) $warehouse->id;
    }

    protected function resolveCondition(mixed $condition, AssetCondition|string|null $default = null): AssetCondition
    {
        if ($condition instanceof AssetCondition) {
            return $condition;
        }

        if (filled($condition)) {
            return AssetCondition::tryFrom((string) $condition)
                ?? $this->fail('condition', 'condition-invalid');
        }

        if ($default instanceof AssetCondition) {
            return $default;
        }

        if (filled($default)) {
            return AssetCondition::tryFrom((string) $default) ?? AssetCondition::New;
        }

        return AssetCondition::New;
    }

    protected function lockAsset(Asset $asset): Asset
    {
        return Asset::withoutGlobalScopes()
            ->with('product')
            ->whereKey($asset->getKey())
            ->whereNull('deleted_at')
            ->lockForUpdate()
            ->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function bulkMode(array $data): string
    {
        $mode = $data['tracking_mode'] ?? $data['mode'] ?? null;

        if (in_array($mode, ['with_serials', 'without_serials'], true)) {
            return $mode;
        }

        if (! empty($data['items']) && is_array($data['items'])) {
            return 'with_serials';
        }

        return 'without_serials';
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<int, array{asset_tag: string|null, serial_no: string|null, secondary_serial_no: string|null, condition?: mixed, note?: string|null}>
     */
    protected function bulkRows(array $data, string $mode, AssetSettings $settings): array
    {
        $rows = [];

        if (! empty($data['items']) && is_array($data['items'])) {
            foreach ($data['items'] as $item) {
                if (! is_array($item)) {
                    continue;
                }

                $rows[] = [
                    'asset_tag'           => $this->cleanValue($item['asset_tag'] ?? $item['tag'] ?? null),
                    'serial_no'           => $this->cleanValue($item['serial_no'] ?? $item['serial'] ?? null),
                    'secondary_serial_no' => $this->cleanValue($item['secondary_serial_no'] ?? null),
                    'condition'           => $item['condition'] ?? null,
                    'note'                => $this->cleanValue($item['note'] ?? null),
                ];
            }
        } else {
            $quantity = (int) ($data['quantity'] ?? 0);

            for ($index = 0; $index < $quantity; $index++) {
                $rows[] = ['asset_tag' => null, 'serial_no' => null, 'secondary_serial_no' => null];
            }
        }

        if ($rows === []) {
            $this->fail('items', 'bulk-empty');
        }

        if (count($rows) > 200) {
            $this->fail('items', 'bulk-too-many');
        }

        if ($settings->require_serial_by_default && $mode === 'without_serials') {
            $this->fail('tracking_mode', 'serial-required');
        }

        if ($mode === 'with_serials' || $settings->require_serial_by_default) {
            $missingSerials = [];

            foreach ($rows as $row) {
                if (blank($row['serial_no'])) {
                    $missingSerials[] = $row['asset_tag'] ?? '?';
                }
            }

            if ($missingSerials !== []) {
                $this->fail('items', 'bulk-serial-required', ['values' => implode(', ', $missingSerials)]);
            }
        }

        if (! $settings->auto_generate_tag) {
            $missingTags = [];

            foreach ($rows as $row) {
                if (blank($row['asset_tag'])) {
                    $missingTags[] = $row['serial_no'] ?? '?';
                }
            }

            if ($missingTags !== []) {
                $this->fail('items', 'bulk-tag-required', ['values' => implode(', ', $missingTags)]);
            }
        }

        return $rows;
    }

    /**
     * @param  array<int, array{asset_tag: string|null, serial_no: string|null, secondary_serial_no: string|null}>  $rows
     */
    protected function assertBulkUniqueness(int $companyId, array $rows): void
    {
        $serials = collect($rows)->pluck('serial_no')->filter(fn ($value) => filled($value))->values();
        $secondarySerials = collect($rows)->pluck('secondary_serial_no')->filter(fn ($value) => filled($value))->values();
        $serialIdentifiers = $serials->merge($secondarySerials);
        $tags = collect($rows)->pluck('asset_tag')->filter(fn ($value) => filled($value))->values();

        $duplicates = $this->duplicates($serialIdentifiers)
            ->merge($this->duplicates($tags))
            ->unique()
            ->values();

        if ($duplicates->isNotEmpty()) {
            $this->fail('items', 'bulk-duplicate-in-batch', ['values' => $duplicates->implode(', ')]);
        }

        $identifiers = $serialIdentifiers->unique()->all();
        $existingSerials = Asset::withoutGlobalScopes()
            ->withTrashed()
            ->where('company_id', $companyId)
            ->whereIn('serial_no', $identifiers)
            ->pluck('serial_no');

        $existingSecondarySerials = Asset::withoutGlobalScopes()
            ->withTrashed()
            ->where('company_id', $companyId)
            ->whereIn('secondary_serial_no', $identifiers)
            ->pluck('secondary_serial_no');

        $existingTags = Asset::withoutGlobalScopes()
            ->withTrashed()
            ->where('company_id', $companyId)
            ->whereIn('asset_tag', $tags->unique()->all())
            ->pluck('asset_tag');

        $existing = $existingSerials
            ->merge($existingSecondarySerials)
            ->merge($existingTags)
            ->unique()
            ->values();

        if ($existing->isNotEmpty()) {
            $this->fail('items', 'bulk-duplicate-in-database', ['values' => $existing->implode(', ')]);
        }
    }

    /**
     * @param  SupportCollection<int, string>  $values
     * @return SupportCollection<int, string>
     */
    protected function duplicates(SupportCollection $values): SupportCollection
    {
        return $values
            ->groupBy(fn (string $value): string => mb_strtolower($value))
            ->filter(fn ($group) => $group->count() > 1)
            ->flatMap(fn ($group) => $group->unique())
            ->values();
    }

    protected function cleanValue(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    /**
     * @return array<int, string>
     */
    public function normalizeAttachments(mixed $attachments): array
    {
        return $this->documentService->normalizeAttachments($attachments);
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
