<?php

namespace Webkul\Asset\Filament\Resources\AssetSiteResource\RelationManagers;

use Filament\Actions\ExportAction;
use Filament\Actions\ViewAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\RenderHook;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\TextSize;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Filament\View\PanelsRenderHook;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Webkul\Asset\Enums\AssetCondition;
use Webkul\Asset\Filament\Exports\AssetCustodyExporter;
use Webkul\Asset\Filament\Resources\AssetResource;
use Webkul\Asset\Filament\Resources\AssetResource\Actions\ReturnAssetAction;
use Webkul\Asset\Filament\Resources\AssetResource\Actions\TransferAssetAction;
use Webkul\Asset\Filament\Resources\AssetSiteResource;
use Webkul\Asset\Models\Asset;
use Webkul\Asset\Models\AssetCategory;
use Webkul\Asset\Models\AssetCustody;
use Webkul\Asset\Models\AssetSite;
use Webkul\TableViews\Filament\Components\PresetView;
use Webkul\TableViews\Filament\Concerns\HasTableViews;

class SiteAssetsRelationManager extends RelationManager
{
    use HasTableViews;

    protected static string $relationship = 'custodies';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('assets::filament/resources/asset-site.relation-manager.site-assets.title');
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        if (! $ownerRecord instanceof AssetSite) {
            return false;
        }

