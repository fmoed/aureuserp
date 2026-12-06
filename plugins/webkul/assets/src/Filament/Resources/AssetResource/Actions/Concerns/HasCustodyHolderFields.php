<?php

namespace Webkul\Asset\Filament\Resources\AssetResource\Actions\Concerns;

use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Webkul\Asset\Enums\AssetSiteUsage;
use Webkul\Asset\Filament\Resources\AssetSiteResource;
use Webkul\Asset\Filament\Resources\AssetSiteResource\Schemas\AssetSiteForm;
use Webkul\Asset\Models\Asset;
use Webkul\Asset\Models\AssetCustody;
use Webkul\Asset\Models\AssetSite;
use Webkul\Asset\Models\AssetWarehouse;
use Webkul\Asset\Settings\AssetSettings;
use Webkul\Employee\Models\Department;
use Webkul\Employee\Models\Employee;

trait HasCustodyHolderFields
{
    /**
     * @param  array<int, mixed>  $holderRules
     * @return array<int, mixed>
     */
    protected static function getHolderFields(string $translationPrefix, array $holderRules = []): array
    {
        return [
            Radio::make('allocation_mode')
                ->label(__("assets::filament/resources/asset.actions.{$translationPrefix}.fields.allocation-mode"))
                ->options(fn (): array => array_filter([
                    'employee_custody' => __("assets::filament/resources/asset.actions.{$translationPrefix}.fields.allocation-modes.employee-custody"),
                    'site_asset'       => app(AssetSettings::class)->enable_site_assets ? __("assets::filament/resources/asset.actions.{$translationPrefix}.fields.allocation-modes.site-asset") : null,
                ]))
                ->default(function (?Model $record): string {
                    if (! app(AssetSettings::class)->enable_site_assets) {
                        return 'employee_custody';
                    }

                    if ($record instanceof AssetCustody && blank($record->employee_id) && filled($record->site_id)) {
                        return 'site_asset';
                    }

                    return 'employee_custody';
                })
                ->visible(fn (): bool => (bool) app(AssetSettings::class)->enable_site_assets)
                ->inline()
                ->live()
                ->columnSpanFull()
                ->afterStateUpdated(function (Set $set, Get $get, mixed $state): void {
                    if ($state === 'site_asset') {
                        $set('employee_id', null);
                        $set('employee_ids', null);
                        $set('department_ids', null);

                        $siteId = $get('site_id');
                        if ($siteId && AssetSite::withoutGlobalScopes()->find($siteId)?->usage_type !== AssetSiteUsage::AssetLocation) {
                            $set('site_id', null);
                        }
                    } elseif ($state === 'employee_custody') {
                        $siteId = $get('site_id');
                        if ($siteId && AssetSite::withoutGlobalScopes()->find($siteId)?->usage_type !== AssetSiteUsage::CustodyZone) {
                            $set('site_id', null);
                        }
                    }
                }),

            Select::make('site_id')
                ->label(__("assets::filament/resources/asset.actions.{$translationPrefix}.fields.site"))
                ->options(fn (?Model $record, Get $get): array => static::siteOptions(
                    static::resolveRecordCompanyId($record, $get),
                    $get('allocation_mode') === 'site_asset' ? AssetSiteUsage::AssetLocation : AssetSiteUsage::CustodyZone,
                ))
                ->searchable()
                ->rules($holderRules)
                ->live()
                ->required(fn (Get $get): bool => $get('allocation_mode') === 'site_asset'
                    || (($get('allocation_mode') ?? 'employee_custody') === 'employee_custody' && (
                        (bool) $get('selected_consumable')
                            ? (bool) app(AssetSettings::class)->require_site_on_consumable_issue
                            : (bool) app(AssetSettings::class)->require_site_on_custody
                    )))
                ->afterStateUpdated(function (Set $set, Get $get, mixed $state, ?Model $record): void {
                    if (($get('allocation_mode') ?? 'employee_custody') !== 'employee_custody') {
                        return;
                    }

                    $companyId = static::resolveRecordCompanyId($record, $get);

                    if (static::isBatchIssueMode($get)) {
                        static::syncBatchRecipients($set, $get, $companyId);

                        return;
                    }

                    if (blank($get('employee_id'))) {
                        $custodianId = static::siteDefaultCustodian($state ? (int) $state : null);
                        if ($custodianId) {
                            $set('employee_id', $custodianId);
                        }
                    }
                })
                ->createOptionForm(fn (Schema $schema, Get $get): Schema => AssetSiteForm::configure(
                    $schema,
                    $get('allocation_mode') === 'site_asset' ? AssetSiteUsage::AssetLocation : AssetSiteUsage::CustodyZone,
                ))
                ->createOptionUsing(function (array $data, ?Model $record, Get $get): int {
                    $usage = $get('allocation_mode') === 'site_asset' ? AssetSiteUsage::AssetLocation : AssetSiteUsage::CustodyZone;

                    return AssetSite::query()->create([
                        ...$data,
                        'company_id' => $data['company_id'] ?? static::resolveRecordCompanyId($record, $get),
                        'usage_type' => $usage,
                    ])->id;
                })
                ->createOptionAction(fn ($action) => $action
                    ->visible(fn (): bool => AssetSiteResource::canCreate())
                    ->authorize(fn (): bool => AssetSiteResource::canCreate())),

            Select::make('department_ids')
                ->label(__("assets::filament/resources/asset.actions.{$translationPrefix}.fields.departments"))
                ->helperText(__("assets::filament/resources/asset.actions.{$translationPrefix}.fields.departments-help"))
                ->options(fn (?Model $record, Get $get): array => static::departmentOptions(static::resolveRecordCompanyId($record, $get)))
                ->multiple()
                ->searchable()
                ->live()
                ->dehydrated(false)
                ->visible(fn (Get $get): bool => static::isBatchIssueMode($get) && ($get('allocation_mode') ?? 'employee_custody') === 'employee_custody')
                ->afterStateUpdated(fn (Set $set, Get $get, ?Model $record) => static::syncBatchRecipients($set, $get, static::resolveRecordCompanyId($record, $get))),

            Select::make('employee_id')
                ->label(__("assets::filament/resources/asset.actions.{$translationPrefix}.fields.employee"))
                ->getSearchResultsUsing(fn (string $search, ?Model $record, Get $get): array => static::searchEmployeeOptions($search, static::resolveRecordCompanyId($record, $get)))
                ->getOptionLabelUsing(fn (mixed $value, ?Model $record, Get $get): ?string => static::resolveEmployeeOptionLabel($value, static::resolveRecordCompanyId($record, $get)))
                ->searchable()
                ->rules($holderRules)
                ->visible(fn (Get $get): bool => ! static::isBatchIssueMode($get) && ($get('allocation_mode') ?? 'employee_custody') === 'employee_custody')
                ->required(fn (Get $get): bool => ! static::isBatchIssueMode($get) && ($get('allocation_mode') ?? 'employee_custody') === 'employee_custody'),

            Select::make('employee_ids')
                ->label(__("assets::filament/resources/asset.actions.{$translationPrefix}.fields.employees"))
                ->getSearchResultsUsing(fn (string $search, ?Model $record, Get $get): array => static::searchEmployeeOptions($search, static::resolveRecordCompanyId($record, $get)))
                ->getOptionLabelsUsing(fn (array $values, ?Model $record, Get $get): array => static::resolveEmployeeOptionLabels($values, static::resolveRecordCompanyId($record, $get)))
                ->multiple()
                ->searchable()
                ->live()
                ->rules($holderRules)
                ->dehydrated()
                ->hint(function (Get $get) use ($translationPrefix): string {
                    $count = count(array_filter((array) ($get('employee_ids') ?? [])));
                    $quantity = max(0, (float) ($get('quantity') ?: 1));
                    $total = round($count * $quantity, 2);

                    return __("assets::filament/resources/asset.actions.{$translationPrefix}.fields.recipients-summary", [
                        'count' => $count,
                        'total' => $total,
                    ]);
                })
                ->visible(fn (Get $get): bool => static::isBatchIssueMode($get) && ($get('allocation_mode') ?? 'employee_custody') === 'employee_custody')
                ->required(fn (Get $get): bool => static::isBatchIssueMode($get) && ($get('allocation_mode') ?? 'employee_custody') === 'employee_custody'),
        ];
    }

