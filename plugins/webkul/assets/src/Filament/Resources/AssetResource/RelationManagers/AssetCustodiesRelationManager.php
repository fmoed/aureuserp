<?php

namespace Webkul\Asset\Filament\Resources\AssetResource\RelationManagers;

use Filament\Actions\ActionGroup;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Webkul\Asset\Enums\AssetStatus;
use Webkul\Asset\Filament\Resources\AssetResource;
use Webkul\Asset\Filament\Resources\AssetResource\Actions\ReturnAssetAction;
use Webkul\Asset\Filament\Resources\AssetResource\Actions\TerminateAssetAction;
use Webkul\Asset\Filament\Resources\AssetResource\Actions\TransferAssetAction;
use Webkul\Asset\Filament\Resources\CustodyDocumentResource;
use Webkul\Asset\Models\Asset;
use Webkul\Asset\Models\AssetCustody;

class AssetCustodiesRelationManager extends RelationManager
{
    protected static string $relationship = 'custodies';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('assets::filament/resources/asset-custody.plural-label');
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        if (! $ownerRecord instanceof Asset || $ownerRecord->isConsumable()) {
            return false;
        }

        return AssetResource::canView($ownerRecord);
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with([
                'asset.product',
                'asset.warehouse.custodian',
                'employee.department',
                'site.defaultCustodian',
                'lastDocument',
            ]))
            ->defaultSort('issued_at', 'desc')
            ->columns([
                TextColumn::make('employee.name')
                    ->label(__('assets::filament/resources/asset-custody.table.columns.employee'))
                    ->placeholder('—')
                    ->searchable()
                    ->weight('bold'),

                TextColumn::make('site.full_name')
                    ->label(__('assets::filament/resources/asset-custody.table.columns.site'))
                    ->placeholder('—')
                    ->badge(),

                TextColumn::make('quantity')
                    ->label(__('assets::filament/resources/asset-custody.table.columns.quantity'))
                    ->formatStateUsing(fn ($state): string => Asset::formatQuantity($state))
                    ->sortable(),

                TextColumn::make('condition')
                    ->label(__('assets::filament/resources/asset-custody.table.columns.condition'))
                    ->badge(),

                TextColumn::make('issued_at')
                    ->label(__('assets::filament/resources/asset-custody.table.columns.issued-at'))
                    ->dateTime()
                    ->sortable(),

                TextColumn::make('expected_return_at')
                    ->label(__('assets::filament/resources/asset-custody.table.columns.expected-return-at'))
                    ->date()
                    ->placeholder('—')
                    ->color(fn (AssetCustody $record): ?string => $record->isOverdue() ? 'danger' : null),

                TextColumn::make('lastDocument.number')
                    ->label(__('assets::filament/resources/custody-document.table.columns.number'))
                    ->placeholder('—')
                    ->url(fn (AssetCustody $record): ?string => $record->last_document_id
                        ? CustodyDocumentResource::getUrl('view', ['record' => $record->last_document_id])
                        : null),
            ])
            ->recordActions([
                ReturnAssetAction::make(),
                TransferAssetAction::make(),
                ActionGroup::make([
                    TerminateAssetAction::make('scrap', AssetStatus::Scrapped),
                    TerminateAssetAction::make('markLost', AssetStatus::Lost),
                ]),
            ]);
    }
}