        return AssetSiteResource::canView($ownerRecord);
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    /**
     * @return array<string, PresetView>
     */
    public function getPresetTableViews(): array
    {
        $owner = $this->getOwnerRecord();

        if (! $owner instanceof AssetSite) {
            return [];
        }

        $subtreeIds = AssetSite::subtreeIds((int) $owner->getKey());

        $counts = AssetCustody::query()
            ->whereIn('site_id', $subtreeIds)
            ->selectRaw('COUNT(*) as total, SUM(CASE WHEN site_id = ? THEN 1 ELSE 0 END) as direct', [$owner->id])
            ->first();

        $total = (int) ($counts->total ?? 0);
        $direct = (int) ($counts->direct ?? 0);
        $subsites = max(0, $total - $direct);

        $views = [
            'all' => PresetView::make(__('assets::filament/resources/asset-site.relation-manager.site-assets.tabs.all'))
                ->icon('heroicon-s-bars-3')
                ->favorite()
                ->setAsDefault()
                ->badge($total),
        ];

        if (count($subtreeIds) > 1) {
            $views['direct'] = PresetView::make(__('assets::filament/resources/asset-site.relation-manager.site-assets.tabs.direct'))
                ->icon('heroicon-s-building-office-2')
                ->favorite()
                ->badge($direct)
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('site_id', $owner->id));

            $views['subsites'] = PresetView::make(__('assets::filament/resources/asset-site.relation-manager.site-assets.tabs.subsites'))
                ->icon('heroicon-s-rectangle-stack')
                ->favorite()
                ->badge($subsites)
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('site_id', '!=', $owner->id));
        }

        return $views;
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                Text::make(fn (): string => static::getTitle($this->getOwnerRecord(), $this->getPageClass()))
                    ->size(TextSize::Large)
                    ->weight(FontWeight::Bold),
                $this->getTabsContentComponent(),
                RenderHook::make(PanelsRenderHook::RESOURCE_RELATION_MANAGER_BEFORE),
                EmbeddedTable::make(),
                RenderHook::make(PanelsRenderHook::RESOURCE_RELATION_MANAGER_AFTER),
            ]);
    }

    public function table(Table $table): Table
    {
        $owner = $this->getOwnerRecord();

        return $table
            ->heading(null)
            ->query(fn (): Builder => AssetCustody::query()
                ->whereIn('site_id', AssetSite::subtreeIds((int) $owner->getKey()))
                ->with(['asset.warehouse.custodian', 'product.category', 'employee', 'site.defaultCustodian']))
            ->defaultSort('issued_at', 'desc')
            ->defaultPaginationPageOption(25)
            ->paginationPageOptions([10, 25, 50, 100])
            ->columns([
                TextColumn::make('asset.asset_tag')
                    ->label(__('assets::filament/resources/asset-site.relation-manager.site-assets.columns.asset-tag'))
                    ->url(fn (AssetCustody $record): ?string => $record->asset_id ? AssetResource::getUrl('view', ['record' => $record->asset_id]) : null)
                    ->searchable()
                    ->sortable()
                    ->weight('bold'),

                TextColumn::make('product.name')
                    ->label(__('assets::filament/resources/asset-site.relation-manager.site-assets.columns.asset-name'))
                    ->url(fn (AssetCustody $record): ?string => $record->asset_id ? AssetResource::getUrl('view', ['record' => $record->asset_id]) : null)
                    ->searchable()
                    ->sortable()
                    ->wrap(),

                TextColumn::make('product.category.full_name')
                    ->label(__('assets::filament/resources/asset-site.relation-manager.site-assets.columns.category'))
                    ->badge()
                    ->placeholder('—')
                    ->toggleable(),

                TextColumn::make('site.full_name')
                    ->label(__('assets::filament/resources/asset-site.relation-manager.site-assets.columns.current-site'))
                    ->badge()
                    ->sortable(),

                TextColumn::make('asset.serial_no')
                    ->label(__('assets::filament/resources/asset-site.relation-manager.site-assets.columns.serial-no'))
                    ->searchable()
                    ->placeholder('—'),

                TextColumn::make('quantity')
                    ->label(__('assets::filament/resources/asset-custody.table.columns.quantity'))
                    ->formatStateUsing(fn ($state): string => Asset::formatQuantity($state))
                    ->sortable(),

                TextColumn::make('employee.name')
                    ->label(__('assets::filament/resources/asset-site.relation-manager.site-assets.columns.receiver'))
                    ->searchable()
                    ->placeholder('—'),

                TextColumn::make('condition')
                    ->label(__('assets::filament/resources/asset-site.relation-manager.site-assets.columns.condition-out'))
                    ->badge(),

                TextColumn::make('issued_at')
                    ->label(__('assets::filament/resources/asset-site.relation-manager.site-assets.columns.issued-at'))
                    ->dateTime()
                    ->sortable(),

                TextColumn::make('expected_return_at')
                    ->label(__('assets::filament/resources/asset-site.relation-manager.site-assets.columns.expected-return-at'))
                    ->date()
                    ->placeholder('—'),
            ])
            ->groups([
                Group::make('site.full_name')
                    ->label(__('assets::filament/resources/asset.table.groups.current-site')),
                Group::make('product.category.full_name')
                    ->label(__('assets::filament/resources/asset.table.groups.category')),
                Group::make('product.name')
                    ->label(__('assets::filament/resources/asset.table.groups.product')),
                Group::make('condition')
                    ->label(__('assets::filament/resources/asset.table.groups.condition')),
                Group::make('employee.name')
                    ->label(__('assets::filament/resources/asset.table.groups.current-employee')),
            ])
            ->filters([
                SelectFilter::make('site_id')
                    ->label(__('assets::filament/resources/asset.table.filters.current-site'))
                    ->relationship(
                        'site',
                        'full_name',
                        modifyQueryUsing: fn (Builder $query): Builder => $query
                            ->whereIn('id', AssetSite::subtreeIds((int) $this->getOwnerRecord()->getKey()))
                            ->orderBy('full_name'),
                    )
                    ->searchable()
                    ->multiple()
                    ->query(fn (Builder $query, array $data): Builder => filled($data['values'] ?? $data['value'] ?? null)
                        ? AssetSite::applySubtreeFilter($query, $data['values'] ?? $data['value'], 'site_id')
                        : $query),

                SelectFilter::make('category_id')
                    ->label(__('assets::filament/resources/asset.table.filters.category'))
                    ->relationship('product.category', 'full_name')
                    ->searchable()
                    ->multiple()
                    ->query(fn (Builder $query, array $data): Builder => filled($data['values'] ?? $data['value'] ?? null)
                        ? $query->whereHas('product', fn (Builder $q) => AssetCategory::applySubtreeFilter($q, $data['values'] ?? $data['value'], 'category_id'))
                        : $query),

                SelectFilter::make('product_id')
                    ->label(__('assets::filament/resources/asset.table.filters.product'))
                    ->relationship('product', 'name')
                    ->searchable()
                    ->multiple(),

                SelectFilter::make('condition')
                    ->label(__('assets::filament/resources/asset.table.filters.condition'))
                    ->options(AssetCondition::class)
                    ->multiple(),

                SelectFilter::make('employee_id')
                    ->label(__('assets::filament/resources/asset.table.filters.current-employee'))
                    ->relationship('employee', 'name')
                    ->searchable()
                    ->multiple(),
            ])
            ->headerActions([])
            ->recordActions([
                ViewAction::make()
                    ->url(fn (AssetCustody $record): ?string => $record->asset_id ? AssetResource::getUrl('view', ['record' => $record->asset_id]) : null),
                TransferAssetAction::make(),
                ReturnAssetAction::make(),
            ])
            ->toolbarActions([
                ExportAction::make()
                    ->label(__('assets::filament/resources/asset.table.toolbar-actions.export.label'))
                    ->icon('heroicon-o-arrow-up-tray')
                    ->exporter(AssetCustodyExporter::class)
                    ->columnMappingColumns(2)
                    ->modalWidth('2xl')
                    ->chunkSize(250)
                    ->options(['context' => $owner instanceof AssetSite ? $owner->full_name : null])
                    ->visible(fn (): bool => AssetResource::canViewAny())
                    ->authorize(fn (): bool => AssetResource::canViewAny()),
            ]);
    }
}
