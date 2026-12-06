<?php

require_once __DIR__.'/../../../support/tests/Helpers/TestBootstrapHelper.php';
require_once __DIR__.'/../../../support/tests/Helpers/FilamentHelper.php';

use Filament\Forms\Components\Select;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Webkul\Asset\Enums\AssetCondition;
use Webkul\Asset\Enums\AssetProductType;
use Webkul\Asset\Enums\AssetTrackingMode;
use Webkul\Asset\Enums\CustodyDocumentType;
use Webkul\Asset\Filament\Resources\AssetResource;
use Webkul\Asset\Filament\Resources\CustodyDocumentResource;
use Webkul\Asset\Filament\Resources\CustodyDocumentResource\Pages\CreateCustodyDocument;
use Webkul\Asset\Filament\Resources\CustodyDocumentResource\Pages\EditCustodyDocument;
use Webkul\Asset\Filament\Resources\CustodyDocumentResource\Pages\ListCustodyDocuments;
use Webkul\Asset\Filament\Resources\CustodyDocumentResource\Pages\ViewCustodyDocument;
use Webkul\Asset\Models\Asset;
use Webkul\Asset\Models\AssetCustody;
use Webkul\Asset\Models\AssetProduct;
use Webkul\Asset\Models\AssetSite;
use Webkul\Asset\Models\AssetWarehouse;
use Webkul\Asset\Models\CustodyDocument;
use Webkul\Asset\Policies\AssetPolicy;
use Webkul\Asset\Services\AssetCustodyService;
use Webkul\Asset\Services\CustodyDocumentService;
use Webkul\Asset\Settings\AssetSettings;
use Webkul\Employee\Models\Employee;
use Webkul\Security\Enums\PermissionType;
use Webkul\Security\Models\User;
use Webkul\Support\Models\Company;

beforeEach(function () {
    TestBootstrapHelper::ensurePluginInstalled('assets');

    app(AssetSettings::class)->fill([
        'prevent_duplicate_product_custody'      => false,
        'require_site_on_custody'                => false,
        'require_attachments_on_custody'         => false,
        'require_attachments_on_damage'          => false,
        'require_expected_return_date'           => false,
        'enable_site_assets'                     => true,
    ])->save();
});

it('loads a multi-line custody edit without one asset query per line', function () {
    FilamentHelper::actingAs([
        'view_any_asset_custody::document',
        'view_asset_custody::document',
        'update_asset_custody::document',
    ]);

    $company = Company::query()->firstOrFail();
    $warehouse = AssetWarehouse::factory()->company($company)->active()->create();
    $employee = Employee::factory()->create([
        'company_id' => $company->id,
        'user_id'    => User::factory()->create()->id,
        'is_active'  => true,
    ]);
    $product = AssetProduct::factory()->company($company)->create([
        'type'          => AssetProductType::Asset,
        'tracking_mode' => AssetTrackingMode::Unit,
    ]);
    $assets = Asset::factory()->count(6)->company($company)->forProduct($product)->available($warehouse)->create();

    $document = CustodyDocument::query()->create([
        'company_id'        => $company->id,
        'type'              => CustodyDocumentType::Issue,
        'from_warehouse_id' => $warehouse->id,
        'to_employee_id'    => $employee->id,
    ]);

    foreach ($assets as $asset) {
        $document->lines()->create([
            'asset_id' => $asset->id,
            'quantity' => 1,
        ]);
    }

    DB::flushQueryLog();
    DB::enableQueryLog();

    Livewire::test(EditCustodyDocument::class, ['record' => $document->getRouteKey()])
        ->assertOk();

    $assetQueries = collect(DB::getQueryLog())
        ->pluck('query')
        ->filter(fn (string $query): bool => str_contains($query, 'from `assets`'));

    DB::disableQueryLog();

    expect($assetQueries->filter(fn (string $query): bool => str_contains($query, '`assets`.`id` = ?'))->count())
        ->toBeLessThanOrEqual(1)
        ->and($assetQueries->contains(fn (string $query): bool => str_contains($query, '`assets`.`id` in (')))
        ->toBeTrue();
});