    protected static function resolveRecordCompanyId(?Model $record, Get $get): int
    {
        if ($record instanceof Asset || $record instanceof AssetCustody) {
            return (int) $record->company_id;
        }

        return (int) ($get('company_id') ?: current_company_id() ?: 0);
    }

    protected static function isBatchIssueMode(Get $get): bool
    {
        if (! (bool) $get('selected_quantity_tracked')) {
            return false;
        }

        if ((bool) $get('selected_consumable')) {
            return (bool) app(AssetSettings::class)->enable_consumables_batch_issue;
        }

        return true;
    }

    /**
     * @return array<int, string>
     */
    public static function siteOptions(int $companyId, ?AssetSiteUsage $usage = null): array
    {
        return once(fn (): array => AssetSite::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->when($usage !== null, fn ($q) => $q->where('usage_type', $usage))
            ->orderBy('full_name')
            ->get(['id', 'full_name', 'name'])
            ->mapWithKeys(fn (AssetSite $site): array => [$site->id => $site->full_name ?: $site->name])
            ->all());
    }

    /**
     * @return array<int, string>
     */
    public static function warehouseOptions(int $companyId): array
    {
        return once(fn (): array => AssetWarehouse::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get(['id', 'name'])
            ->mapWithKeys(fn (AssetWarehouse $wh): array => [$wh->id => $wh->name])
            ->all());
    }

