<?php

namespace Webkul\Asset\Filament\Exports;

use Filament\Actions\Exports\ExportColumn;
use Filament\Actions\Exports\Exporter;
use Filament\Actions\Exports\Models\Export;
use Illuminate\Database\Eloquent\Builder;
use Webkul\Asset\Filament\Exports\Concerns\FormatsAssetExportFileName;
use Webkul\Asset\Models\AssetCustody;

class AssetCustodyExporter extends Exporter
{
    use FormatsAssetExportFileName;

    protected static ?string $model = AssetCustody::class;

    public static function modifyQuery(Builder $query): Builder
    {
        return $query
            ->when(auth()->check(), fn (Builder $q) => $q->whereIn('company_id', auth()->user()->allowedCompanies()->pluck('companies.id')->push(auth()->user()->default_company_id)->filter()->unique()->values()->all()))
            ->with([
                'asset',
                'product.category',
                'employee.department',
                'site.siteType',
                'lastDocument',
                'company',
            ]);
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public static function applyExportOptions(Builder $query, array $options): Builder
    {
        return $query;
    }

    /**
     * @return array<int, string|null>
     */
    protected static function fileNameSegments(Export $export): array
    {
        $options = $export->getOptions();

        return filled($options['context'] ?? null) ? [(string) $options['context']] : [];
    }

    public static function getColumns(): array
    {
        return [
            ExportColumn::make('asset.asset_tag')
                ->label(__('assets::filament/exports/asset.columns.asset-tag')),

            ExportColumn::make('product.name')
                ->label(__('assets::filament/exports/asset.columns.product')),

            ExportColumn::make('product.category.full_name')
                ->label(__('assets::filament/exports/asset.columns.category')),

            ExportColumn::make('asset.serial_no')
                ->label(__('assets::filament/exports/asset.columns.serial-no')),

            ExportColumn::make('asset.secondary_serial_no')
                ->label(__('assets::filament/exports/asset.columns.secondary-serial-no')),

            ExportColumn::make('quantity')
                ->label(__('assets::filament/exports/asset.columns.quantity')),

            ExportColumn::make('condition')
                ->label(__('assets::filament/exports/asset.columns.condition'))
                ->formatStateUsing(fn ($state) => is_object($state) ? ($state->getLabel() ?? $state->value ?? '') : (string) $state),

            ExportColumn::make('employee.name')
                ->label(__('assets::filament/exports/asset.columns.current-employee')),

            ExportColumn::make('employee.department.name')
                ->label(__('assets::filament/exports/asset.columns.department')),

            ExportColumn::make('site.full_name')
                ->label(__('assets::filament/exports/asset.columns.current-site')),

            ExportColumn::make('issued_at')
                ->label(__('assets::filament/exports/asset.columns.issued-at')),

            ExportColumn::make('expected_return_at')
                ->label(__('assets::filament/exports/asset.columns.expected-return-at')),

            ExportColumn::make('lastDocument.number')
                ->label(__('assets::filament/resources/custody-document.table.columns.number')),

            ExportColumn::make('note')
                ->label(__('assets::filament/exports/asset.columns.custody-note'))
                ->enabledByDefault(false),

            ExportColumn::make('company.name')
                ->label(__('assets::filament/exports/asset.columns.company'))
                ->enabledByDefault(false),
        ];
    }

    public static function getCompletedNotificationBody(Export $export): string
    {
        $body = __('assets::filament/exports/asset.notification.completed', [
            'count' => number_format($export->successful_rows),
        ]);

        if ($failedRowsCount = $export->getFailedRowsCount()) {
            $body .= ' '.__('assets::filament/exports/asset.notification.failed', [
                'count' => number_format($failedRowsCount),
            ]);
        }

        return $body;
    }
}
