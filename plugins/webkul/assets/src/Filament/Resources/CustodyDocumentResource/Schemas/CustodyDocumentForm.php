<?php

namespace Webkul\Asset\Filament\Resources\CustodyDocumentResource\Schemas;

use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Webkul\Asset\Enums\AssetCondition;
use Webkul\Asset\Enums\AssetSiteUsage;
use Webkul\Asset\Enums\AssetStatus;
use Webkul\Asset\Enums\CustodyDocumentType;
use Webkul\Asset\Filament\Resources\AssetResource\Actions\Concerns\HasCustodyHolderFields;
use Webkul\Asset\Models\Asset;
use Webkul\Asset\Models\AssetCustody;
use Webkul\Asset\Models\AssetProduct;
use Webkul\Asset\Models\CustodyDocument;
use Webkul\Asset\Models\CustodyDocumentLine;
use Webkul\Asset\Settings\AssetSettings;
use Webkul\Support\Filament\Forms\Components\Repeater;

class CustodyDocumentForm
{
    use HasCustodyHolderFields;

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Group::make()
                    ->schema([
                        Section::make(__('assets::filament/resources/custody-document.form.sections.general'))
                            ->schema([
                                Select::make('type')
                                    ->label(__('assets::filament/resources/custody-document.form.fields.type'))
                                    ->options(CustodyDocumentType::class)
                                    ->default(CustodyDocumentType::Issue)
                                    ->required()
                                    ->live()
                                    ->disabled(fn (?Model $record): bool => $record instanceof CustodyDocument && ! $record->isDraft()),

                                Select::make('write_off_reason')
                                    ->label(__('assets::filament/resources/custody-document.form.fields.write-off-reason'))
                                    ->options([
                                        AssetStatus::Scrapped->value => AssetStatus::Scrapped->getLabel(),
                                        AssetStatus::Lost->value     => AssetStatus::Lost->getLabel(),
                                    ])
                                    ->default(AssetStatus::Scrapped->value)
                                    ->visible(fn (Get $get): bool => static::typeValue($get) === CustodyDocumentType::WriteOff->value)
                                    ->required(fn (Get $get): bool => static::typeValue($get) === CustodyDocumentType::WriteOff->value),

                                DateTimePicker::make('occurred_at')
                                    ->label(__('assets::filament/resources/custody-document.table.columns.occurred-at'))
                                    ->default(now())
                                    ->required(),

                                Select::make('from_warehouse_id')
                                    ->label(__('assets::filament/resources/custody-document.form.fields.from-warehouse'))
                                    ->options(fn (Get $get): array => static::warehouseOptions((int) ($get('company_id') ?: current_company_id() ?: 0)))
                                    ->default(fn (Get $get): ?int => Asset::resolveDefaultWarehouseId($get('company_id') ?: current_company_id()))
                                    ->searchable()
                                    ->live()
                                    ->visible(fn (Get $get): bool => in_array(static::typeValue($get), [
                                        CustodyDocumentType::Issue->value,
                                        CustodyDocumentType::WriteOff->value,
                                    ], true))
                                    ->required(fn (Get $get): bool => static::typeValue($get) === CustodyDocumentType::Issue->value),

                                Select::make('from_employee_id')
                                    ->label(__('assets::filament/resources/custody-document.form.fields.from-employee'))
                                    ->getSearchResultsUsing(fn (string $search, Get $get): array => static::searchEmployeeOptions($search, (int) ($get('company_id') ?: current_company_id() ?: 0)))
                                    ->getOptionLabelUsing(fn (mixed $value, Get $get): ?string => static::resolveEmployeeOptionLabel($value, (int) ($get('company_id') ?: current_company_id() ?: 0)))
                                    ->searchable()
                                    ->live()
                                    ->required(fn (Get $get): bool => in_array(static::typeValue($get), [
                                        CustodyDocumentType::Return->value,
                                        CustodyDocumentType::Transfer->value,
                                    ], true) && blank($get('from_site_id')))
                                    ->afterStateUpdated(fn (Set $set): mixed => $set('lines', []))
                                    ->visible(fn (Get $get): bool => in_array(static::typeValue($get), [
                                        CustodyDocumentType::Return->value,
                                        CustodyDocumentType::Transfer->value,
                                        CustodyDocumentType::WriteOff->value,
                                    ], true))
                                    ->suffixAction(
                                        Action::make('loadEmployeeCustodies')
                                            ->label(__('assets::filament/resources/custody-document.actions.load-custodies.label'))
                                            ->icon('heroicon-o-arrow-down-on-square-stack')
                                            ->visible(fn (Get $get): bool => filled($get('from_employee_id')))
                                            ->action(function (Get $get, Set $set): void {
                                                $employeeId = (int) $get('from_employee_id');
                                                $companyId = (int) ($get('company_id') ?: current_company_id() ?: 0);

                                                $custodies = AssetCustody::withoutGlobalScopes()
                                                    ->with(['asset.product'])
                                                    ->where('company_id', $companyId)
                                                    ->where('employee_id', $employeeId)
                                                    ->get();

                                                $lines = $custodies->mapWithKeys(function (AssetCustody $c): array {
                                                    $isQuantityTracked = (bool) $c->asset?->isQuantityTracked();

                                                    return [(string) Str::uuid() => [
                                                        'asset_id'            => $c->asset_id,
                                                        'product_id'          => $c->product_id,
                                                        'custody_id'          => $c->id,
                                                        'from_site_id'        => $c->site_id,
                                                        'is_quantity_tracked' => $isQuantityTracked,
                                                        'max_quantity'        => (float) $c->quantity,
                                                        'quantity'            => $isQuantityTracked ? (float) $c->quantity : 1,
                                                        'condition_before'    => $c->condition?->value ?? AssetCondition::Good->value,
                                                        'condition_after'     => $c->condition?->value ?? AssetCondition::Good->value,
                                                        'unit_cost'           => (float) ($c->asset?->unit_cost ?? $c->asset?->cost ?? 0),
                                                        'note'                => null,
                                                    ]];
                                                })->all();

                                                $set('lines', $lines);
                                            })
                                    ),

                                Select::make('from_site_id')
                                    ->label(__('assets::filament/resources/custody-document.form.fields.from-site'))
                                    ->options(fn (Get $get): array => static::siteOptions((int) ($get('company_id') ?: current_company_id() ?: 0)))
                                    ->searchable()
                                    ->live()
                                    ->required(fn (Get $get): bool => in_array(static::typeValue($get), [
                                        CustodyDocumentType::Return->value,
                                        CustodyDocumentType::Transfer->value,
                                    ], true) && blank($get('from_employee_id')))
                                    ->afterStateUpdated(fn (Set $set): mixed => $set('lines', []))
                                    ->visible(fn (Get $get): bool => in_array(static::typeValue($get), [
                                        CustodyDocumentType::Return->value,
                                        CustodyDocumentType::Transfer->value,
                                        CustodyDocumentType::WriteOff->value,
                                    ], true)),

                                Select::make('to_warehouse_id')
                                    ->label(__('assets::filament/resources/custody-document.form.fields.to-warehouse'))
                                    ->options(fn (Get $get): array => static::warehouseOptions((int) ($get('company_id') ?: current_company_id() ?: 0)))
                                    ->default(fn (Get $get): ?int => Asset::resolveDefaultWarehouseId($get('company_id') ?: current_company_id()))
                                    ->searchable()
                                    ->visible(fn (Get $get): bool => static::typeValue($get) === CustodyDocumentType::Return->value)
                                    ->required(fn (Get $get): bool => static::typeValue($get) === CustodyDocumentType::Return->value),

                                Radio::make('recipient_mode')
                                    ->label(__('assets::filament/resources/asset.actions.issue.fields.allocation-mode'))
                                    ->options(fn (): array => array_filter([
                                        'employee_custody' => __('assets::filament/resources/asset.actions.issue.fields.allocation-modes.employee-custody'),
                                        'site_asset'       => app(AssetSettings::class)->enable_site_assets ? __('assets::filament/resources/asset.actions.issue.fields.allocation-modes.site-asset') : null,
                                    ]))
                                    ->default('employee_custody')
                                    ->inline()
                                    ->live()
                                    ->dehydrated(false)
                                    ->afterStateHydrated(function (Radio $component, ?Model $record): void {
                                        if ($record instanceof CustodyDocument && blank($record->to_employee_id) && filled($record->to_site_id)) {
                                            $component->state('site_asset');
                                        }
                                    })
                                    ->afterStateUpdated(function (Set $set, mixed $state): void {
                                        if ($state === 'site_asset') {
                                            $set('to_employee_id', null);
                                            $set('expected_return_at', null);
                                        }
                                    })
                                    ->visible(fn (Get $get): bool => (bool) app(AssetSettings::class)->enable_site_assets && in_array(static::typeValue($get), [
                                        CustodyDocumentType::Issue->value,
                                        CustodyDocumentType::Transfer->value,
                                    ], true))
                                    ->columnSpanFull(),

                                Select::make('to_employee_id')
                                    ->label(__('assets::filament/resources/custody-document.form.fields.to-employee'))
                                    ->getSearchResultsUsing(fn (string $search, Get $get): array => static::searchEmployeeOptions($search, (int) ($get('company_id') ?: current_company_id() ?: 0)))
                                    ->getOptionLabelUsing(fn (mixed $value, Get $get): ?string => static::resolveEmployeeOptionLabel($value, (int) ($get('company_id') ?: current_company_id() ?: 0)))
                                    ->searchable()
                                    ->visible(fn (Get $get): bool => in_array(static::typeValue($get), [
                                        CustodyDocumentType::Issue->value,
                                        CustodyDocumentType::Transfer->value,
                                    ], true) && ($get('recipient_mode') ?? 'employee_custody') === 'employee_custody')
                                    ->required(fn (Get $get): bool => in_array(static::typeValue($get), [
                                        CustodyDocumentType::Issue->value,
                                        CustodyDocumentType::Transfer->value,
                                    ], true) && ($get('recipient_mode') ?? 'employee_custody') === 'employee_custody'),

                                Select::make('to_site_id')
                                    ->label(__('assets::filament/resources/custody-document.form.fields.to-site'))
                                    ->options(fn (Get $get): array => static::siteOptions(
                                        (int) ($get('company_id') ?: current_company_id() ?: 0),
                                        ($get('recipient_mode') ?? 'employee_custody') === 'site_asset'
                                            ? AssetSiteUsage::AssetLocation
                                            : AssetSiteUsage::CustodyZone,
                                    ))
                                    ->searchable()
                                    ->visible(fn (Get $get): bool => in_array(static::typeValue($get), [
                                        CustodyDocumentType::Issue->value,
                                        CustodyDocumentType::Transfer->value,
                                    ], true))
                                    ->required(fn (Get $get): bool => in_array(static::typeValue($get), [
                                        CustodyDocumentType::Issue->value,
                                        CustodyDocumentType::Transfer->value,
                                    ], true) && (
                                        ($get('recipient_mode') ?? 'employee_custody') === 'site_asset'
                                        || (bool) app(AssetSettings::class)->require_site_on_custody
                                    )),

                                DatePicker::make('expected_return_at')
                                    ->label(__('assets::filament/resources/custody-document.infolist.entries.expected-return-at'))
                                    ->native(false)
                                    ->default(fn (): ?string => filled(app(AssetSettings::class)->default_custody_duration_days) && (int) app(AssetSettings::class)->default_custody_duration_days > 0
                                        ? now()->addDays((int) app(AssetSettings::class)->default_custody_duration_days)->toDateString()
                                        : null)
                                    ->visible(fn (Get $get): bool => in_array(static::typeValue($get), [
                                        CustodyDocumentType::Issue->value,
                                        CustodyDocumentType::Transfer->value,
                                    ], true) && ($get('recipient_mode') ?? 'employee_custody') === 'employee_custody'),
                            ])
                            ->columns(2),

                        Section::make(__('assets::filament/resources/custody-document.form.sections.lines'))
                            ->schema([
                                Repeater::make('lines')
                                    ->relationship(modifyQueryUsing: fn (Builder $query): Builder => $query->with('asset.product'))
                                    ->defaultItems(1)
                                    ->minItems(1)
                                    ->reorderable(false)
                                    ->mutateRelationshipDataBeforeFillUsing(function (array $data, ?CustodyDocument $record): array {
                                        $record?->loadMissing('lines.asset.product');
                                        $asset = $record?->lines
                                            ->firstWhere('id', $data['id'] ?? null)?->asset;

                                        $data['is_quantity_tracked'] = $asset ? $asset->isQuantityTracked() : false;

                                        return $data;
                                    })
                                    ->schema([
                                        Hidden::make('product_id'),
                                        Hidden::make('custody_id'),
                                        Hidden::make('from_site_id'),
                                        Hidden::make('condition_before'),
                                        Hidden::make('unit_cost'),
                                        Hidden::make('is_quantity_tracked')
                                            ->default(false)
                                            ->dehydrated(false),
                                        Hidden::make('max_quantity')
                                            ->default(null)
                                            ->dehydrated(false),
                                        Hidden::make('locked_product_id')
                                            ->dehydrated(false),
                                        Hidden::make('locked_product_name')
                                            ->dehydrated(false),
                                        Hidden::make('selected_asset_id')
                                            ->dehydrated(false),

                                        Select::make('asset_id')
                                            ->label(__('assets::filament/resources/asset.title'))
                                            ->helperText(fn (Get $get): ?string => filled($get('locked_product_name'))
                                                ? __('assets::filament/resources/custody-document.form.helpers.duplicated-product', ['product' => $get('locked_product_name')])
                                                : null)
                                            ->getSearchResultsUsing(fn (string $search, Get $get): array => static::searchLineAssets($search, $get, 50))
                                            ->getOptionLabelUsing(fn (mixed $value, Get $get, ?CustodyDocumentLine $record): ?string => static::resolveLineAssetLabel($value, $get, $record))
                                            ->dehydrateStateUsing(fn (mixed $state, Get $get): mixed => $get('selected_asset_id') ?: $state)
                                            ->searchable()
                                            ->searchDebounce(400)
                                            ->required()
                                            ->live()
                                            ->afterStateUpdated(function (Set $set, Get $get, mixed $state): void {
                                                if (! $state) {
                                                    $set('selected_asset_id', null);
                                                    $set('custody_id', null);
                                                    $set('from_site_id', null);
                                                    $set('is_quantity_tracked', false);
                                                    $set('max_quantity', null);
                                                    $set('quantity', 1);

                                                    return;
                                                }

                                                $docType = $get('../../type');
                                                $typeVal = $docType instanceof CustodyDocumentType ? $docType->value : (string) $docType;
                                                $fromEmployeeId = $get('../../from_employee_id');
                                                $fromSiteId = $get('../../from_site_id');
                                                $isCustodySource = in_array($typeVal, [CustodyDocumentType::Return->value, CustodyDocumentType::Transfer->value], true);
                                                $custodyId = static::custodyIdFromOptionValue($state);
                                                $custody = null;

                                                if ($isCustodySource) {
                                                    $custodyId ??= filled($get('custody_id')) ? (int) $get('custody_id') : null;
                                                    $custody = AssetCustody::withoutGlobalScopes()
                                                        ->with('asset.product')
                                                        ->where('company_id', (int) ($get('../../company_id') ?: current_company_id() ?: 0))
                                                        ->when($fromEmployeeId, fn (Builder $query) => $query->where('employee_id', $fromEmployeeId))
                                                        ->when($fromSiteId, fn (Builder $query) => $query->where('site_id', $fromSiteId))
                                                        ->find($custodyId);
                                                    $asset = $custody?->asset;
                                                } else {
                                                    $asset = Asset::withoutGlobalScopes()
                                                        ->with('product')
                                                        ->where('company_id', (int) ($get('../../company_id') ?: current_company_id() ?: 0))
                                                        ->whereNull('deleted_at')
                                                        ->find($state);
                                                }

                                                if (! $asset) {
                                                    $set('selected_asset_id', null);
                                                    $set('custody_id', null);

                                                    return;
                                                }

                                                $isQuantityTracked = $asset->isQuantityTracked();

                                                $set('selected_asset_id', $asset->id);
                                                $set('product_id', $asset->product_id);
                                                $set('unit_cost', (float) ($asset->unit_cost ?? $asset->cost ?? 0));
                                                $set('condition_before', $asset->condition?->value ?? AssetCondition::New->value);
                                                $set('condition_after', $asset->condition?->value ?? AssetCondition::New->value);
                                                $set('is_quantity_tracked', $isQuantityTracked);

                                                if ($custody) {
                                                    $set('custody_id', $custody->id);
                                                    $set('from_site_id', $custody->site_id);
                                                    $set('max_quantity', (float) $custody->quantity);
                                                    $set('quantity', $isQuantityTracked ? (float) $custody->quantity : 1);
                                                    $set('condition_before', $custody->condition?->value);
                                                    $set('condition_after', $custody->condition?->value);
                                                } else {
                                                    $set('custody_id', null);
                                                    $set('from_site_id', null);
                                                    $set('max_quantity', $isQuantityTracked ? (float) $asset->available_quantity : 1);
                                                    $set('quantity', 1);
                                                }
                                            })
                                            ->columnSpan(fn (Get $get): int => (bool) $get('is_quantity_tracked') ? 2 : 3),

                                        TextInput::make('quantity')
                                            ->label(__('assets::filament/resources/asset-custody.table.columns.quantity'))
                                            ->numeric()
                                            ->default(1)
                                            ->minValue(0.01)
                                            ->maxValue(fn (Get $get): ?float => filled($get('max_quantity')) ? (float) $get('max_quantity') : null)
                                            ->dehydratedWhenHidden()
                                            ->visible(fn (Get $get): bool => (bool) $get('is_quantity_tracked'))
                                            ->required(fn (Get $get): bool => (bool) $get('is_quantity_tracked')),

                                        Select::make('condition_after')
                                            ->label(__('assets::filament/resources/asset.table.columns.condition'))
                                            ->options(AssetCondition::class)
                                            ->default(AssetCondition::New)
                                            ->required(),

                                        TextInput::make('note')
                                            ->label(__('assets::filament/resources/custody-document.form.fields.note'))
                                            ->columnSpanFull(),
                                    ])
                                    ->columns(4),
                            ]),

                        Section::make(__('assets::filament/resources/custody-document.form.sections.notes'))
                            ->schema([
                                Textarea::make('note')
                                    ->label(__('assets::filament/resources/custody-document.form.fields.note'))
                                    ->rows(2)
                                    ->columnSpanFull(),

                                static::attachmentUploadField('attachments', __('assets::filament/resources/custody-document.form.fields.attachments')),
                            ]),
                    ])
                    ->columnSpan(['lg' => 2]),

