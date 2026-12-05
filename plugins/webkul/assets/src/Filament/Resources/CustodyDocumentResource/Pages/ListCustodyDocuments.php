<?php

namespace Webkul\Asset\Filament\Resources\CustodyDocumentResource\Pages;

use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;
use Webkul\Asset\Enums\CustodyDocumentStatus;
use Webkul\Asset\Enums\CustodyDocumentType;
use Webkul\Asset\Filament\Resources\CustodyDocumentResource;
use Webkul\TableViews\Filament\Components\PresetView;
use Webkul\TableViews\Filament\Concerns\HasTableViews;

class ListCustodyDocuments extends ListRecords
{
    use HasTableViews;

    protected static string $resource = CustodyDocumentResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label(__('assets::filament/resources/custody-document.pages.list.header-actions.create.label'))
                ->icon('heroicon-o-plus-circle'),
        ];
    }

    public function getPresetTableViews(): array
    {
        return [
            'all' => PresetView::make(__('assets::filament/resources/asset.pages.list.tabs.all'))
                ->icon('heroicon-s-bars-3')
                ->favorite()
                ->setAsDefault(),

            'draft' => PresetView::make(__('assets::enums/custody-document-status.draft'))
                ->icon('heroicon-s-pencil-square')
                ->favorite()
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', CustodyDocumentStatus::Draft)),

            'confirmed' => PresetView::make(__('assets::enums/custody-document-status.confirmed'))
                ->icon('heroicon-s-check-badge')
                ->favorite()
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', CustodyDocumentStatus::Confirmed)),

            'issues' => PresetView::make(__('assets::enums/custody-document-type.issue'))
                ->icon('heroicon-s-arrow-right-circle')
                ->favorite()
                ->modifyQueryUsing(fn (Builder $query) => $query->where('type', CustodyDocumentType::Issue)),

            'returns' => PresetView::make(__('assets::enums/custody-document-type.return'))
                ->icon('heroicon-s-arrow-uturn-left')
                ->favorite()
                ->modifyQueryUsing(fn (Builder $query) => $query->where('type', CustodyDocumentType::Return)),
        ];
    }
}