    protected static function activeEmployeeQuery(int $companyId): Builder
    {
        return Employee::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('is_active', true)
            ->whereNull('deleted_at');
    }

    /**
     * @return array<int, string>
     */
    public static function searchEmployeeOptions(string $search, int $companyId): array
    {
        return static::activeEmployeeQuery($companyId)
            ->when(filled($search), fn (Builder $query) => $query->where('name', 'like', "%{$search}%"))
            ->orderBy('name')
            ->limit(50)
            ->pluck('name', 'id')
            ->all();
    }

    public static function resolveEmployeeOptionLabel(mixed $value, int $companyId): ?string
    {
        if (blank($value)) {
            return null;
        }

        return static::activeEmployeeQuery($companyId)
            ->whereKey($value)
            ->value('name');
    }

    /**
     * @param  array<int, int|string>  $values
     * @return array<int, string>
     */
    public static function resolveEmployeeOptionLabels(array $values, int $companyId): array
    {
        $ids = array_values(array_filter(array_map('intval', $values)));

        if ($ids === []) {
            return [];
        }

        return static::activeEmployeeQuery($companyId)
            ->whereIn('id', $ids)
            ->pluck('name', 'id')
            ->all();
    }

    /**
     * @return array<int, string>
     */
    public static function departmentOptions(int $companyId): array
    {
        return once(fn (): array => Department::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get(['id', 'name'])
            ->mapWithKeys(fn (Department $dept): array => [$dept->id => $dept->name])
            ->all());
    }

    /**
     * @param  array<int, int|string>  $departmentIds
     * @return array<int, int>
     */
    public static function departmentActiveEmployeeIds(array $departmentIds, int $companyId): array
    {
        $ids = array_values(array_filter(array_map('intval', $departmentIds)));

        if ($ids === []) {
            return [];
        }

        return Employee::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->whereIn('department_id', $ids)
            ->orderBy('name')
            ->get(['id'])
            ->map(fn (Employee $emp): int => (int) $emp->id)
            ->all();
    }

    protected static function syncBatchRecipients(Set $set, Get $get, int $companyId): void
    {
        if (! static::isBatchIssueMode($get) || ($get('allocation_mode') ?? 'employee_custody') !== 'employee_custody') {
            return;
        }

        $siteId = $get('site_id') ? (int) $get('site_id') : null;
        $departmentIds = (array) ($get('department_ids') ?? []);

        $fromSite = ($siteId && (bool) app(AssetSettings::class)->auto_fill_consumable_employees_by_site)
            ? static::siteActiveEmployeeIds($siteId, $companyId)
            : [];

        $fromDepartments = static::departmentActiveEmployeeIds($departmentIds, $companyId);

        $merged = array_values(array_unique(array_merge($fromSite, $fromDepartments)));

        if ($merged !== [] || $departmentIds !== [] || $siteId !== null) {
            $set('employee_ids', $merged);
        }
    }

    public static function siteDefaultCustodian(?int $siteId): ?int
    {
        if (blank($siteId)) {
            return null;
        }

        return AssetSite::withoutGlobalScopes()
            ->whereKey($siteId)
            ->value('default_custodian_employee_id');
    }

    /**
     * @return array<int, int>
     */
    public static function siteActiveEmployeeIds(?int $siteId, int $companyId): array
    {
        if (blank($siteId)) {
            return [];
        }

        $custodianId = static::siteDefaultCustodian($siteId);

        $holderIds = AssetCustody::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('site_id', $siteId)
            ->whereNotNull('employee_id')
            ->get(['employee_id'])
            ->map(fn (AssetCustody $c): int => (int) $c->employee_id);

        if ($custodianId) {
            $holderIds->push((int) $custodianId);
        }

        $candidateIds = $holderIds->filter()->unique()->values()->all();

        if ($candidateIds === []) {
            return [];
        }

        return Employee::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->whereIn('id', $candidateIds)
            ->get(['id'])
            ->map(fn (Employee $emp): int => (int) $emp->id)
            ->all();
    }

    public static function attachmentUploadField(string $name, string $label): FileUpload
    {
        return FileUpload::make($name)
            ->label($label)
            ->multiple()
            ->maxFiles(5)
            ->maxSize(5120)
            ->acceptedFileTypes([
                'image/jpeg',
                'image/png',
                'image/webp',
                'application/pdf',
            ])
            ->imageEditor()
            ->imageResizeMode('contain')
            ->imageResizeTargetWidth('1600')
            ->imageResizeTargetHeight('1200')
            ->directory('assets/attachments')
            ->disk('local')
            ->visibility('private')
            ->downloadable()
            ->openable()
            ->previewable()
            ->columnSpanFull();
    }
}
