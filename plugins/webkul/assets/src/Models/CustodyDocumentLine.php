<?php

namespace Webkul\Asset\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;
use Webkul\Asset\Enums\AssetCondition;
use Webkul\Asset\Enums\CustodyDocumentStatus;

class CustodyDocumentLine extends Model
{
    protected $table = 'custody_document_lines';

    protected $fillable = [
        'custody_document_id',
        'asset_id',
        'product_id',
        'custody_id',
        'from_site_id',
        'quantity',
        'condition_before',
        'condition_after',
        'unit_cost',
        'note',
    ];

    protected $casts = [
        'quantity'         => 'decimal:4',
        'condition_before' => AssetCondition::class,
        'condition_after'  => AssetCondition::class,
        'unit_cost'        => 'decimal:4',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $line): void {
            if (filled($line->asset_id)) {
                $asset = Asset::withoutGlobalScopes()->with('product')->find($line->asset_id);

                if ($asset) {
                    if (blank($line->product_id) || blank($line->unit_cost)) {
                        $line->product_id ??= $asset->product_id;
                        $line->unit_cost ??= $asset->unit_cost ?? $asset->cost;
                        $line->condition_before ??= $asset->condition;
                        $line->condition_after ??= $line->condition_before;
                    }

                    if (! $asset->isQuantityTracked()) {
                        $line->quantity = 1;
                    }
                }
            }

            if ((float) $line->quantity <= 0) {
                throw ValidationException::withMessages([
                    'quantity' => __('assets::services/asset-custody.quantity-must-be-positive'),
                ]);
            }

            if ($line->exists) {
                $doc = CustodyDocument::withoutGlobalScopes()->find($line->custody_document_id);

                if ($doc && $doc->status !== CustodyDocumentStatus::Draft && ! $doc->allowStateTransition) {
                    throw ValidationException::withMessages([
                        'status' => __('assets::services/asset-custody.document-immutable'),
                    ]);
                }
            }
        });

        static::deleting(function (self $line): void {
            $doc = CustodyDocument::withoutGlobalScopes()->find($line->custody_document_id);

            if ($doc && $doc->status !== CustodyDocumentStatus::Draft) {
                throw ValidationException::withMessages([
                    'status' => __('assets::services/asset-custody.document-immutable'),
                ]);
            }
        });
    }

    public function document(): BelongsTo
    {
        return $this->belongsTo(CustodyDocument::class, 'custody_document_id');
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class, 'asset_id')->withTrashed();
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(AssetProduct::class, 'product_id')->withTrashed();
    }

    public function custody(): BelongsTo
    {
        return $this->belongsTo(AssetCustody::class, 'custody_id');
    }

    public function fromSite(): BelongsTo
    {
        return $this->belongsTo(AssetSite::class, 'from_site_id')->withTrashed();
    }
}
