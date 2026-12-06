<?php

namespace Webkul\Asset\Filament\Resources\AssetResource\Tables;

use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ExportAction;
use Filament\Actions\ExportBulkAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Actions\ViewAction;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Webkul\Asset\Enums\AssetAccountingTreatment;
use Webkul\Asset\Enums\AssetCondition;
use Webkul\Asset\Enums\AssetProductType;
use Webkul\Asset\Enums\AssetStatus;
use Webkul\Asset\Enums\AssetTrackingMode;
use Webkul\Asset\Filament\Exports\AssetExporter;
use Webkul\Asset\Filament\Resources\AssetResource;
use Webkul\Asset\Filament\Resources\AssetResource\Actions\IssueAssetAction;
use Webkul\Asset\Filament\Resources\AssetResource\Actions\PrintAssetLabelsAction;
use Webkul\Asset\Filament\Resources\AssetResource\Actions\ReturnAssetAction;
use Webkul\Asset\Filament\Resources\AssetResource\Actions\TerminateAssetAction;
use Webkul\Asset\Filament\Resources\AssetResource\Actions\TransferAssetAction;
use Webkul\Asset\Models\Asset;
use Webkul\Asset\Models\AssetCategory;

class AssetsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->defaultPaginationPageOption(25)
            ->paginationPageOptions([10, 25, 50, 100])
            ->columns([
                TextColumn::make('asset_tag')
                    ->label(__('assets::filament/resources/asset.table.columns.asset-tag'))
                    ->searchable()
                    ->sortable()
                    ->weight('bold'),

                TextColumn::make('product.name')
                    ->label(__('assets::filament/resources/asset.table.columns.product'))
                    ->searchable()
                    ->sortable()
                    ->wrap(),

                TextColumn::make('product.type')
                    ->label(__('assets::filament/resources/asset.table.columns.product-type'))
                    ->badge()
                    ->toggleable(),

                TextColumn::make('product.tracking_mode')
                    ->label(__('assets::filament/resources/product.table.columns.tracking-mode'))
                    ->badge()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('product.model')
                    ->label(__('assets::filament/resources/asset.table.columns.model'))
                    ->placeholder('—')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('product.category.full_name')
                    ->label(__('assets::filament/resources/asset.table.columns.category'))
                    ->badge()
                    ->placeholder('—')
                    ->sortable()
                    ->toggleable(),

                TextColumn::make('serial_no')
                    ->label(__('assets::filament/resources/asset.table.columns.serial-no'))
                    ->placeholder('—')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('secondary_serial_no')
                    ->label(__('assets::filament/resources/asset.form.sections.general.fields.secondary-serial-no'))
                    ->placeholder('—')
                    ->searchable()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('initial_quantity')
                    ->label(__('assets::filament/resources/asset.infolist.sections.custody.entries.initial-quantity'))
                    ->formatStateUsing(fn ($state): string => Asset::formatQuantity($state))
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('available_quantity')
                    ->label(__('assets::filament/resources/asset.infolist.sections.custody.entries.available-quantity'))
                    ->formatStateUsing(fn ($state): string => Asset::formatQuantity($state))
                    ->sortable(),

                TextColumn::make('held_quantity')
                    ->label(__('assets::filament/resources/asset.infolist.sections.custody.entries.held-quantity'))
                    ->formatStateUsing(fn ($state): string => Asset::formatQuantity($state))
                    ->toggleable(),

                TextColumn::make('status')
                    ->label(__('assets::filament/resources/asset.table.columns.status'))
                    ->badge()
                    ->sortable(),

                TextColumn::make('condition')
                    ->label(__('assets::filament/resources/asset.table.columns.condition'))
                    ->badge()
                    ->sortable(),

                TextColumn::make('accounting_treatment')
                    ->label(__('assets::filament/resources/asset.form.sections.general.fields.accounting-treatment'))
                    ->badge()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('warehouse.name')
                    ->label(__('assets::filament/resources/asset.table.columns.warehouse'))
                    ->placeholder('—')
                    ->sortable()
                    ->wrap(),

                TextColumn::make('cost')
                    ->label(__('assets::filament/resources/asset.table.columns.cost'))
                    ->money()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('company.name')
                    ->label(__('assets::filament/resources/asset.table.columns.company'))
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('deleted_at')
                    ->label(__('assets::filament/resources/asset.table.columns.deleted-at'))
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('created_at')
                    ->label(__('assets::filament/resources/asset.table.columns.created-at'))
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('updated_at')
                    ->label(__('assets::filament/resources/asset.table.columns.updated-at'))
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->groups([
                Group::make('product.name')
                    ->label(__('assets::filament/resources/asset.table.groups.product')),
                Group::make('product.category.full_name')
                    ->label(__('assets::filament/resources/asset.table.groups.category')),
                Group::make('status')
                    ->label(__('assets::filament/resources/asset.table.groups.status')),
                Group::make('condition')
                    ->label(__('assets::filament/resources/asset.table.groups.condition')),
                Group::make('warehouse.name')
                    ->label(__('assets::filament/resources/asset.table.groups.warehouse')),
            ])
            ->filters([
                SelectFilter::make('product_type')
                    ->label(__('assets::filament/resources/asset.table.filters.product-type'))
                    ->options(AssetProductType::class)
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? $query->whereHas('product', fn (Builder $q) => $q->where('type', $data['value']))
                        : $query),

                SelectFilter::make('tracking_mode')
                    ->label(__('assets::filament/resources/product.table.columns.tracking-mode'))
                    ->options(AssetTrackingMode::class)
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? $query->whereHas('product', fn (Builder $q) => $q->where('tracking_mode', $data['value']))
                        : $query),

                SelectFilter::make('status')
                    ->label(__('assets::filament/resources/asset.table.filters.status'))
                    ->options(AssetStatus::class)
                    ->multiple(),

                SelectFilter::make('condition')
                    ->label(__('assets::filament/resources/asset.table.filters.condition'))
                    ->options(AssetCondition::class)
                    ->multiple(),

                SelectFilter::make('accounting_treatment')
                    ->label(__('assets::filament/resources/asset.form.sections.general.fields.accounting-treatment'))
                    ->options(AssetAccountingTreatment::class)
                    ->multiple(),

                SelectFilter::make('category_id')
                    ->label(__('assets::filament/resources/asset.table.filters.category'))
                    ->relationship('product.category', 'full_name')
                    ->searchable()
                    ->multiple()
                    ->query(fn (Builder $query, array $data): Builder => filled($data['values'] ?? $data['value'] ?? null)
                        ? $query->whereHas('product', fn (Builder $q) => AssetCategory::applySubtreeFilter($q, $data['values'] ?? $data['value'], 'category_id'))
                        : $query),

                SelectFilter::make('warehouse_id')
                    ->label(__('assets::filament/resources/asset.table.filters.warehouse'))
                    ->relationship('warehouse', 'name')
                    ->searchable()
                    ->multiple(),

                SelectFilter::make('product_id')
                    ->label(__('assets::filament/resources/asset.table.filters.product'))
                    ->relationship('product', 'name')
                    ->searchable()
                    ->multiple(),

                SelectFilter::make('company_id')
                    ->label(__('assets::filament/resources/asset.table.filters.company'))
                    ->relationship('company', 'name')
                    ->searchable(),
            ])
            ->recordActions([
                ViewAction::make()->hidden(fn (Asset $record): bool => $record->trashed()),
                EditAction::make()
                    ->hidden(fn (Asset $record): bool => $record->trashed())
                    ->successNotification(
                        Notification::make()
                            ->success()
                            ->title(__('assets::filament/resources/asset.table.actions.edit.notification.title'))
                            ->body(__('assets::filament/resources/asset.table.actions.edit.notification.body')),
                    ),
                ActionGroup::make([
                    IssueAssetAction::make(),
                    TransferAssetAction::make(),
                    ReturnAssetAction::make(),
                    PrintAssetLabelsAction::make(),
                    TerminateAssetAction::make('scrap', AssetStatus::Scrapped),
                    TerminateAssetAction::make('markLost', AssetStatus::Lost),
                    RestoreAction::make(),
                    DeleteAction::make()
                        ->using(function (Asset $record, DeleteAction $action): void {
                            try {
                                $record->delete();
                            } catch (ValidationException $e) {
                                Notification::make()
                                    ->danger()
                                    ->title(collect($e->errors())->flatten()->first())
                                    ->send();

                                $action->halt();
                            }
                        }),
                    ForceDeleteAction::make()
                        ->using(function (Asset $record, ForceDeleteAction $action): void {
                            try {
                                $record->forceDelete();
                            } catch (ValidationException $e) {
                                Notification::make()
                                    ->danger()
                                    ->title(collect($e->errors())->flatten()->first())
                                    ->send();

                                $action->halt();
                            }
                        }),
                ]),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    PrintAssetLabelsAction::makeBulk(),
                    DeleteBulkAction::make()
                        ->using(function (Collection $records, DeleteBulkAction $action): void {
                            try {
                                DB::transaction(fn () => $records->each->delete());
                            } catch (ValidationException $e) {
                                Notification::make()
                                    ->danger()
                                    ->title(collect($e->errors())->flatten()->first())
                                    ->send();

                                $action->halt();
                            }
                        }),
                    ForceDeleteBulkAction::make()
                        ->using(function (Collection $records, ForceDeleteBulkAction $action): void {
                            try {
                                DB::transaction(fn () => $records->each->forceDelete());
                            } catch (ValidationException $e) {
                                Notification::make()
                                    ->danger()
                                    ->title(collect($e->errors())->flatten()->first())
                                    ->send();

                                $action->halt();
                            }
                        }),
                    RestoreBulkAction::make(),
                    ExportBulkAction::make()
                        ->label(__('assets::filament/resources/asset.table.toolbar-actions.export.label'))
                        ->icon('heroicon-o-arrow-up-tray')
                        ->exporter(AssetExporter::class)
                        ->columnMappingColumns(2)
                        ->modalWidth('2xl')
                        ->chunkSize(250)
                        ->modifyQueryUsing(fn (Builder $query, array $options): Builder => AssetExporter::applyExportOptions($query, $options))
                        ->visible(fn (): bool => AssetResource::canViewAny())
                        ->authorize(fn (): bool => AssetResource::canViewAny()),
                ]),
                ExportAction::make()
                    ->label(__('assets::filament/resources/asset.table.toolbar-actions.export.label'))
                    ->icon('heroicon-o-arrow-up-tray')
                    ->exporter(AssetExporter::class)
                    ->columnMappingColumns(2)
                    ->modalWidth('2xl')
                    ->chunkSize(250)
                    ->modifyQueryUsing(fn (Builder $query, array $options): Builder => AssetExporter::applyExportOptions($query, $options))
                    ->visible(fn (): bool => AssetResource::canViewAny())
                    ->authorize(fn (): bool => AssetResource::canViewAny()),
            ]);
    }
}
