<?php

namespace Webkul\Asset\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Webkul\Asset\Database\Factories\AssetFactory;
use Webkul\Asset\Enums\AssetAccountingTreatment;
use Webkul\Asset\Enums\AssetCondition;
use Webkul\Asset\Enums\AssetProductType;
use Webkul\Asset\Enums\AssetSourceType;
use Webkul\Asset\Enums\AssetStatus;
use Webkul\Asset\Enums\MovementType;
use Webkul\Asset\Services\AssetCustodyService;
use Webkul\Asset\Settings\AssetSettings;
use Webkul\Chatter\Traits\HasChatter;
use Webkul\Chatter\Traits\HasLogActivity;
use Webkul\Field\Traits\HasCustomFields;
use Webkul\Security\Models\User;
use Webkul\Support\Models\Company;
use Webkul\Support\Services\CompanyContext;
use Webkul\Support\Support\CompanyConsistencyGuard;
use Webkul\Support\Traits\BelongsToCompany;
use Webkul\Support\Traits\ChecksCompanyConsistency;

class Asset extends Model
{
    use BelongsToCompany;
    use ChecksCompanyConsistency, HasChatter, HasCustomFields, HasFactory, HasLogActivity, SoftDeletes;

    protected $table = 'assets';

    public ?AssetSourceType $initialSourceType = null;

    public ?Model $initialReference = null;

    public ?array $initialAttachments = null;

    public bool $skipInitialMovement = false;

    protected $fillable = [
        'company_id',
        'product_id',
        'warehouse_id',
        'asset_tag',
        'serial_no',
        'secondary_serial_no',
        'status',
        'condition',
        'accounting_treatment',
        'initial_quantity',
        'available_quantity',
        'purchase_date',
        'warranty_until',
        'unit_cost',
        'cost',
        'note',
        'creator_id',
        'initial_attachments',
    ];

    protected $casts = [
        'status'               => AssetStatus::class,
        'condition'            => AssetCondition::class,
        'accounting_treatment' => AssetAccountingTreatment::class,
        'initial_quantity'     => 'decimal:4',
        'available_quantity'   => 'decimal:4',
        'purchase_date'        => 'date',
        'warranty_until'       => 'date',
        'unit_cost'            => 'decimal:4',
        'cost'                 => 'decimal:4',
    ];

    public static function formatQuantity(float|int|string|null $quantity): string
    {
        if ($quantity === null || $quantity === '') {
            return '0';
        }

        $formatted = number_format((float) $quantity, 4, '.', '');

        return rtrim(rtrim($formatted, '0'), '.') ?: '0';
    }

    public function isConsumable(): bool
    {
        return $this->resolveProduct()?->isConsumable() ?? false;
    }

    public function isQuantityTracked(): bool
    {
        return $this->resolveProduct()?->isQuantityTracked() ?? false;
    }

    public function isQuantityTrackedAsset(): bool
    {
        return $this->resolveProduct()?->isQuantityTrackedAsset() ?? false;
    }

    public function isUnitTrackedAsset(): bool
    {
        return $this->resolveProduct()?->isUnitTrackedAsset() ?? false;
    }

    protected function resolveProduct(): ?AssetProduct
    {
        if ($this->relationLoaded('product') && $this->product) {
            return $this->product;
        }

        if (blank($this->product_id)) {
            return null;
        }

        return AssetProduct::withoutGlobalScopes()
            ->withTrashed()
            ->find($this->product_id);
    }

    public static function resolveDefaultWarehouseId(?int $companyId): ?int
    {
        $defaultId = app(AssetSettings::class)->default_warehouse_id;

        if (blank($defaultId)) {
            return null;
        }

        $exists = AssetWarehouse::withoutGlobalScopes()
            ->whereKey($defaultId)
            ->where('company_id', $companyId)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->exists();

        return $exists ? (int) $defaultId : null;
    }

