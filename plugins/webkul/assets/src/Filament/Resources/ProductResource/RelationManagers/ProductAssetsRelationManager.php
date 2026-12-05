<?php

namespace Webkul\Asset\Filament\Resources\ProductResource\RelationManagers;

use Filament\Actions\ExportAction;
use Filament\Actions\ViewAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Webkul\Asset\Enums\AssetCondition;
use Webkul\Asset\Enums\AssetStatus;
use Webkul\Asset\Filament\Exports\AssetExporter;
use Webkul\Asset\Filament\Resources\AssetResource;
use Webkul\Asset\Filament\Resources\ProductResource;
use Webkul\Asset\Models\Asset;
use Webkul\Asset\Models\AssetProduct;

class ProductAssetsRelationManager extends RelationManager
{
    protected static string $relationship = 'assets';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('assets::filament/resources/product.relation-manager.assets.title');
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        if (! $ownerRecord instanceof AssetProduct) {
            return false;
        }

        return ProductResource::canView($ownerRecord);
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        $owner = $this->getOwnerRecord();

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query
                ->with(['warehouse', 'product'])
                ->withSum('custodies', 'quantity'))
            ->defaultSort('created_at', 'desc')
            ->defaultPaginationPageOption(25)
            ->paginationPageOptions([10, 25, 50, 100])
            ->recordUrl(fn (Asset $record): string => AssetResource::getUrl('view', ['record' => $record]))
            ->columns([
                TextColumn::make('asset_tag')
                    ->label(__('assets::filament/resources/asset.table.columns.asset-tag'))
                    ->url(fn (Asset $record): string => AssetResource::getUrl('view', ['record' => $record]))
                    ->searchable()
                    ->sortable()
                    ->weight('bold'),

                TextColumn::make('serial_no')
                    ->label(__('assets::filament/resources/asset.table.columns.serial-no'))
                    ->placeholder('—')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('status')
                    ->label(__('assets::filament/resources/asset.table.columns.status'))
                    ->badge()
                    ->sortable(),

                TextColumn::make('available_quantity')
                    ->label(__('assets::filament/resources/asset.infolist.sections.custody.entries.available-quantity'))
                    ->formatStateUsing(fn ($state): string => Asset::formatQuantity($state))
                    ->sortable(),

                TextColumn::make('held_quantity')
                    ->label(__('assets::filament/resources/asset.infolist.sections.custody.entries.held-quantity'))
                    ->formatStateUsing(fn ($state): string => Asset::formatQuantity($state)),

                TextColumn::make('condition')
                    ->label(__('assets::filament/resources/asset.table.columns.condition'))
                    ->badge()
                    ->sortable(),

                TextColumn::make('cost')
                    ->label(__('assets::filament/resources/asset.table.columns.cost'))
                    ->money()
                    ->sortable()
                    ->toggleable(),

                TextColumn::make('warehouse.name')
                    ->label(__('assets::filament/resources/asset.table.columns.warehouse'))
                    ->placeholder('—')
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label(__('assets::filament/resources/asset.table.filters.status'))
                    ->options(AssetStatus::class)
                    ->multiple(),

                SelectFilter::make('condition')
                    ->label(__('assets::filament/resources/asset.table.filters.condition'))
                    ->options(AssetCondition::class)
                    ->multiple(),

                SelectFilter::make('warehouse_id')
                    ->label(__('assets::filament/resources/asset.table.filters.warehouse'))
                    ->relationship('warehouse', 'name')
                    ->searchable()
                    ->multiple(),
            ])
            ->recordActions([
                ViewAction::make()
                    ->url(fn (Asset $record): string => AssetResource::getUrl('view', ['record' => $record])),
            ])
            ->toolbarActions([
                ExportAction::make()
                    ->label(__('assets::filament/resources/asset.table.toolbar-actions.export.label'))
                    ->icon('heroicon-o-arrow-up-tray')
                    ->exporter(AssetExporter::class)
                    ->columnMappingColumns(2)
                    ->modalWidth('2xl')
                    ->chunkSize(250)
                    ->options(['context' => $owner instanceof AssetProduct ? $owner->name : null])
                    ->modifyQueryUsing(fn (Builder $query, array $options): Builder => AssetExporter::applyExportOptions($query, $options))
                    ->visible(fn (): bool => AssetResource::canViewAny())
                    ->authorize(fn (): bool => AssetResource::canViewAny()),
            ]);
    }
}
