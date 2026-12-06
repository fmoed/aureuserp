<?php

namespace Webkul\Asset\Filament\Resources\AssetCustodyResource\Pages;

use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;
use Webkul\Asset\Filament\Resources\AssetCustodyResource;
use Webkul\Asset\Filament\Resources\CustodyDocumentResource;
use Webkul\Asset\Settings\AssetSettings;
use Webkul\TableViews\Filament\Components\PresetView;
use Webkul\TableViews\Filament\Concerns\HasTableViews;

class ListAssetCustodies extends ListRecords
{
    use HasTableViews;

    protected static string $resource = AssetCustodyResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('createDocument')
                ->label(__('assets::filament/resources/custody-document.pages.list.header-actions.create.label'))
                ->icon('heroicon-o-document-plus')
                ->color('primary')
                ->visible(fn (): bool => CustodyDocumentResource::canCreate())
                ->url(fn (): string => CustodyDocumentResource::getUrl('create')),
        ];
    }

    public function getPresetTableViews(): array
    {
        return array_filter([
            'all' => PresetView::make(__('assets::filament/resources/asset.pages.list.tabs.all'))
                ->icon('heroicon-s-bars-3')
                ->favorite()
                ->setAsDefault(),

            'with_employees' => PresetView::make(__('assets::filament/resources/asset.pages.list.tabs.with-employees'))
                ->icon('heroicon-s-user')
                ->favorite()
                ->modifyQueryUsing(fn (Builder $query) => $query->whereNotNull('employee_id')),

            'site_assets' => app(AssetSettings::class)->enable_site_assets
                ? PresetView::make(__('assets::filament/resources/asset.pages.list.tabs.site-assets'))
                    ->icon('heroicon-s-building-office-2')
                    ->favorite()
                    ->modifyQueryUsing(fn (Builder $query) => $query->whereNull('employee_id')->whereNotNull('site_id'))
                : null,

            'overdue_return' => PresetView::make(__('assets::filament/resources/asset.pages.list.tabs.overdue-return'))
                ->icon('heroicon-s-clock')
                ->favorite()
                ->modifyQueryUsing(fn (Builder $query) => $query->whereNotNull('expected_return_at')->where('expected_return_at', '<', now()->startOfDay())),
        ]);
    }
}
