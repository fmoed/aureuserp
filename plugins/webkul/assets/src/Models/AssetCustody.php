<?php

namespace Webkul\Asset\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;
use Webkul\Asset\Database\Factories\AssetCustodyFactory;
use Webkul\Asset\Enums\AssetCondition;
use Webkul\Employee\Models\Employee;
use Webkul\Support\Models\Company;
use Webkul\Support\Services\CompanyContext;
use Webkul\Support\Support\CompanyConsistencyGuard;
use Webkul\Support\Traits\BelongsToCompany;
use Webkul\Support\Traits\ChecksCompanyConsistency;

class AssetCustody extends Model
{
    use BelongsToCompany, ChecksCompanyConsistency, HasFactory;

    protected $table = 'asset_custodies';

    protected $fillable = [
        'company_id',
        'asset_id',
        'product_id',
        'employee_id',
        'site_id',
        'condition',
        'quantity',
        'issued_at',
        'expected_return_at',
        'last_document_id',
        'note',
    ];

    protected $casts = [
        'condition'          => AssetCondition::class,
        'quantity'           => 'decimal:4',
        'issued_at'          => 'datetime',
        'expected_return_at' => 'date',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $custody): void {
            $custody->employee_key = (int) ($custody->employee_id ?? 0);
            $custody->site_key = (int) ($custody->site_id ?? 0);

            if (blank($custody->company_id)) {
                $custody->company_id = app(CompanyContext::class)->currentId();
            }

            if (blank($custody->product_id) && filled($custody->asset_id)) {
                $custody->product_id = Asset::withoutGlobalScopes()
                    ->withTrashed()
                    ->whereKey($custody->asset_id)
                    ->value('product_id');
            }

            if (blank($custody->employee_id) && blank($custody->site_id)) {
                throw ValidationException::withMessages([
                    'employee_id' => __('assets::services/asset-custody.holder-required'),
                ]);
            }

            if ((float) $custody->quantity <= 0) {
                throw ValidationException::withMessages([
                    'quantity' => __('assets::services/asset-custody.quantity-must-be-positive'),
                ]);
            }

            if (filled($custody->company_id)) {
                CompanyConsistencyGuard::assert(
                    $custody->company_id,
                    [$custody->getAttributes()],
                    $custody->companyConsistentFields(),
                );
            }
        });
    }

    public function getHolderDisplayAttribute(): string
    {
        $employee = $this->employee?->name;
        $site = $this->site?->full_name ?? $this->site?->name;

        if ($employee && $site) {
            return "{$employee} — {$site}";
        }

        return $employee ?: ($site ?: '—');
    }

    public function isOverdue(): bool
    {
        return $this->expected_return_at !== null && $this->expected_return_at->isPast();
    }

    public function companyConsistentFields(): array
    {
        return [
            'asset_id'    => Asset::class,
            'product_id'  => AssetProduct::class,
            'employee_id' => Employee::class,
            'site_id'     => AssetSite::class,
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class, 'asset_id')->withTrashed();
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(AssetProduct::class, 'product_id')->withTrashed();
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id')->withTrashed();
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(AssetSite::class, 'site_id')->withTrashed();
    }

    public function lastDocument(): BelongsTo
    {
        return $this->belongsTo(CustodyDocument::class, 'last_document_id');
    }

    protected static function newFactory(): AssetCustodyFactory
    {
        return AssetCustodyFactory::new();
    }
}
