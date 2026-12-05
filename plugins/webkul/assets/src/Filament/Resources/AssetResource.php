<?php

namespace Webkul\Asset\Filament\Resources;

use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Webkul\Asset\Filament\Resources\AssetResource\Pages\CreateAsset;
use Webkul\Asset\Filament\Resources\AssetResource\Pages\EditAsset;
use Webkul\Asset\Filament\Resources\AssetResource\Pages\ListAssets;
use Webkul\Asset\Filament\Resources\AssetResource\Pages\ViewAsset;
use Webkul\Asset\Filament\Resources\AssetResource\RelationManagers\AssetCustodiesRelationManager;
use Webkul\Asset\Filament\Resources\AssetResource\RelationManagers\AssignmentsRelationManager;
use Webkul\Asset\Filament\Resources\AssetResource\Schemas\AssetForm;
use Webkul\Asset\Filament\Resources\AssetResource\Schemas\AssetInfolist;
use Webkul\Asset\Filament\Resources\AssetResource\Tables\AssetsTable;
use Webkul\Asset\Models\Asset;
use Webkul\Security\Enums\PermissionType;
use Webkul\Support\Enums\NavigationGroup;

class AssetResource extends Resource
{
    protected static ?string $model = Asset::class;

    protected static ?string $slug = 'assets/assets';

    protected static ?string $recordTitleAttribute = 'asset_tag';

    protected static ?int $navigationSort = 1;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-computer-desktop';

    public static function getNavigationGroup(): NavigationGroup
    {
        return NavigationGroup::Assets;
    }

    public static function getModelLabel(): string
    {
        return __('assets::filament/resources/asset.title');
    }

    public static function getPluralModelLabel(): string
    {
        return __('assets::filament/resources/asset.plural-title');
    }

    public static function getNavigationLabel(): string
    {
        return __('assets::filament/resources/asset.navigation.title');
    }

    public static function getEloquentQuery(): Builder
    {
        $user = auth()->user();

        return parent::getEloquentQuery()
            ->with([
                'product.category',
                'warehouse',
                'company',
            ])
            ->when(
                $user && $user->resource_permission && $user->resource_permission !== PermissionType::GLOBAL,
                fn (Builder $query): Builder => $query->with([
                    'warehouse.custodian:id,user_id',
                    'custodies.employee:id,user_id',
                    'custodies.site.defaultCustodian:id,user_id',
                ]),
            )
            ->withSum('custodies', 'quantity');
    }

    public static function getGloballySearchableAttributes(): array
    {
        return ['asset_tag', 'serial_no', 'secondary_serial_no', 'product.name'];
    }

    public static function getGlobalSearchResultDetails(Model $record): array
    {
        return [
            __('assets::filament/resources/asset.table.columns.product')   => $record->product?->name ?? '—',
            __('assets::filament/resources/asset.table.columns.status')    => $record->status?->getLabel() ?? '—',
            __('assets::filament/resources/asset.table.columns.serial-no') => $record->serial_no ?? '—',
            ...(filled($record->secondary_serial_no) ? [
                __('assets::filament/resources/asset.form.sections.general.fields.secondary-serial-no') => $record->secondary_serial_no,
            ] : []),
        ];
    }

    public static function getGlobalSearchEloquentQuery(): Builder
    {
        return parent::getGlobalSearchEloquentQuery()->with('product');
    }

    public static function form(Schema $schema): Schema
    {
        return AssetForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return AssetsTable::configure($table);
    }

    public static function infolist(Schema $schema): Schema
    {
        return AssetInfolist::configure($schema);
    }

    public static function getRelations(): array
    {
        return [
            AssetCustodiesRelationManager::class,
            AssignmentsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index'  => ListAssets::route('/'),
            'create' => CreateAsset::route('/create'),
            'view'   => ViewAsset::route('/{record}'),
            'edit'   => EditAsset::route('/{record}/edit'),
        ];
    }
}