it('loads policy relations only for scoped asset users without policy N plus one queries', function () {
    $user = FilamentHelper::actingAs([
        'view_any_asset_asset',
        'view_asset_asset',
        'update_asset_asset',
    ]);
    $company = Company::query()->firstOrFail();
    $warehouse = AssetWarehouse::factory()->company($company)->active()->create();
    $employeeUser = User::factory()->create();
    $employee = Employee::factory()->create([
        'company_id' => $company->id,
        'user_id'    => $employeeUser->id,
        'is_active'  => true,
    ]);
    $site = AssetSite::factory()->company($company)->custodyZone()->create([
        'default_custodian_employee_id' => $employee->id,
    ]);
    $ownAsset = Asset::factory()->company($company)->available($warehouse)->create([
        'creator_id' => $user->id,
    ]);
    $otherAsset = Asset::factory()->company($company)->heldByEmployee($employee, $site)->create([
        'creator_id' => $employeeUser->id,
    ]);
    $assetIds = [$ownAsset->id, $otherAsset->id];
    $policy = new AssetPolicy;

    $user->update(['resource_permission' => PermissionType::GLOBAL->value]);
    $user->refresh();
    Auth::guard('web')->setUser($user);
    $user->can('view_asset_asset');

    DB::flushQueryLog();
    DB::enableQueryLog();
    $globalAssets = AssetResource::getEloquentQuery()->whereKey($assetIds)->get();
    $globalQueryCount = count(DB::getQueryLog());
    DB::flushQueryLog();

    expect($globalAssets->every(fn (Asset $asset): bool => ! $asset->relationLoaded('custodies')))->toBeTrue()
        ->and($policy->view($user, $ownAsset))->toBeTrue()
        ->and($policy->view($user, $otherAsset))->toBeTrue()
        ->and(DB::getQueryLog())->toHaveCount(0);

    $user->update(['resource_permission' => PermissionType::INDIVIDUAL->value]);
    $user->refresh();
    Auth::guard('web')->setUser($user);

    DB::flushQueryLog();
    $scopedAssets = AssetResource::getEloquentQuery()->whereKey($assetIds)->get();
    $scopedQueryCount = count(DB::getQueryLog());
    DB::flushQueryLog();

    $scopedOwnAsset = $scopedAssets->firstWhere('id', $ownAsset->id);
    $scopedOtherAsset = $scopedAssets->firstWhere('id', $otherAsset->id);

    expect($scopedAssets->every(fn (Asset $asset): bool => $asset->relationLoaded('custodies')))->toBeTrue()
        ->and($policy->view($user, $scopedOwnAsset))->toBeTrue()
        ->and($policy->view($user, $scopedOtherAsset))->toBeFalse()
        ->and(DB::getQueryLog())->toHaveCount(0)
        ->and($scopedQueryCount)->toBeGreaterThan($globalQueryCount);

    DB::disableQueryLog();
});