    protected static function booted(): void
    {
        static::saving(function (self $asset): void {
            $errors = [];
            $serial = trim((string) $asset->serial_no);
            $secondarySerial = trim((string) $asset->secondary_serial_no);

            $asset->serial_no = $serial === '' ? null : $serial;
            $asset->secondary_serial_no = $secondarySerial === '' ? null : $secondarySerial;

            if ($asset->isQuantityTracked()) {
                $asset->serial_no = null;
                $asset->secondary_serial_no = null;
            }

            if ((float) $asset->available_quantity < 0) {
                $errors['available_quantity'] = __('assets::services/asset-custody.quantity-must-be-non-negative');
            }

            if ((float) $asset->initial_quantity < 0) {
                $errors['initial_quantity'] = __('assets::services/asset-custody.quantity-must-be-non-negative');
            }

            $shouldValidateSerials = ! $asset->exists || $asset->isDirty([
                'company_id',
                'product_id',
                'serial_no',
                'secondary_serial_no',
            ]);

            if ($shouldValidateSerials && filled($asset->serial_no) && filled($asset->secondary_serial_no) && strcasecmp($asset->serial_no, $asset->secondary_serial_no) === 0) {
                $errors['secondary_serial_no'] = __('assets::services/asset-custody.serials-must-differ');
            }

            $companyId = $asset->company_id ?: app(CompanyContext::class)->currentId();

            if ($shouldValidateSerials && $companyId && (filled($asset->serial_no) || filled($asset->secondary_serial_no))) {
                $query = static::withoutGlobalScopes()
                    ->withTrashed()
                    ->where('company_id', $companyId)
                    ->when($asset->exists, fn ($query) => $query->whereKeyNot($asset->getKey()));

                if (filled($asset->serial_no) && (clone $query)
                    ->where(fn ($serialQuery) => $serialQuery
                        ->where('serial_no', $asset->serial_no)
                        ->orWhere('secondary_serial_no', $asset->serial_no))
                    ->exists()) {
                    $errors['serial_no'] = __('assets::services/asset-custody.serial-cross-already-exists');
                }

                if (filled($asset->secondary_serial_no) && (clone $query)
                    ->where(fn ($serialQuery) => $serialQuery
                        ->where('serial_no', $asset->secondary_serial_no)
                        ->orWhere('secondary_serial_no', $asset->secondary_serial_no))
                    ->exists()) {
                    $errors['secondary_serial_no'] = __('assets::services/asset-custody.serial-cross-already-exists');
                }
            }

            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }
        });

        static::creating(function (self $asset): void {
            if (blank($asset->company_id)) {
                $asset->company_id = app(CompanyContext::class)->currentId();
            }

            if (blank($asset->creator_id)) {
                $asset->creator_id = Auth::id();
            }

            if (blank($asset->company_id)) {
                throw ValidationException::withMessages([
                    'company_id' => __('assets::services/asset-custody.company-required'),
                ]);
            }

            if (blank($asset->product_id)) {
                throw ValidationException::withMessages([
                    'product_id' => __('assets::services/asset-custody.product-required'),
                ]);
            }

            $product = AssetProduct::withoutGlobalScopes()->withTrashed()->find($asset->product_id);

            if (! $product || $product->trashed() || ! $product->is_active) {
                throw ValidationException::withMessages([
                    'product_id' => __('assets::services/asset-custody.product-required'),
                ]);
            }

            $isConsumable = $product->type === AssetProductType::Consumable;
            $isQuantityTracked = $product->isQuantityTracked();

            if (blank($asset->status)) {
                $asset->status = AssetStatus::Available;
            }

            if ($isQuantityTracked) {
                $enteredQuantity = (float) ($asset->initial_quantity ?? $asset->available_quantity ?? 1);

                if ($enteredQuantity <= 0) {
                    throw ValidationException::withMessages([
                        'initial_quantity' => __('assets::services/asset-custody.quantity-must-be-positive'),
                    ]);
                }

                $asset->initial_quantity = $enteredQuantity;
                $asset->serial_no = null;
                $asset->secondary_serial_no = null;

                if ($isConsumable) {
                    $asset->warranty_until = null;
                    $asset->condition = AssetCondition::New;
                }

                if ($asset->status === AssetStatus::Available) {
                    $asset->available_quantity = $asset->getAttribute('available_quantity') !== null
                        ? (float) $asset->available_quantity
                        : $enteredQuantity;
                } else {
                    $asset->available_quantity = (float) ($asset->getAttribute('available_quantity') ?? 0);
                }
            } else {
                $asset->initial_quantity = 1;
                $asset->available_quantity = $asset->status === AssetStatus::Available ? 1 : 0;
            }

            static::syncCosts($asset, $product, $isQuantityTracked);

            if ($isConsumable) {
                if (filled($asset->accounting_treatment) && $asset->accounting_treatment !== AssetAccountingTreatment::Expensed) {
                    throw ValidationException::withMessages([
                        'accounting_treatment' => __('assets::models/asset.consumable-cannot-be-capitalized'),
                    ]);
                }

                $asset->accounting_treatment = AssetAccountingTreatment::Expensed;
            } elseif (blank($asset->accounting_treatment)) {
                $asset->accounting_treatment = $product->resolveAccountingTreatment(
                    filled($asset->cost) ? (float) $asset->cost : null
                );
            }

            if ($asset->status === AssetStatus::Available && blank($asset->warehouse_id)) {
                $asset->warehouse_id = static::resolveDefaultWarehouseId((int) $asset->company_id);
            }

            CompanyConsistencyGuard::assert(
                $asset->company_id,
                [$asset->getAttributes()],
                $asset->companyConsistentFields(),
            );

            if ($asset->status === AssetStatus::Available) {
                static::assertActiveWarehouse($asset->warehouse_id);
            } elseif (! $isQuantityTracked && $asset->status !== AssetStatus::Available) {
                $asset->warehouse_id = null;
            } elseif (in_array($asset->status, [AssetStatus::Consumed, AssetStatus::Scrapped, AssetStatus::Lost], true) && (float) $asset->available_quantity <= 0) {
                $asset->warehouse_id = null;
            }

            $settings = app(AssetSettings::class);

            if (! $isQuantityTracked && $settings->require_serial_by_default && blank($asset->serial_no)) {
                throw ValidationException::withMessages([
                    'serial_no' => __('assets::services/asset-custody.serial-required'),
                ]);
            }

            if (blank($asset->condition)) {
                $asset->condition = AssetCondition::tryFrom((string) $settings->default_condition) ?? AssetCondition::New;
            }

            if (blank($asset->asset_tag)) {
                if (! $settings->auto_generate_tag) {
                    throw ValidationException::withMessages([
                        'asset_tag' => __('assets::services/asset-custody.tag-required'),
                    ]);
                }

                $asset->asset_tag = app(AssetCustodyService::class)->nextAssetTag((int) $asset->company_id);
            }
        });

