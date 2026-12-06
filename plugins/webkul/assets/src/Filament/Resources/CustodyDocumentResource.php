<?php

namespace Webkul\Asset\Filament\Resources;

use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Webkul\Asset\Filament\Clusters\Custody;
use Webkul\Asset\Filament\Resources\CustodyDocumentResource\Pages\CreateCustodyDocument;
use Webkul\Asset\Filament\Resources\CustodyDocumentResource\Pages\EditCustodyDocument;
use Webkul\Asset\Filament\Resources\CustodyDocumentResource\Pages\ListCustodyDocuments;
use Webkul\Asset\Filament\Resources\CustodyDocumentResource\Pages\ViewCustodyDocument;
use Webkul\Asset\Filament\Resources\CustodyDocumentResource\Schemas\CustodyDocumentForm;
use Webkul\Asset\Filament\Resources\CustodyDocumentResource\Schemas\CustodyDocumentInfolist;
use Webkul\Asset\Filament\Resources\CustodyDocumentResource\Tables\CustodyDocumentsTable;
use Webkul\Asset\Models\CustodyDocument;
use Webkul\Security\Enums\PermissionType;

class CustodyDocumentResource extends Resource
{
    protected static ?string $model = CustodyDocument::class;

    protected static ?string $slug = 'documents';

    protected static ?string $recordTitleAttribute = 'number';

    protected static ?string $cluster = Custody::class;

    protected static ?int $navigationSort = 2;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-document-text';

    public static function getNavigationLabel(): string
    {
        return __('assets::filament/resources/custody-document.navigation.title');
    }

    public static function getModelLabel(): string
    {
        return __('assets::filament/resources/custody-document.label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('assets::filament/resources/custody-document.plural-label');
    }

    public static function getEloquentQuery(): Builder
    {
        $user = auth()->user();

        return parent::getEloquentQuery()
            ->with([
                'fromWarehouse',
                'fromEmployee',
                'fromSite',
                'toWarehouse',
                'toEmployee',
                'toSite',
                'confirmedBy',
                'creator',
                'company',
            ])
            ->when(
                $user && $user->resource_permission && $user->resource_permission !== PermissionType::GLOBAL,
                fn (Builder $query): Builder => $query->with([
                    'fromWarehouse.custodian:id,user_id',
                    'toWarehouse.custodian:id,user_id',
                    'fromSite.defaultCustodian:id,user_id',
                    'toSite.defaultCustodian:id,user_id',
                ]),
            )
            ->withCount('lines');
    }

    public static function getGloballySearchableAttributes(): array
    {
        return ['number'];
    }

    public static function getGlobalSearchResultDetails(Model $record): array
    {
        return [
            __('assets::filament/resources/custody-document.form.fields.type')          => $record->type?->getLabel() ?? '—',
            __('assets::filament/resources/custody-document.table.columns.status')      => $record->status?->getLabel() ?? '—',
            __('assets::filament/resources/custody-document.table.columns.occurred-at') => $record->occurred_at?->format('Y-m-d H:i') ?? '—',
        ];
    }

    public static function form(Schema $schema): Schema
    {
        return CustodyDocumentForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return CustodyDocumentsTable::configure($table);
    }

    public static function infolist(Schema $schema): Schema
    {
        return CustodyDocumentInfolist::configure($schema);
    }

    public static function getPages(): array
    {
        return [
            'index'  => ListCustodyDocuments::route('/'),
            'create' => CreateCustodyDocument::route('/create'),
            'view'   => ViewCustodyDocument::route('/{record}'),
            'edit'   => EditCustodyDocument::route('/{record}/edit'),
        ];
    }
}