it('searches issue return and transfer lines by tag serial and Arabic or English product name', function () {
    FilamentHelper::actingAs([
        'view_any_asset_custody::document',
        'create_asset_custody::document',
        'update_asset_custody::document',
    ]);

    $company = Company::query()->firstOrFail();
    $warehouse = AssetWarehouse::factory()->company($company)->active()->create();
    $fromEmployee = Employee::factory()->create([
        'company_id' => $company->id,
        'user_id'    => User::factory()->create()->id,
        'is_active'  => true,
    ]);
    $toEmployee = Employee::factory()->create([
        'company_id' => $company->id,
        'user_id'    => User::factory()->create()->id,
        'is_active'  => true,
    ]);
    $englishProduct = AssetProduct::factory()->company($company)->create(['name' => 'Field Laptop']);
    $arabicProduct = AssetProduct::factory()->company($company)->create(['name' => 'حاسوب ميداني']);
    $englishAsset = Asset::factory()->company($company)->forProduct($englishProduct)->available($warehouse)->create([
        'asset_tag' => 'AST-SEARCH-EN',
        'serial_no' => 'SERIAL-SEARCH-EN',
    ]);
    $arabicAsset = Asset::factory()->company($company)->forProduct($arabicProduct)->available($warehouse)->create([
        'asset_tag' => 'AST-SEARCH-AR',
        'serial_no' => 'SERIAL-SEARCH-AR',
    ]);
    $heldAsset = Asset::factory()->company($company)->forProduct($arabicProduct)->heldByEmployee($fromEmployee)->create([
        'asset_tag' => 'AST-HELD-AR',
        'serial_no' => 'SERIAL-HELD-AR',
    ]);
    $heldCustody = $heldAsset->custodies()->firstOrFail();

    $issue = Livewire::test(CreateCustodyDocument::class)
        ->fillForm([
            'company_id'        => $company->id,
            'type'              => CustodyDocumentType::Issue->value,
            'from_warehouse_id' => $warehouse->id,
            'to_employee_id'    => $toEmployee->id,
        ]);
    $issueSelect = collect($issue->instance()->getSchema('form')->getFlatComponents())
        ->first(fn ($component) => method_exists($component, 'getName') && $component->getName() === 'asset_id');

    expect($issueSelect->getSearchResults('AST-SEARCH-EN'))->toHaveKey($englishAsset->id)
        ->and($issueSelect->getSearchResults('SERIAL-SEARCH-AR'))->toHaveKey($arabicAsset->id)
        ->and($issueSelect->getSearchResults('Field Laptop'))->toHaveKey($englishAsset->id)
        ->and($issueSelect->getSearchResults('حاسوب ميداني'))->toHaveKey($arabicAsset->id);

    foreach ([CustodyDocumentType::Return, CustodyDocumentType::Transfer] as $type) {
        $document = Livewire::test(CreateCustodyDocument::class)
            ->fillForm([
                'company_id'       => $company->id,
                'type'             => $type->value,
                'from_employee_id' => $fromEmployee->id,
                'to_employee_id'   => $type === CustodyDocumentType::Transfer ? $toEmployee->id : null,
                'to_warehouse_id'  => $type === CustodyDocumentType::Return ? $warehouse->id : null,
            ]);

        if (blank($document->get('data.lines'))) {
            $document->set('data.lines', [(string) Str::uuid() => []]);
        }

        $assetSelect = collect($document->instance()->getSchema('form')->getFlatComponents())
            ->first(fn ($component) => method_exists($component, 'getName') && $component->getName() === 'asset_id');
        $optionKey = "custody:{$heldCustody->id}";

        expect($assetSelect->getSearchResults('AST-HELD-AR'))->toHaveKey($optionKey)
            ->and($assetSelect->getSearchResults('SERIAL-HELD-AR'))->toHaveKey($optionKey)
            ->and($assetSelect->getSearchResults('حاسوب ميداني'))->toHaveKey($optionKey);
    }
});