        static::created(function (self $asset): void {
            if ($asset->skipInitialMovement) {
                return;
            }

            if (in_array($asset->status, [AssetStatus::Available, AssetStatus::Held, AssetStatus::Consumed], true)) {
                AssetMovement::query()->create([
                    'company_id'           => $asset->company_id,
                    'asset_id'             => $asset->id,
                    'type'                 => MovementType::Registered,
                    'quantity'             => $asset->initial_quantity ?? 1,
                    'source_type'          => $asset->initialSourceType ?? AssetSourceType::Manual,
                    'reference_type'       => $asset->initialReference?->getMorphClass(),
                    'reference_id'         => $asset->initialReference?->getKey(),
                    'to_warehouse_id'      => $asset->warehouse_id,
                    'condition'            => $asset->condition,
                    'occurred_at'          => $asset->created_at ?? now(),
                    'performed_by_user_id' => $asset->creator_id ?? Auth::id(),
                    'note'                 => $asset->note,
                    'attachments'          => $asset->initialAttachments,
                ]);
            }
        });

        static::updating(function (self $asset): void {
            $product = $asset->resolveProduct();
            $isConsumable = $product?->isConsumable() ?? false;
            $isQuantityTracked = $product?->isQuantityTracked() ?? false;

            if ($asset->isDirty('product_id')) {
                $originalProduct = AssetProduct::withoutGlobalScopes()
                    ->withTrashed()
                    ->find($asset->getOriginal('product_id'));

                if (
                    $originalProduct?->type !== $product?->type
                    || $originalProduct?->tracking_mode !== $product?->tracking_mode
                ) {
                    throw ValidationException::withMessages([
                        'product_id' => __('assets::models/asset.product-type-immutable'),
                    ]);
                }
            }

            if ($isConsumable && $asset->accounting_treatment !== AssetAccountingTreatment::Expensed) {
                throw ValidationException::withMessages([
                    'accounting_treatment' => __('assets::models/asset.consumable-cannot-be-capitalized'),
                ]);
            }

            if ($asset->isDirty('company_id')) {
                $hasCustodyOrHistory = AssetCustody::withoutGlobalScopes()->where('asset_id', $asset->id)->exists()
                    || AssetMovement::withoutGlobalScopes()
                        ->where('asset_id', $asset->id)
                        ->where('type', '!=', MovementType::Registered)
                        ->exists();

                if ($hasCustodyOrHistory) {
                    throw ValidationException::withMessages([
                        'company_id' => __('assets::models/asset.company.immutable'),
                    ]);
                }
            }

            if (filled($asset->company_id)) {
                CompanyConsistencyGuard::assert(
                    $asset->company_id,
                    [$asset->getAttributes()],
                    $asset->companyConsistentFields(),
                );
            }

            if (($asset->isDirty('cost') || $asset->isDirty('unit_cost') || $asset->isDirty('initial_quantity')) && $product) {
                static::syncCosts($asset, $product, $isQuantityTracked);
            }

            if ($asset->status === AssetStatus::Available && (float) $asset->available_quantity > 0) {
                static::assertActiveWarehouse($asset->warehouse_id);
            }

            if (! $isQuantityTracked && $asset->isDirty('serial_no') && blank($asset->serial_no) && app(AssetSettings::class)->require_serial_by_default) {
                throw ValidationException::withMessages([
                    'serial_no' => __('assets::services/asset-custody.serial-required'),
                ]);
            }

            if (! $isQuantityTracked && $asset->status !== AssetStatus::Available) {
                $asset->warehouse_id = null;
                $asset->available_quantity = 0;
            }
        });