                Group::make()
                    ->schema([
                        Section::make(__('assets::filament/resources/asset.form.sections.settings.title'))
                            ->schema([
                                TextInput::make('number')
                                    ->label(__('assets::filament/resources/custody-document.table.columns.number'))
                                    ->disabled()
                                    ->dehydrated(false)
                                    ->placeholder(__('assets::filament/resources/asset.form.sections.general.fields.asset-tag-auto-placeholder')),

                                Select::make('company_id')
                                    ->label(__('assets::filament/resources/asset.form.sections.settings.fields.company'))
                                    ->relationship('company', 'name')
                                    ->searchable()
                                    ->preload()
                                    ->required()
                                    ->default(fn (): ?int => current_company_id())
                                    ->disabled(fn (?Model $record): bool => $record !== null && $record->exists)
                                    ->dehydrated()
                                    ->live(),
                            ]),
                    ])
                    ->columnSpan(['lg' => 1]),
            ])
            ->columns(3);
    }

    protected static function typeValue(Get $get): string
    {
        $type = $get('type');

        return $type instanceof CustodyDocumentType ? $type->value : (string) ($type ?: CustodyDocumentType::Issue->value);
    }

    /**
     * @return array<int|string, string>
     */
    protected static function searchLineAssets(string $search, Get $get, int $limit = 50): array
    {
        $companyId = (int) ($get('../../company_id') ?: current_company_id() ?: 0);
        $docType = $get('../../type');
        $typeVal = $docType instanceof CustodyDocumentType ? $docType->value : (string) ($docType ?: CustodyDocumentType::Issue->value);
        $fromWarehouseId = $get('../../from_warehouse_id');
        $fromEmployeeId = $get('../../from_employee_id');
        $fromSiteId = $get('../../from_site_id');
        $lockedProductId = $get('locked_product_id');
        $term = trim($search);

        if (in_array($typeVal, [CustodyDocumentType::Return->value, CustodyDocumentType::Transfer->value], true) && ! $fromEmployeeId && ! $fromSiteId) {
            return [];
        }

        $matchingProductIds = $term === '' ? [] : AssetProduct::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('name', 'like', "%{$term}%")
            ->pluck('id')
            ->all();

        if (in_array($typeVal, [CustodyDocumentType::Return->value, CustodyDocumentType::Transfer->value], true)) {
            $custodies = AssetCustody::withoutGlobalScopes()
                ->join('assets', 'assets.id', '=', 'asset_custodies.asset_id')
                ->select([
                    'asset_custodies.id',
                    'asset_custodies.company_id',
                    'asset_custodies.asset_id',
                    'asset_custodies.employee_id',
                    'asset_custodies.site_id',
                    'asset_custodies.condition',
                    'asset_custodies.quantity',
                ])
                ->with([
                    'asset:id,product_id,asset_tag,serial_no,secondary_serial_no,available_quantity',
                    'asset.product:id,name,tracking_mode',
                    'employee:id,name',
                    'site:id,full_name',
                ])
                ->where('asset_custodies.company_id', $companyId)
                ->whereNull('assets.deleted_at')
                ->when($fromEmployeeId, fn (Builder $q) => $q->where('asset_custodies.employee_id', $fromEmployeeId))
                ->when($fromSiteId, fn (Builder $q) => $q->where('asset_custodies.site_id', $fromSiteId))
                ->when($term !== '', fn (Builder $q) => $q->where(function (Builder $sq) use ($matchingProductIds, $term): void {
                    $sq->where('assets.asset_tag', 'like', "%{$term}%")
                        ->orWhere('assets.serial_no', 'like', "%{$term}%")
                        ->orWhere('assets.secondary_serial_no', 'like', "%{$term}%")
                        ->when($matchingProductIds !== [], fn (Builder $productQuery) => $productQuery->orWhereIn('assets.product_id', $matchingProductIds));
                }))
                ->orderBy('assets.asset_tag')
                ->limit($limit)
                ->get();

            return $custodies
                ->filter(fn (AssetCustody $c): bool => $c->asset !== null)
                ->mapWithKeys(fn (AssetCustody $c): array => [
                    static::custodyOptionValue($c) => static::formatLineAssetLabel($c->asset, $c),
                ])
                ->all();
        }

        return Asset::withoutGlobalScopes()
            ->select([
                'assets.id',
                'assets.company_id',
                'assets.product_id',
                'assets.asset_tag',
                'assets.serial_no',
                'assets.secondary_serial_no',
                'assets.available_quantity',
                'assets.status',
            ])
            ->with('product:id,name,tracking_mode')
            ->where('assets.company_id', $companyId)
            ->whereNull('assets.deleted_at')
            ->when(
                $typeVal === CustodyDocumentType::Issue->value,
                fn (Builder $q) => $q->where('assets.status', AssetStatus::Available)
                    ->where('assets.available_quantity', '>', 0)
                    ->when($fromWarehouseId, fn (Builder $wq) => $wq->where('assets.warehouse_id', $fromWarehouseId))
                    ->when(filled($lockedProductId), fn (Builder $productQuery) => $productQuery->where('assets.product_id', (int) $lockedProductId)),
                fn (Builder $q) => $q->whereIn('assets.status', [AssetStatus::Available, AssetStatus::Held])
                    ->when($fromWarehouseId, fn (Builder $wq) => $wq->where('assets.warehouse_id', $fromWarehouseId))
                    ->when($fromEmployeeId || $fromSiteId, fn (Builder $cq) => $cq->whereHas('custodies', fn (Builder $hq) => $hq
                        ->when($fromEmployeeId, fn (Builder $eq) => $eq->where('employee_id', $fromEmployeeId))
                        ->when($fromSiteId, fn (Builder $lq) => $lq->where('site_id', $fromSiteId)))),
            )
            ->when($term !== '', fn (Builder $q) => $q->where(function (Builder $sq) use ($matchingProductIds, $term): void {
                $sq->where('assets.asset_tag', 'like', "%{$term}%")
                    ->orWhere('assets.serial_no', 'like', "%{$term}%")
                    ->orWhere('assets.secondary_serial_no', 'like', "%{$term}%")
                    ->when($matchingProductIds !== [], fn (Builder $productQuery) => $productQuery->orWhereIn('assets.product_id', $matchingProductIds));
            }))
            ->orderBy('assets.asset_tag')
            ->limit($limit)
            ->get()
            ->mapWithKeys(fn (Asset $asset): array => [
                $asset->id => static::formatLineAssetLabel($asset),
            ])
            ->all();
    }

    protected static function custodyOptionValue(AssetCustody $custody): string
    {
        return "custody:{$custody->id}";
    }

    protected static function custodyIdFromOptionValue(mixed $value): ?int
    {
        if (! is_string($value) || ! str_starts_with($value, 'custody:')) {
            return null;
        }

        $custodyId = (int) ((string) str($value)->after('custody:'));

        return $custodyId > 0 ? $custodyId : null;
    }

    protected static function resolveLineAssetLabel(mixed $value, Get $get, ?CustodyDocumentLine $record = null): ?string
    {
        if (blank($value)) {
            return null;
        }

        $companyId = (int) ($get('../../company_id') ?: current_company_id() ?: 0);
        $custodyId = static::custodyIdFromOptionValue($value)
            ?? (filled($get('custody_id')) ? (int) $get('custody_id') : null);

        if ($custodyId) {
            $custody = once(fn (): ?AssetCustody => AssetCustody::withoutGlobalScopes()
                ->with(['asset.product', 'employee', 'site'])
                ->where('company_id', $companyId)
                ->find($custodyId));

            if ($custody?->asset) {
                return static::formatLineAssetLabel($custody->asset, $custody);
            }

            if (static::custodyIdFromOptionValue($value)) {
                return null;
            }
        }

        $asset = $record?->relationLoaded('asset') && (int) $record->asset_id === (int) $value
            ? $record->asset
            : null;

        $asset ??= once(fn (): ?Asset => Asset::withoutGlobalScopes()
            ->with('product')
            ->whereKey($value)
            ->whereNull('deleted_at')
            ->when($companyId > 0, fn (Builder $query) => $query->where('company_id', $companyId))
            ->first());

        return $asset ? static::formatLineAssetLabel($asset) : null;
    }

    protected static function formatLineAssetLabel(Asset $asset, ?AssetCustody $custody = null): string
    {
        $label = "{$asset->asset_tag} — ".($asset->product?->name ?? '');

        $serials = array_values(array_filter([
            $asset->serial_no,
            $asset->secondary_serial_no,
        ], filled(...)));

        if ($serials !== []) {
            $label .= ' ('.implode(' / ', $serials).')';
        } elseif ($asset->isQuantityTracked()) {
            $qty = $custody ? $custody->quantity : $asset->available_quantity;
            $label .= ' ['.Asset::formatQuantity($qty).']';
        }

        if ($custody) {
            $holder = $custody->holder_display;
            if ($holder !== '—') {
                $label .= " · {$holder}";
            }

            if ($custody->condition) {
                $label .= ' · '.$custody->condition->getLabel();
            }
        }

        return $label;
    }
}