it('enforces normalized custody slices while preserving duplicate-product settings behavior', function () {
    $company = Company::query()->firstOrFail();
    $warehouse = AssetWarehouse::factory()->company($company)->active()->create();
    $employee = Employee::factory()->create([
        'company_id' => $company->id,
        'user_id'    => User::factory()->create()->id,
        'is_active'  => true,
    ]);
    $site = AssetSite::factory()->company($company)->assetLocation()->create();
    $quantityProduct = AssetProduct::factory()->company($company)->create([
        'type'          => AssetProductType::Asset,
        'tracking_mode' => AssetTrackingMode::Quantity,
    ]);
    $employeeAsset = Asset::query()->create([
        'company_id'       => $company->id,
        'product_id'       => $quantityProduct->id,
        'warehouse_id'     => $warehouse->id,
        'initial_quantity' => 10,
    ]);
    $siteAsset = Asset::query()->create([
        'company_id'       => $company->id,
        'product_id'       => $quantityProduct->id,
        'warehouse_id'     => $warehouse->id,
        'initial_quantity' => 10,
    ]);

    AssetCustody::query()->create([
        'company_id'  => $company->id,
        'asset_id'    => $employeeAsset->id,
        'product_id'  => $quantityProduct->id,
        'employee_id' => $employee->id,
        'site_id'     => null,
        'condition'   => AssetCondition::New,
        'quantity'    => 1,
        'issued_at'   => now(),
    ]);
    $differentCondition = AssetCustody::query()->create([
        'company_id'  => $company->id,
        'asset_id'    => $employeeAsset->id,
        'product_id'  => $quantityProduct->id,
        'employee_id' => $employee->id,
        'site_id'     => null,
        'condition'   => AssetCondition::Good,
        'quantity'    => 1,
        'issued_at'   => now(),
    ]);

    expect($differentCondition)->toBeInstanceOf(AssetCustody::class)
        ->and(fn () => AssetCustody::query()->create([
            'company_id'  => $company->id,
            'asset_id'    => $employeeAsset->id,
            'product_id'  => $quantityProduct->id,
            'employee_id' => $employee->id,
            'site_id'     => null,
            'condition'   => AssetCondition::New,
            'quantity'    => 1,
            'issued_at'   => now(),
        ]))->toThrow(QueryException::class);

    AssetCustody::query()->create([
        'company_id'  => $company->id,
        'asset_id'    => $siteAsset->id,
        'product_id'  => $quantityProduct->id,
        'employee_id' => null,
        'site_id'     => $site->id,
        'condition'   => AssetCondition::New,
        'quantity'    => 1,
        'issued_at'   => now(),
    ]);

    expect(fn () => AssetCustody::query()->create([
        'company_id'  => $company->id,
        'asset_id'    => $siteAsset->id,
        'product_id'  => $quantityProduct->id,
        'employee_id' => null,
        'site_id'     => $site->id,
        'condition'   => AssetCondition::New,
        'quantity'    => 1,
        'issued_at'   => now(),
    ]))->toThrow(QueryException::class);

    $unitProduct = AssetProduct::factory()->company($company)->create([
        'type'          => AssetProductType::Asset,
        'tracking_mode' => AssetTrackingMode::Unit,
    ]);
    $first = Asset::factory()->company($company)->forProduct($unitProduct)->available($warehouse)->create();
    $second = Asset::factory()->company($company)->forProduct($unitProduct)->available($warehouse)->create();
    $third = Asset::factory()->company($company)->forProduct($unitProduct)->available($warehouse)->create();
    $service = app(AssetCustodyService::class);

    app(AssetSettings::class)->fill(['prevent_duplicate_product_custody' => false])->save();
    $service->issue($first, ['employee_id' => $employee->id]);
    $service->issue($second, ['employee_id' => $employee->id]);

    expect(AssetCustody::query()->where('employee_id', $employee->id)->where('product_id', $unitProduct->id)->count())->toBe(2);

    app(AssetSettings::class)->fill(['prevent_duplicate_product_custody' => true])->save();

    expect(fn () => $service->issue($third, ['employee_id' => $employee->id]))
        ->toThrow(ValidationException::class);
});

it('rejects invalid quantities in asset custody and document line models', function () {
    $company = Company::query()->firstOrFail();
    $warehouse = AssetWarehouse::factory()->company($company)->active()->create();
    $employee = Employee::factory()->create([
        'company_id' => $company->id,
        'user_id'    => User::factory()->create()->id,
        'is_active'  => true,
    ]);
    $product = AssetProduct::factory()->company($company)->create([
        'type'          => AssetProductType::Asset,
        'tracking_mode' => AssetTrackingMode::Quantity,
    ]);

    expect(fn () => Asset::query()->create([
        'company_id'       => $company->id,
        'product_id'       => $product->id,
        'warehouse_id'     => $warehouse->id,
        'initial_quantity' => -1,
    ]))->toThrow(ValidationException::class)
        ->and(fn () => Asset::query()->create([
            'company_id'         => $company->id,
            'product_id'         => $product->id,
            'warehouse_id'       => $warehouse->id,
            'initial_quantity'   => 1,
            'available_quantity' => -1,
        ]))->toThrow(ValidationException::class);

    $asset = Asset::query()->create([
        'company_id'       => $company->id,
        'product_id'       => $product->id,
        'warehouse_id'     => $warehouse->id,
        'initial_quantity' => 5,
    ]);

    expect(fn () => AssetCustody::query()->create([
        'company_id'  => $company->id,
        'asset_id'    => $asset->id,
        'product_id'  => $product->id,
        'employee_id' => $employee->id,
        'quantity'    => 0,
        'issued_at'   => now(),
    ]))->toThrow(ValidationException::class);

    $document = CustodyDocument::query()->create([
        'company_id'        => $company->id,
        'type'              => CustodyDocumentType::Issue,
        'from_warehouse_id' => $warehouse->id,
        'to_employee_id'    => $employee->id,
    ]);

    expect(fn () => $document->lines()->create([
        'asset_id' => $asset->id,
        'quantity' => 0,
    ]))->toThrow(ValidationException::class);
});

