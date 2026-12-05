<?php

namespace Webkul\Asset\Filament\Resources;

use BackedEnum;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\ExportAction;
use Filament\Actions\ExportBulkAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Webkul\Asset\Enums\AssetCondition;
use Webkul\Asset\Enums\AssetSiteUsage;
use Webkul\Asset\Enums\AssetStatus;
use Webkul\Asset\Enums\CustodyDocumentType;
use Webkul\Asset\Filament\Clusters\Custody;
use Webkul\Asset\Filament\Exports\AssetCustodyExporter;
use Webkul\Asset\Filament\Resources\AssetCustodyResource\Pages\ListAssetCustodies;
use Webkul\Asset\Filament\Resources\AssetResource\Actions\Concerns\HasCustodyHolderFields;
use Webkul\Asset\Filament\Resources\AssetResource\Actions\ReturnAssetAction;
use Webkul\Asset\Filament\Resources\AssetResource\Actions\TerminateAssetAction;
use Webkul\Asset\Filament\Resources\AssetResource\Actions\TransferAssetAction;
use Webkul\Asset\Models\Asset;
use Webkul\Asset\Models\AssetCategory;
use Webkul\Asset\Models\AssetCustody;
use Webkul\Asset\Models\AssetSite;
use Webkul\Asset\Services\CustodyDocumentService;
use Webkul\Security\Enums\PermissionType;

class AssetCustodyResource extends Resource
{
    use HasCustodyHolderFields;

    protected static ?string $model = AssetCustody::class;

    protected static ?string $slug = 'active';

    protected static ?string $cluster = Custody::class;

    protected static ?int $navigationSort = 1;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-user-group';

    public static function getNavigationLabel(): string
    {
        return __('assets::filament/resources/asset-custody.navigation.title');
    }

    public static function getModelLabel(): string
    {
        return __('assets::filament/resources/asset-custody.label');
    }

    public static function getPluralModelLabel(): string
    {
        return __('assets::filament/resources/asset-custody.plural-label');
    }

