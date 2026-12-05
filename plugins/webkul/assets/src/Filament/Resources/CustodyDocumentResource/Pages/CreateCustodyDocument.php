<?php

namespace Webkul\Asset\Filament\Resources\CustodyDocumentResource\Pages;

use Filament\Resources\Pages\CreateRecord;
use Webkul\Asset\Enums\AssetCondition;
use Webkul\Asset\Enums\AssetStatus;
use Webkul\Asset\Enums\CustodyDocumentType;
use Webkul\Asset\Filament\Resources\CustodyDocumentResource;
use Webkul\Asset\Models\CustodyDocument;
use Webkul\Support\Filament\Concerns\HandlesCrossCompanyException;

class CreateCustodyDocument extends CreateRecord
{
    use HandlesCrossCompanyException;

    protected static string $resource = CustodyDocumentResource::class;

    protected function afterFill(): void
    {
        $sourceId = request()->integer('duplicate_from');

        if (! $sourceId) {
            return;
        }

        $source = CustodyDocument::query()
            ->with('lines.asset.product')
            ->find($sourceId);

        if (! $source || $source->type !== CustodyDocumentType::Issue || ! auth()->user()?->can('view', $source)) {
            return;
        }

        $lines = $source->lines->map(function ($line): array {
            $asset = $line->asset;
            $isQuantityTracked = (bool) $asset?->isQuantityTracked();
            $data = [
                'asset_id'            => null,
                'product_id'          => null,
                'quantity'            => $isQuantityTracked ? (float) $line->quantity : 1,
                'max_quantity'        => null,
                'is_quantity_tracked' => $isQuantityTracked,
                'condition_after'     => $line->condition_after?->value ?? $asset?->condition?->value ?? AssetCondition::New->value,
                'note'                => $line->note,
                'locked_product_id'   => $line->product_id,
                'locked_product_name' => $asset?->product?->name,
            ];

            if (! $isQuantityTracked || $asset->status !== AssetStatus::Available || (float) $asset->available_quantity <= 0) {
                return $data;
            }

            $availableQuantity = (float) $asset->available_quantity;

            return [
                ...$data,
                'asset_id'            => $asset->getKey(),
                'product_id'          => $line->product_id,
                'quantity'            => min((float) $line->quantity, $availableQuantity),
                'max_quantity'        => $availableQuantity,
                'locked_product_id'   => null,
                'locked_product_name' => null,
            ];
        })->all();

        $data = [
            ...$this->data,
            'company_id'         => $source->company_id,
            'type'               => $source->type->value,
            'from_warehouse_id'  => $source->from_warehouse_id,
            'recipient_mode'     => blank($source->to_employee_id) && filled($source->to_site_id) ? 'site_asset' : 'employee_custody',
            'to_employee_id'     => null,
            'to_site_id'         => $source->to_site_id,
            'expected_return_at' => $source->expected_return_at,
            'occurred_at'        => now(),
            'note'               => $source->note,
            'attachments'        => [],
            'lines'              => $lines,
        ];

        $this->form->fill($data);

        $linesRepeater = $this->form->getComponentByStatePath('lines');
        $linesRepeater?->rawState($lines);
        $linesRepeater?->hydrateItems();
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