it('filters custody documents and returns asset and document global search results', function () {
    $user = FilamentHelper::actingAs([
        'view_any_asset_asset',
        'view_asset_asset',
        'view_any_asset_custody::document',
        'view_asset_custody::document',
    ]);
    $user->update(['resource_permission' => PermissionType::GLOBAL->value]);
    $user->refresh();
    Auth::guard('web')->setUser($user);

    $company = Company::query()->firstOrFail();
    $warehouse = AssetWarehouse::factory()->company($company)->active()->create();
    $employee = Employee::factory()->create([
        'company_id' => $company->id,
        'user_id'    => User::factory()->create()->id,
        'is_active'  => true,
    ]);
    $otherEmployee = Employee::factory()->create([
        'company_id' => $company->id,
        'user_id'    => User::factory()->create()->id,
        'is_active'  => true,
    ]);
    $fromDocument = CustodyDocument::query()->create([
        'company_id'        => $company->id,
        'type'              => CustodyDocumentType::Return,
        'from_employee_id'  => $employee->id,
        'to_warehouse_id'   => $warehouse->id,
        'occurred_at'       => '2026-02-01 00:00:00',
    ]);
    $toDocument = CustodyDocument::query()->create([
        'company_id'        => $company->id,
        'type'              => CustodyDocumentType::Issue,
        'from_warehouse_id' => $warehouse->id,
        'to_employee_id'    => $employee->id,
        'occurred_at'       => '2026-02-28 23:59:59',
    ]);
    $otherDocument = CustodyDocument::query()->create([
        'company_id'        => $company->id,
        'type'              => CustodyDocumentType::Issue,
        'from_warehouse_id' => $warehouse->id,
        'to_employee_id'    => $otherEmployee->id,
        'occurred_at'       => '2026-03-01 00:00:00',
    ]);

    Livewire::test(ListCustodyDocuments::class)
        ->filterTable('employee_id', $employee->id)
        ->assertCanSeeTableRecords([$fromDocument, $toDocument])
        ->assertCanNotSeeTableRecords([$otherDocument])
        ->filterTable('employee_id', null)
        ->filterTable('occurred_at', ['from' => '2026-02-01', 'until' => '2026-02-28'])
        ->assertCanSeeTableRecords([$fromDocument, $toDocument])
        ->assertCanNotSeeTableRecords([$otherDocument]);

    $product = AssetProduct::factory()->company($company)->create(['name' => 'Global Search Laptop']);
    $asset = Asset::factory()->company($company)->forProduct($product)->available($warehouse)->create([
        'asset_tag' => 'GLOBAL-ASSET-001',
        'serial_no' => 'GLOBAL-SERIAL-001',
    ]);

    foreach (['GLOBAL-ASSET-001', 'GLOBAL-SERIAL-001', 'Global Search Laptop'] as $term) {
        expect(AssetResource::getGlobalSearchResults($term)->pluck('title')->all())
            ->toContain($asset->asset_tag);
    }

    $assetResult = AssetResource::getGlobalSearchResults('GLOBAL-ASSET-001')->first();
    expect($assetResult->details)->toContain($product->name, $asset->status->getLabel(), $asset->serial_no)
        ->and(CustodyDocumentResource::getGlobalSearchResults($toDocument->number)->pluck('title')->all())
        ->toContain($toDocument->number);
});