    public static function getEloquentQuery(): Builder
    {
        $user = auth()->user();

        return parent::getEloquentQuery()
            ->with([
                'asset.warehouse',
                'product.category',
                'employee.department',
                'site',
                'lastDocument',
                'company',
            ])
            ->when(
                $user && $user->resource_permission && $user->resource_permission !== PermissionType::GLOBAL,
                fn (Builder $query): Builder => $query->with([
                    'asset.warehouse.custodian:id,user_id',
                    'site.defaultCustodian:id,user_id',
                ]),
            );
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('issued_at', 'desc')
            ->defaultPaginationPageOption(25)
            ->paginationPageOptions([10, 25, 50, 100])
            ->columns([
                TextColumn::make('asset.asset_tag')
                    ->label(__('assets::filament/resources/asset-custody.table.columns.asset-tag'))
                    ->url(fn (AssetCustody $record): ?string => $record->asset_id ? AssetResource::getUrl('view', ['record' => $record->asset_id]) : null)
                    ->searchable()
                    ->sortable()
                    ->weight('bold'),

                TextColumn::make('product.name')
                    ->label(__('assets::filament/resources/asset-custody.table.columns.product'))
                    ->searchable()
                    ->sortable()
                    ->wrap(),

                TextColumn::make('product.category.full_name')
                    ->label(__('assets::filament/resources/asset-custody.table.columns.category'))
                    ->badge()
                    ->placeholder('—')
                    ->toggleable(),

                TextColumn::make('asset.serial_no')
                    ->label(__('assets::filament/resources/asset-custody.table.columns.serial-no'))
                    ->placeholder('—')
                    ->searchable()
                    ->toggleable(),

                TextColumn::make('asset.secondary_serial_no')
                    ->label(__('assets::filament/resources/asset.form.sections.general.fields.secondary-serial-no'))
                    ->placeholder('—')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('quantity')
                    ->label(__('assets::filament/resources/asset-custody.table.columns.quantity'))
                    ->formatStateUsing(fn ($state): string => Asset::formatQuantity($state))
                    ->sortable()
                    ->summarize(Sum::make()),

                TextColumn::make('employee.name')
                    ->label(__('assets::filament/resources/asset-custody.table.columns.employee'))
                    ->placeholder('—')
                    ->searchable()
                    ->sortable()
                    ->wrap(),

                TextColumn::make('employee.department.name')
                    ->label(__('assets::filament/resources/asset-custody.table.columns.department'))
                    ->placeholder('—')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('site.full_name')
                    ->label(__('assets::filament/resources/asset-custody.table.columns.site'))
                    ->placeholder('—')
                    ->badge()
                    ->sortable(),

                TextColumn::make('condition')
                    ->label(__('assets::filament/resources/asset-custody.table.columns.condition'))
                    ->badge()
                    ->sortable(),

                TextColumn::make('issued_at')
                    ->label(__('assets::filament/resources/asset-custody.table.columns.issued-at'))
                    ->dateTime()
                    ->sortable(),

                TextColumn::make('expected_return_at')
                    ->label(__('assets::filament/resources/asset-custody.table.columns.expected-return-at'))
                    ->date()
                    ->placeholder('—')
                    ->color(fn (AssetCustody $record): ?string => $record->isOverdue() ? 'danger' : null)
                    ->sortable(),

                TextColumn::make('lastDocument.number')
                    ->label(__('assets::filament/resources/custody-document.table.columns.number'))
                    ->placeholder('—')
                    ->url(fn (AssetCustody $record): ?string => $record->last_document_id
                        ? CustodyDocumentResource::getUrl('view', ['record' => $record->last_document_id])
                        : null)
                    ->toggleable(),

                TextColumn::make('note')
                    ->label(__('assets::filament/resources/asset-custody.table.columns.note'))
                    ->limit(40)
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->groups([
                Group::make('employee.name')
                    ->label(__('assets::filament/resources/asset.table.groups.current-employee')),
                Group::make('site.full_name')
                    ->label(__('assets::filament/resources/asset.table.groups.current-site')),
                Group::make('product.name')
                    ->label(__('assets::filament/resources/asset.table.groups.product')),
                Group::make('product.category.full_name')
                    ->label(__('assets::filament/resources/asset.table.groups.category')),
                Group::make('condition')
                    ->label(__('assets::filament/resources/asset.table.groups.condition')),
            ])
            ->filters([
                SelectFilter::make('employee_id')
                    ->label(__('assets::filament/resources/asset.table.filters.current-employee'))
                    ->relationship('employee', 'name')
                    ->searchable()
                    ->multiple(),

                SelectFilter::make('department_id')
                    ->label(__('assets::filament/resources/asset.table.filters.department'))
                    ->relationship('employee.department', 'name')
                    ->searchable()
                    ->multiple(),

                SelectFilter::make('site_id')
                    ->label(__('assets::filament/resources/asset.table.filters.current-site'))
                    ->relationship('site', 'full_name')
                    ->searchable()
                    ->multiple()
                    ->query(fn (Builder $query, array $data): Builder => filled($data['values'] ?? $data['value'] ?? null)
                        ? AssetSite::applySubtreeFilter($query, $data['values'] ?? $data['value'], 'site_id')
                        : $query),

                SelectFilter::make('site_usage_type')
                    ->label(__('assets::filament/resources/asset.table.filters.site-usage-type'))
                    ->options(AssetSiteUsage::class)
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? $query->whereHas('site', fn (Builder $q) => $q->where('usage_type', $data['value']))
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
            ])
            ->recordActions([
                ReturnAssetAction::make(),
                TransferAssetAction::make(),
                ActionGroup::make([
                    TerminateAssetAction::make('scrap', AssetStatus::Scrapped),
                    TerminateAssetAction::make('markLost', AssetStatus::Lost),
                ]),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('bulkReturn')
                        ->label(__('assets::filament/resources/asset-custody.actions.bulk-return.label'))
                        ->icon('heroicon-o-arrow-uturn-left')
                        ->color('success')
                        ->authorize(fn (): bool => CustodyDocumentResource::canCreate())
                        ->schema([
                            Select::make('to_warehouse_id')
                                ->label(__('assets::filament/resources/asset.actions.return.fields.warehouse'))
                                ->options(fn (): array => static::warehouseOptions((int) (current_company_id() ?: 0)))
                                ->default(fn (): ?int => Asset::resolveDefaultWarehouseId(current_company_id()))
                                ->searchable()
                                ->required(),

                            DateTimePicker::make('occurred_at')
                                ->label(__('assets::filament/resources/asset.actions.return.fields.ended-at'))
                                ->default(now())
                                ->required(),

                            Textarea::make('note')
                                ->label(__('assets::filament/resources/asset.actions.return.fields.return-note'))
                                ->rows(3),
                        ])
                        ->action(function (Collection $records, array $data, BulkAction $action): void {
                            try {
                                $records->loadMissing('asset');
                                $grouped = $records->groupBy(fn (AssetCustody $c): string => $c->company_id.':'.($c->employee_id ?? 0));
                                $service = app(CustodyDocumentService::class);

                                foreach ($grouped as $group) {
                                    /** @var AssetCustody $first */
                                    $first = $group->first();

                                    $lines = $group->map(fn (AssetCustody $custody): array => [
                                        'asset_id'         => $custody->asset_id,
                                        'product_id'       => $custody->product_id,
                                        'custody_id'       => $custody->id,
                                        'from_site_id'     => $custody->site_id,
                                        'quantity'         => $custody->quantity,
                                        'condition_before' => $custody->condition,
                                        'condition_after'  => $custody->condition,
                                        'unit_cost'        => $custody->asset?->unit_cost ?? $custody->asset?->cost,
                                        'note'             => $data['note'] ?? null,
                                    ])->values()->all();

                                    $service->createAndConfirm(
                                        header: [
                                            'company_id'           => $first->company_id,
                                            'type'                 => CustodyDocumentType::Return,
                                            'source'               => 'quick_action',
                                            'from_employee_id'     => $first->employee_id,
                                            'from_site_id'         => $group->pluck('site_id')->unique()->count() === 1 ? $first->site_id : null,
                                            'to_warehouse_id'      => (int) $data['to_warehouse_id'],
                                            'occurred_at'          => $data['occurred_at'] ?? now(),
                                            'note'                 => $data['note'] ?? null,
                                            'creator_id'           => Auth::id(),
                                            'confirmed_by_user_id' => Auth::id(),
                                        ],
                                        lines: $lines,
                                    );
                                }
                            } catch (ValidationException $e) {
                                Notification::make()
                                    ->danger()
                                    ->title(collect($e->errors())->flatten()->first())
                                    ->send();

                                $action->halt();

                                return;
                            }

                            Notification::make()
                                ->success()
                                ->title(__('assets::filament/resources/asset.actions.return.notification.title'))
                                ->body(__('assets::filament/resources/asset.actions.return.notification.body'))
                                ->send();
                        }),
                    ExportBulkAction::make()
                        ->label(__('assets::filament/resources/asset.table.toolbar-actions.export.label'))
                        ->icon('heroicon-o-arrow-up-tray')
                        ->exporter(AssetCustodyExporter::class)
                        ->columnMappingColumns(2)
                        ->modalWidth('2xl')
                        ->chunkSize(250)
                        ->visible(fn (): bool => static::canViewAny())
                        ->authorize(fn (): bool => static::canViewAny()),
                ]),
                ExportAction::make()
                    ->label(__('assets::filament/resources/asset.table.toolbar-actions.export.label'))
                    ->icon('heroicon-o-arrow-up-tray')
                    ->exporter(AssetCustodyExporter::class)
                    ->columnMappingColumns(2)
                    ->modalWidth('2xl')
                    ->chunkSize(250)
                    ->visible(fn (): bool => static::canViewAny())
                    ->authorize(fn (): bool => static::canViewAny()),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAssetCustodies::route('/'),
        ];
    }
}