        static::deleting(function (self $asset): void {
            $hasActiveCustody = AssetCustody::withoutGlobalScopes()
                ->where('asset_id', $asset->id)
                ->exists();

            if ($hasActiveCustody || $asset->status === AssetStatus::Held) {
                throw ValidationException::withMessages([
                    'asset' => __('assets::models/asset.deletion.held'),
                ]);
            }

            $hasDraftDocument = CustodyDocumentLine::query()
                ->where('asset_id', $asset->id)
                ->whereHas('document', fn ($q) => $q->withoutGlobalScopes()->where('status', 'draft'))
                ->exists();

            if ($hasDraftDocument) {
                throw ValidationException::withMessages([
                    'asset' => __('assets::models/asset.deletion.has-history'),
                ]);
            }

            $hasHistory = AssetMovement::withoutGlobalScopes()
                ->where('asset_id', $asset->id)
                ->where('type', '!=', MovementType::Registered)
                ->exists();

            if ($asset->isForceDeleting()) {
                if ($hasHistory) {
                    throw ValidationException::withMessages([
                        'asset' => __('assets::models/asset.deletion.has-history'),
                    ]);
                }

                AssetMovement::$allowCleanupDelete = true;

                try {
                    AssetMovement::withoutGlobalScopes()
                        ->where('asset_id', $asset->id)
                        ->get()
                        ->each->delete();
                } finally {
                    AssetMovement::$allowCleanupDelete = false;
                }

                return;
            }

            if ($asset->status === AssetStatus::Available && $hasHistory) {
                throw ValidationException::withMessages([
                    'asset' => __('assets::models/asset.deletion.available-has-history'),
                ]);
            }
        });
    }

    protected static function syncCosts(self $asset, AssetProduct $product, bool $isQuantityTracked): void
    {
        $qty = max(1.0, (float) ($asset->initial_quantity ?? 1));

        if ($asset->isDirty('unit_cost') && filled($asset->unit_cost) && ! $asset->isDirty('cost')) {
            $asset->cost = $isQuantityTracked
                ? round((float) $asset->unit_cost * $qty, 4)
                : (float) $asset->unit_cost;

            return;
        }

        if ((blank($asset->cost) || (float) $asset->cost === 0.0) && filled($product->cost) && (float) $product->cost > 0) {
            if (! $asset->exists) {
                $asset->unit_cost = (float) $product->cost;
                $asset->cost = $isQuantityTracked
                    ? round((float) $product->cost * $qty, 4)
                    : (float) $product->cost;

                return;
            }
        }

        if (filled($asset->cost)) {
            $asset->unit_cost = $isQuantityTracked
                ? round((float) $asset->cost / $qty, 4)
                : (float) $asset->cost;
        }
    }

    protected static function assertActiveWarehouse(mixed $warehouseId): void
    {
        if (
            blank($warehouseId)
            || ! AssetWarehouse::withoutGlobalScopes()
                ->whereKey($warehouseId)
                ->where('is_active', true)
                ->whereNull('deleted_at')
                ->exists()
        ) {
            throw ValidationException::withMessages([
                'warehouse_id' => __('assets::services/asset-custody.warehouse-required'),
            ]);
        }
    }

    public function getNameAttribute(): ?string
    {
        return $this->product?->name;
    }

    public function getModelAttribute(): ?string
    {
        return $this->product?->model;
    }

    public function setInitialAttachmentsAttribute(mixed $value): void
    {
        $this->initialAttachments = is_array($value) ? array_values($value) : ($value ? (array) $value : null);
    }

    public function getCategoryAttribute(): ?string
    {
        return $this->product?->category?->full_name;
    }

    public function getHeldQuantityAttribute(): float
    {
        if (array_key_exists('custodies_sum_quantity', $this->attributes)) {
            return (float) ($this->attributes['custodies_sum_quantity'] ?? 0);
        }

        if ($this->relationLoaded('custodies')) {
            return (float) $this->custodies->sum('quantity');
        }

        return (float) $this->custodies()->withoutGlobalScopes()->sum('quantity');
    }

    public function getModelTitle(): string
    {
        return __('assets::models/asset.title');
    }

    public function companyConsistentFields(): array
    {
        return [
            'product_id'   => AssetProduct::class,
            'warehouse_id' => AssetWarehouse::class,
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(AssetProduct::class, 'product_id')->withTrashed();
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(AssetWarehouse::class, 'warehouse_id')->withTrashed();
    }

    public function custodies(): HasMany
    {
        return $this->hasMany(AssetCustody::class, 'asset_id');
    }

    public function movements(): HasMany
    {
        return $this->hasMany(AssetMovement::class, 'asset_id')->latest('occurred_at')->latest('id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creator_id');
    }

    protected static function newFactory(): AssetFactory
    {
        return AssetFactory::new();
    }
}