it('duplicates an issue document for another employee with product-locked unit replacement', function () {
    FilamentHelper::actingAs([
        'view_any_asset_custody::document',
        'view_asset_custody::document',
        'create_asset_custody::document',
    ]);

    $company = Company::query()->firstOrFail();
    $warehouse = AssetWarehouse::factory()->company($company)->active()->create();
    $site = AssetSite::factory()->company($company)->custodyZone()->create();
    $sourceEmployee = Employee::factory()->create([
        'company_id' => $company->id,
        'user_id'    => User::factory()->create()->id,
        'is_active'  => true,
    ]);
    $targetEmployee = Employee::factory()->create([
        'company_id' => $company->id,
        'user_id'    => User::factory()->create()->id,
        'is_active'  => true,
    ]);
    $unitProduct = AssetProduct::factory()->company($company)->create([
        'name'          => 'Duplicated Unit Product',
        'type'          => AssetProductType::Asset,
        'tracking_mode' => AssetTrackingMode::Unit,
    ]);
    $quantityProduct = AssetProduct::factory()->company($company)->create([
        'name'          => 'Duplicated Quantity Product',
        'type'          => AssetProductType::Asset,
        'tracking_mode' => AssetTrackingMode::Quantity,
    ]);
    $wrongProduct = AssetProduct::factory()->company($company)->create([
        'name'          => 'Wrong Replacement Product',
        'type'          => AssetProductType::Asset,
        'tracking_mode' => AssetTrackingMode::Unit,
    ]);
    $sourceUnit = Asset::factory()->company($company)->forProduct($unitProduct)->available($warehouse)->create([
        'asset_tag' => 'DUPLICATE-UNIT-SOURCE',
    ]);
    $replacementUnit = Asset::factory()->company($company)->forProduct($unitProduct)->available($warehouse)->create([
        'asset_tag' => 'DUPLICATE-UNIT-AVAILABLE',
    ]);
    $wrongUnit = Asset::factory()->company($company)->forProduct($wrongProduct)->available($warehouse)->create([
        'asset_tag' => 'DUPLICATE-WRONG-AVAILABLE',
    ]);
    $quantityAsset = Asset::query()->create([
        'company_id'       => $company->id,
        'product_id'       => $quantityProduct->id,
        'warehouse_id'     => $warehouse->id,
        'asset_tag'        => 'DUPLICATE-QUANTITY',
        'initial_quantity' => 5,
    ]);
    $source = CustodyDocument::query()->create([
        'company_id'         => $company->id,
        'type'               => CustodyDocumentType::Issue,
        'from_warehouse_id'  => $warehouse->id,
        'to_employee_id'     => $sourceEmployee->id,
        'to_site_id'         => $site->id,
        'expected_return_at' => '2027-01-31',
        'occurred_at'        => now()->subDay(),
        'note'               => 'Duplicated onboarding kit',
        'attachments'        => ['source-receipt.pdf'],
    ]);
    $source->lines()->createMany([
        [
            'asset_id'        => $sourceUnit->id,
            'product_id'      => $unitProduct->id,
            'quantity'        => 1,
            'condition_after' => AssetCondition::Good,
            'note'            => 'Unit line note',
        ],
        [
            'asset_id'        => $quantityAsset->id,
            'product_id'      => $quantityProduct->id,
            'quantity'        => 3,
            'condition_after' => AssetCondition::New,
            'note'            => 'Quantity line note',
        ],
    ]);
    app(CustodyDocumentService::class)->confirm($source);

    $documentCount = CustodyDocument::query()->count();
    $component = Livewire::withQueryParams(['duplicate_from' => $source->id])
        ->test(CreateCustodyDocument::class)
        ->assertOk();
    $state = $component->get('data');
    $lines = collect($state['lines']);
    $unitLineKey = $lines->search(fn (array $line): bool => (int) ($line['locked_product_id'] ?? 0) === $unitProduct->id);
    $unitLine = $lines->get($unitLineKey);
    $quantityLine = $lines->first(fn (array $line): bool => (int) ($line['asset_id'] ?? 0) === $quantityAsset->id);

    expect(CustodyDocument::query()->count())->toBe($documentCount)
        ->and((int) $state['company_id'])->toBe($company->id)
        ->and($state['type'])->toBe(CustodyDocumentType::Issue->value)
        ->and((int) $state['from_warehouse_id'])->toBe($warehouse->id)
        ->and($state['recipient_mode'])->toBe('employee_custody')
        ->and($state['to_employee_id'])->toBeNull()
        ->and((int) $state['to_site_id'])->toBe($site->id)
        ->and(Carbon::parse($state['expected_return_at'])->toDateString())->toBe('2027-01-31')
        ->and(Carbon::parse($state['occurred_at'])->isToday())->toBeTrue()
        ->and($state['note'])->toBe('Duplicated onboarding kit')
        ->and($state['attachments'])->toBe([])
        ->and($unitLineKey)->not->toBeFalse()
        ->and($unitLine['asset_id'])->toBeNull()
        ->and($unitLine['locked_product_name'])->toBe($unitProduct->name)
        ->and($unitLine['quantity'])->toBe(1)
        ->and($unitLine['is_quantity_tracked'])->toBeFalse()
        ->and((int) $quantityLine['asset_id'])->toBe($quantityAsset->id)
        ->and((int) $quantityLine['product_id'])->toBe($quantityProduct->id)
        ->and($quantityLine['quantity'])->toBe(2.0)
        ->and($quantityLine['max_quantity'])->toBe(2.0)
        ->and($quantityLine['is_quantity_tracked'])->toBeTrue();

    $assetSelect = collect($component->instance()->getSchema('form')->getFlatComponents())
        ->first(fn ($field): bool => $field instanceof Select
            && $field->getName() === 'asset_id'
            && str_contains($field->getStatePath(), (string) $unitLineKey));
    $searchResults = $assetSelect->getSearchResults('DUPLICATE');

    expect($searchResults)->toHaveKey($replacementUnit->id)
        ->not->toHaveKey($sourceUnit->id)
        ->not->toHaveKey($wrongUnit->id);

    $component
        ->set("data.lines.{$unitLineKey}.asset_id", $replacementUnit->id)
        ->set('data.to_employee_id', $targetEmployee->id)
        ->call('create')
        ->assertHasNoFormErrors();

    $duplicate = CustodyDocument::query()
        ->whereHas('lines', fn ($query) => $query->where('asset_id', $replacementUnit->id))
        ->latest('id')
        ->firstOrFail();

    expect(CustodyDocument::query()->count())->toBe($documentCount + 1)
        ->and($duplicate->to_employee_id)->toBe($targetEmployee->id)
        ->and($duplicate->to_site_id)->toBe($site->id)
        ->and($duplicate->attachments)->toBe([])
        ->and($duplicate->lines()->count())->toBe(2)
        ->and($duplicate->lines()->where('asset_id', $quantityAsset->id)->value('quantity'))->toBe('2.0000');
});

