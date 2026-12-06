<?php

namespace Webkul\Asset\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Webkul\Asset\Database\Factories\CustodyDocumentFactory;
use Webkul\Asset\Enums\AssetStatus;
use Webkul\Asset\Enums\CustodyDocumentStatus;
use Webkul\Asset\Enums\CustodyDocumentType;
use Webkul\Asset\Services\CustodyDocumentService;
use Webkul\Chatter\Traits\HasChatter;
use Webkul\Chatter\Traits\HasLogActivity;
use Webkul\Employee\Models\Employee;
use Webkul\Security\Models\User;
use Webkul\Support\Models\Company;
use Webkul\Support\Services\CompanyContext;
use Webkul\Support\Support\CompanyConsistencyGuard;
use Webkul\Support\Traits\BelongsToCompany;
use Webkul\Support\Traits\ChecksCompanyConsistency;

class CustodyDocument extends Model
{
    use BelongsToCompany, ChecksCompanyConsistency, HasChatter, HasFactory, HasLogActivity;

    protected $table = 'custody_documents';

    public bool $allowStateTransition = false;

    protected $fillable = [
        'company_id',
        'number',
        'type',
        'status',
        'write_off_reason',
        'source',
        'from_warehouse_id',
        'from_employee_id',
        'from_site_id',
        'to_warehouse_id',
        'to_employee_id',
        'to_site_id',
        'occurred_at',
        'expected_return_at',
        'confirmed_by_user_id',
        'confirmed_at',
        'creator_id',
        'note',
        'attachments',
    ];

    protected $casts = [
        'type'               => CustodyDocumentType::class,
        'status'             => CustodyDocumentStatus::class,
        'write_off_reason'   => AssetStatus::class,
        'occurred_at'        => 'datetime',
        'expected_return_at' => 'date',
        'confirmed_at'       => 'datetime',
        'attachments'        => 'array',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $document): void {
            if (blank($document->company_id)) {
                $document->company_id = app(CompanyContext::class)->currentId();
            }

            if (blank($document->creator_id)) {
                $document->creator_id = Auth::id();
            }

            if (blank($document->company_id)) {
                throw ValidationException::withMessages([
                    'company_id' => __('assets::services/asset-custody.company-required'),
                ]);
            }

            if (blank($document->status)) {
                $document->status = CustodyDocumentStatus::Draft;
            }

            if (blank($document->source)) {
                $document->source = 'manual';
            }

            if (blank($document->occurred_at)) {
                $document->occurred_at = now();
            }

            if (blank($document->number)) {
                $document->number = app(CustodyDocumentService::class)->nextDocumentNumber((int) $document->company_id);
            }

            CompanyConsistencyGuard::assert(
                $document->company_id,
                [$document->getAttributes()],
                $document->companyConsistentFields(),
            );
        });

        static::updating(function (self $document): void {
            $originalStatus = $document->getOriginal('status');

            if (! $originalStatus instanceof CustodyDocumentStatus) {
                $originalStatus = CustodyDocumentStatus::tryFrom((string) $originalStatus);
            }

            if ($originalStatus !== CustodyDocumentStatus::Draft && ! $document->allowStateTransition) {
                $dirtyKeys = array_keys($document->getDirty());
                $allowedPostConfirmKeys = ['attachments', 'note', 'updated_at'];

                if (array_diff($dirtyKeys, $allowedPostConfirmKeys) !== []) {
                    throw ValidationException::withMessages([
                        'status' => __('assets::services/asset-custody.document-immutable'),
                    ]);
                }

                if ($document->isDirty('attachments')) {
                    $originalAttachments = $document->getOriginal('attachments');
                    $decoded = is_string($originalAttachments)
                        ? json_decode($originalAttachments, true)
                        : $originalAttachments;

                    if (! empty(array_filter((array) $decoded))) {
                        throw ValidationException::withMessages([
                            'attachments' => __('assets::services/asset-custody.document-immutable'),
                        ]);
                    }
                }
            }

            if (filled($document->company_id)) {
                CompanyConsistencyGuard::assert(
                    $document->company_id,
                    [$document->getAttributes()],
                    $document->companyConsistentFields(),
                );
            }
        });

        static::deleting(function (self $document): void {
            if ($document->status !== CustodyDocumentStatus::Draft) {
                throw ValidationException::withMessages([
                    'status' => __('assets::services/asset-custody.document-immutable'),
                ]);
            }
        });
    }

    public function isDraft(): bool
    {
        return $this->status === CustodyDocumentStatus::Draft;
    }

    public function isConfirmed(): bool
    {
        return $this->status === CustodyDocumentStatus::Confirmed;
    }

    public function getFromDisplayAttribute(): string
    {
        if (filled($this->from_employee_id) || filled($this->from_site_id)) {
            $employee = $this->fromEmployee?->name;
            $site = $this->fromSite?->full_name ?? $this->fromSite?->name;

            if ($employee && $site) {
                return "{$employee} — {$site}";
            }

            return $employee ?: ($site ?: '—');
        }

        if (filled($this->from_warehouse_id)) {
            return $this->fromWarehouse?->name ?? '—';
        }

        return '—';
    }

    public function getToDisplayAttribute(): string
    {
        if (filled($this->to_employee_id) || filled($this->to_site_id)) {
            $employee = $this->toEmployee?->name;
            $site = $this->toSite?->full_name ?? $this->toSite?->name;

            if ($employee && $site) {
                return "{$employee} — {$site}";
            }

            return $employee ?: ($site ?: '—');
        }

        if (filled($this->to_warehouse_id)) {
            return $this->toWarehouse?->name ?? '—';
        }

        if ($this->type === CustodyDocumentType::WriteOff) {
            return $this->write_off_reason?->getLabel() ?? $this->type->getLabel();
        }

        return '—';
    }

    public function getModelTitle(): string
    {
        return __('assets::filament/resources/custody-document.label');
    }

    public function companyConsistentFields(): array
    {
        return [
            'from_warehouse_id' => AssetWarehouse::class,
            'from_employee_id'  => Employee::class,
            'from_site_id'      => AssetSite::class,
            'to_warehouse_id'   => AssetWarehouse::class,
            'to_employee_id'    => Employee::class,
            'to_site_id'        => AssetSite::class,
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(CustodyDocumentLine::class, 'custody_document_id');
    }

    public function movements(): HasMany
    {
        return $this->hasMany(AssetMovement::class, 'custody_document_id');
    }

    public function fromWarehouse(): BelongsTo
    {
        return $this->belongsTo(AssetWarehouse::class, 'from_warehouse_id')->withTrashed();
    }

    public function fromEmployee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'from_employee_id')->withTrashed();
    }

    public function fromSite(): BelongsTo
    {
        return $this->belongsTo(AssetSite::class, 'from_site_id')->withTrashed();
    }

    public function toWarehouse(): BelongsTo
    {
        return $this->belongsTo(AssetWarehouse::class, 'to_warehouse_id')->withTrashed();
    }

    public function toEmployee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'to_employee_id')->withTrashed();
    }

    public function toSite(): BelongsTo
    {
        return $this->belongsTo(AssetSite::class, 'to_site_id')->withTrashed();
    }

    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by_user_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creator_id');
    }

    protected static function newFactory(): CustodyDocumentFactory
    {
        return CustodyDocumentFactory::new();
    }
}
