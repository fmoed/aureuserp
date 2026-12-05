<?php

namespace Webkul\Asset\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Webkul\Asset\Database\Factories\AssetProductFactory;
use Webkul\Asset\Enums\AssetAccountingTreatment;
use Webkul\Asset\Enums\AssetProductType;
use Webkul\Asset\Enums\AssetStatus;
use Webkul\Asset\Enums\AssetTrackingMode;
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

class AssetProduct extends Model
{
    use BelongsToCompany;
    use ChecksCompanyConsistency, HasChatter, HasCustomFields, HasFactory, HasLogActivity, SoftDeletes;

    protected $table = 'asset_products';

    protected $fillable = [
        'company_id',
        'category_id',
        'type',
        'tracking_mode',
        'default_accounting_treatment',
        'name',
        'model',
        'cost',
        'is_active',
        'note',
        'creator_id',
    ];

    protected $casts = [
        'type'                         => AssetProductType::class,
        'tracking_mode'                => AssetTrackingMode::class,
        'default_accounting_treatment' => AssetAccountingTreatment::class,
        'cost'                         => 'decimal:4',
        'is_active'                    => 'boolean',
    ];

    public function isConsumable(): bool
    {
        return $this->type === AssetProductType::Consumable;
    }

    public function isQuantityTracked(): bool
    {
        return $this->isConsumable() || $this->tracking_mode === AssetTrackingMode::Quantity;
    }

    public function isQuantityTrackedAsset(): bool
    {
        return $this->type === AssetProductType::Asset
            && $this->tracking_mode === AssetTrackingMode::Quantity;
    }

    public function isUnitTrackedAsset(): bool
    {
        return $this->type === AssetProductType::Asset
            && ! $this->isQuantityTrackedAsset();
    }

    public function resolveAccountingTreatment(?float $cost = null, ?float $threshold = null): AssetAccountingTreatment
    {
        if ($this->isConsumable()) {
            return AssetAccountingTreatment::Expensed;
        }

        if ($this->default_accounting_treatment !== null) {
            return $this->default_accounting_treatment;
        }

        $threshold ??= app(AssetSettings::class)->capitalization_threshold;

        if ($threshold !== null && $threshold > 0 && $cost !== null && $cost > 0) {
            return $cost >= $threshold
                ? AssetAccountingTreatment::Capitalized
                : AssetAccountingTreatment::Expensed;
        }

        return $this->isQuantityTrackedAsset()
            ? AssetAccountingTreatment::Expensed
            : AssetAccountingTreatment::Capitalized;
    }

    public function getModelTitle(): string
    {
        return __('assets::filament/resources/product.label');
    }

    public function companyConsistentFields(): array
    {
        return [
            'category_id' => AssetCategory::class,
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $product): void {
            if (blank($product->company_id)) {
                $product->company_id = app(CompanyContext::class)->currentId();
            }

            if (blank($product->creator_id)) {
                $product->creator_id = Auth::id();
            }

            if (blank($product->type)) {
                $product->type = AssetProductType::Asset;
            }

            if ($product->type === AssetProductType::Consumable) {
                $product->tracking_mode = AssetTrackingMode::Quantity;

                if (
                    filled($product->default_accounting_treatment)
                    && $product->default_accounting_treatment !== AssetAccountingTreatment::Expensed
                ) {
                    throw ValidationException::withMessages([
                        'default_accounting_treatment' => __('assets::models/asset.consumable-cannot-be-capitalized'),
                    ]);
                }

                $product->default_accounting_treatment = AssetAccountingTreatment::Expensed;
            } elseif (blank($product->tracking_mode)) {
                $product->tracking_mode = AssetTrackingMode::Unit;
            }

            if (blank($product->company_id)) {
                throw ValidationException::withMessages([
                    'company_id' => __('assets::services/asset-custody.company-required'),
                ]);
            }

            CompanyConsistencyGuard::assert(
                $product->company_id,
                [$product->getAttributes()],
                $product->companyConsistentFields(),
            );
        });

        static::updating(function (self $product): void {
            $hasAssets = false;

            if ($product->isDirty('type') || $product->isDirty('tracking_mode') || $product->isDirty('company_id')) {
                $hasAssets = Asset::withoutGlobalScopes()
                    ->withTrashed()
                    ->where('product_id', $product->id)
                    ->exists();
            }

            if ($product->isDirty('type') && $hasAssets) {
                throw ValidationException::withMessages([
                    'type' => __('assets::models/asset.product-type-immutable'),
                ]);
            }

            if ($product->isDirty('tracking_mode') && $hasAssets) {
                throw ValidationException::withMessages([
                    'tracking_mode' => __('assets::models/asset.product-tracking-mode-immutable'),
                ]);
            }

            if ($product->type === AssetProductType::Consumable) {
                $product->tracking_mode = AssetTrackingMode::Quantity;

                if (
                    filled($product->default_accounting_treatment)
                    && $product->default_accounting_treatment !== AssetAccountingTreatment::Expensed
                ) {
                    throw ValidationException::withMessages([
                        'default_accounting_treatment' => __('assets::models/asset.consumable-cannot-be-capitalized'),
                    ]);
                }

                $product->default_accounting_treatment = AssetAccountingTreatment::Expensed;
            }

            if ($product->isDirty('company_id') && $hasAssets) {
                throw ValidationException::withMessages([
                    'company_id' => __('assets::models/asset.company.immutable'),
                ]);
            }

            if ($product->isDirty('is_active') && ! $product->is_active) {
                $hasOpenAssets = Asset::withoutGlobalScopes()
                    ->where('product_id', $product->id)
                    ->whereIn('status', [AssetStatus::Available, AssetStatus::Held])
                    ->exists()
                    || AssetCustody::withoutGlobalScopes()->where('product_id', $product->id)->exists();

                if ($hasOpenAssets) {
                    throw ValidationException::withMessages([
                        'is_active' => __('assets::models/asset.deletion.product-in-use', ['product' => $product->name]),
                    ]);
                }
            }

            if (filled($product->company_id)) {
                CompanyConsistencyGuard::assert(
                    $product->company_id,
                    [$product->getAttributes()],
                    $product->companyConsistentFields(),
                );
            }
        });

        static::deleting(function (self $product): void {
            if ($product->isForceDeleting()) {
                $isReferenced = Asset::withoutGlobalScopes()
                    ->withTrashed()
                    ->where('product_id', $product->id)
                    ->exists();

                if ($isReferenced) {
                    throw ValidationException::withMessages([
                        'product_id' => __('assets::models/asset.deletion.product-in-use', ['product' => $product->name]),
                    ]);
                }

                return;
            }

            $hasOpenAssets = Asset::withoutGlobalScopes()
                ->where('product_id', $product->id)
                ->whereIn('status', [AssetStatus::Available, AssetStatus::Held])
                ->exists()
                || AssetCustody::withoutGlobalScopes()->where('product_id', $product->id)->exists();

            if ($hasOpenAssets) {
                throw ValidationException::withMessages([
                    'product_id' => __('assets::models/asset.deletion.product-in-use', ['product' => $product->name]),
                ]);
            }
        });
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(AssetCategory::class, 'category_id');
    }

    public function assets(): HasMany
    {
        return $this->hasMany(Asset::class, 'product_id');
    }

    public function custodies(): HasMany
    {
        return $this->hasMany(AssetCustody::class, 'product_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creator_id');
    }

    protected static function newFactory(): AssetProductFactory
    {
        return AssetProductFactory::new();
    }
}