it('silently ignores duplicate sources outside company scope or with a non-issue type', function () {
    FilamentHelper::actingAs([
        'view_any_asset_custody::document',
        'view_asset_custody::document',
        'create_asset_custody::document',
    ]);

    $company = Company::query()->firstOrFail();
    $otherCompany = Company::factory()->create();
    $crossCompanySource = CustodyDocument::query()->create([
        'company_id' => $otherCompany->id,
        'type'       => CustodyDocumentType::Issue,
        'note'       => 'SECRET CROSS COMPANY NOTE',
    ]);
    $returnSource = CustodyDocument::query()->create([
        'company_id' => $company->id,
        'type'       => CustodyDocumentType::Return,
        'note'       => 'SECRET RETURN NOTE',
    ]);

    $crossCompanyState = Livewire::withQueryParams(['duplicate_from' => $crossCompanySource->id])
        ->test(CreateCustodyDocument::class)
        ->assertOk()
        ->get('data');
    $returnState = Livewire::withQueryParams(['duplicate_from' => $returnSource->id])
        ->test(CreateCustodyDocument::class)
        ->assertOk()
        ->get('data');

    expect((int) $crossCompanyState['company_id'])->toBe($company->id)
        ->and($crossCompanyState['note'] ?? null)->not->toBe('SECRET CROSS COMPANY NOTE')
        ->and($returnState['type'])->toBe(CustodyDocumentType::Issue->value)
        ->and($returnState['note'] ?? null)->not->toBe('SECRET RETURN NOTE');
});

it('shows duplicate actions only for issue documents', function () {
    FilamentHelper::actingAs([
        'view_any_asset_custody::document',
        'view_asset_custody::document',
        'create_asset_custody::document',
    ]);

    $company = Company::query()->firstOrFail();
    $issue = CustodyDocument::query()->create([
        'company_id' => $company->id,
        'type'       => CustodyDocumentType::Issue,
    ]);
    $return = CustodyDocument::query()->create([
        'company_id' => $company->id,
        'type'       => CustodyDocumentType::Return,
    ]);
    $transfer = CustodyDocument::query()->create([
        'company_id' => $company->id,
        'type'       => CustodyDocumentType::Transfer,
    ]);

    Livewire::test(ListCustodyDocuments::class)
        ->assertTableActionVisible('duplicate', $issue)
        ->assertTableActionHidden('duplicate', $return)
        ->assertTableActionHidden('duplicate', $transfer);

    Livewire::test(ViewCustodyDocument::class, ['record' => $issue->getRouteKey()])
        ->assertActionVisible('duplicate');
    Livewire::test(ViewCustodyDocument::class, ['record' => $return->getRouteKey()])
        ->assertActionHidden('duplicate');
    Livewire::test(ViewCustodyDocument::class, ['record' => $transfer->getRouteKey()])
        ->assertActionHidden('duplicate');
});
