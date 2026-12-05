<?php

require_once __DIR__.'/../../../support/tests/Helpers/TestBootstrapHelper.php';
require_once __DIR__.'/../../../support/tests/Helpers/FilamentHelper.php';

use Filament\Forms\Components\Select;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Webkul\Asset\Enums\AssetCondition;
use Webkul\Asset\Enums\AssetProductType;
use Webkul\Asset\Enums\AssetTrackingMode;
use Webkul\Asset\Enums\CustodyDocumentType;
use Webkul\Asset\Filament\Resources\AssetCustodyResource\Pages\ListAssetCustodies;
use Webkul\Asset\Filament\Resources\AssetResource;
use Webkul\Asset\Filament\Resources\AssetResource\Pages\ListAssets;
use Webkul\Asset\Filament\Resources\CustodyDocumentResource\Pages\CreateCustodyDocument;
use Webkul\Asset\Models\Asset;
use Webkul\Asset\Models\AssetProduct;
use Webkul\Asset\Models\AssetWarehouse;
use Webkul\Asset\Services\AssetCustodyService;
use Webkul\Asset\Settings\AssetSettings;
use Webkul\Employee\Models\Employee;
use Webkul\Security\Enums\PermissionType;
use Webkul\Security\Models\User;
use Webkul\Support\Models\Company;

beforeEach(function () {
    TestBootstrapHelper::ensurePluginInstalled('assets');

    app(AssetSettings::class)->fill([
        'auto_generate_tag'                  => true,
        'require_serial_by_default'          => false,
        'default_condition'                  => 'new',
        'require_site_on_custody'            => false,
        'require_attachments_on_custody'     => false,
        'require_attachments_on_damage'      => false,
        'prevent_duplicate_product_custody'  => false,
    ])->save();
});

it('creates and edits secondary serials and clears both serials for quantity-tracked assets', function () {
    FilamentHelper::actingAs([
        'view_any_asset_asset',
        'view_asset_asset',
        'create_asset_asset',
        'update_asset_asset',
    ]);

    $company = Company::query()->firstOrFail();
    $warehouse = AssetWarehouse::factory()->company($company)->active()->create();
    $unitProduct = AssetProduct::factory()->company($company)->create([
        'type'          => AssetProductType::Asset,
        'tracking_mode' => AssetTrackingMode::Unit,
    ]);
    $quantityProduct = AssetProduct::factory()->company($company)->create([
        'type'          => AssetProductType::Asset,
        'tracking_mode' => AssetTrackingMode::Quantity,
    ]);

    $asset = Asset::query()->create([
        'company_id'          => $company->id,
        'product_id'          => $unitProduct->id,
        'warehouse_id'        => $warehouse->id,
        'asset_tag'           => 'SECONDARY-CREATE-001',
        'serial_no'           => '  PRIMARY-CREATE-001  ',
        'secondary_serial_no' => '  SECONDARY-CREATE-001  ',
    ]);

    expect($asset->serial_no)->toBe('PRIMARY-CREATE-001')
        ->and($asset->secondary_serial_no)->toBe('SECONDARY-CREATE-001');

    $asset->update(['secondary_serial_no' => '  SECONDARY-EDITED-001  ']);

    expect($asset->fresh()->secondary_serial_no)->toBe('SECONDARY-EDITED-001');

    $asset->update(['secondary_serial_no' => '   ']);
    expect($asset->fresh()->secondary_serial_no)->toBeNull();

    $quantityAsset = Asset::query()->create([
        'company_id'          => $company->id,
        'product_id'          => $quantityProduct->id,
        'warehouse_id'        => $warehouse->id,
        'asset_tag'           => 'SECONDARY-QUANTITY-001',
        'serial_no'           => 'PRIMARY-QUANTITY-001',
        'secondary_serial_no' => 'SECONDARY-QUANTITY-001',
        'initial_quantity'    => 5,
    ]);

    expect($quantityAsset->serial_no)->toBeNull()
        ->and($quantityAsset->secondary_serial_no)->toBeNull();
});

it('rejects cross-column serial duplicates including soft-deleted assets and bulk rows', function () {
    $company = Company::factory()->create();
    $otherCompany = Company::factory()->create();
    $warehouse = AssetWarehouse::factory()->company($company)->active()->create();
    $otherWarehouse = AssetWarehouse::factory()->company($otherCompany)->active()->create();
    $product = AssetProduct::factory()->company($company)->create([
        'type'          => AssetProductType::Asset,
        'tracking_mode' => AssetTrackingMode::Unit,
    ]);
    $otherProduct = AssetProduct::factory()->company($otherCompany)->create([
        'type'          => AssetProductType::Asset,
        'tracking_mode' => AssetTrackingMode::Unit,
    ]);
    $existing = Asset::factory()->company($company)->forProduct($product)->available($warehouse)->create([
        'asset_tag'           => 'CROSS-EXISTING-001',
        'serial_no'           => 'PRIMARY-CROSS-001',
        'secondary_serial_no' => 'SECONDARY-CROSS-001',
    ]);

    expect(fn () => Asset::factory()->company($company)->forProduct($product)->available($warehouse)->create([
        'asset_tag'           => 'CROSS-SAME-001',
        'serial_no'           => 'SAME-CROSS-001',
        'secondary_serial_no' => 'same-cross-001',
    ]))->toThrow(ValidationException::class)
        ->and(fn () => Asset::factory()->company($company)->forProduct($product)->available($warehouse)->create([
            'asset_tag' => 'CROSS-PRIMARY-001',
            'serial_no' => 'SECONDARY-CROSS-001',
        ]))->toThrow(ValidationException::class);

    $existing->delete();

    expect(fn () => Asset::factory()->company($company)->forProduct($product)->available($warehouse)->create([
        'asset_tag'           => 'CROSS-SECONDARY-001',
        'serial_no'           => 'UNIQUE-CROSS-001',
        'secondary_serial_no' => 'PRIMARY-CROSS-001',
    ]))->toThrow(ValidationException::class);

    $otherCompanyAsset = Asset::factory()->company($otherCompany)->forProduct($otherProduct)->available($otherWarehouse)->create([
        'asset_tag'           => 'CROSS-OTHER-COMPANY-001',
        'serial_no'           => 'PRIMARY-CROSS-001',
        'secondary_serial_no' => 'SECONDARY-CROSS-001',
    ]);

    expect($otherCompanyAsset)->toBeInstanceOf(Asset::class);

    $service = app(AssetCustodyService::class);
    $bulkData = [
        'company_id'    => $company->id,
        'product_id'    => $product->id,
        'warehouse_id'  => $warehouse->id,
        'tracking_mode' => 'with_serials',
        'condition'     => AssetCondition::New,
    ];

    expect(fn () => $service->bulkRegister([
        ...$bulkData,
        'items' => [
            ['asset_tag' => 'BULK-CROSS-001', 'serial_no' => 'BULK-PRIMARY-001', 'secondary_serial_no' => 'BULK-SECONDARY-001'],
            ['asset_tag' => 'BULK-CROSS-002', 'serial_no' => 'bulk-secondary-001'],
        ],
    ]))->toThrow(ValidationException::class)
        ->and(fn () => $service->bulkRegister([
            ...$bulkData,
            'items' => [
                ['asset_tag' => 'BULK-CROSS-003', 'serial_no' => 'BULK-PRIMARY-003', 'secondary_serial_no' => 'PRIMARY-CROSS-001'],
            ],
        ]))->toThrow(ValidationException::class);

    $created = $service->bulkRegister([
        ...$bulkData,
        'items' => [
            ['asset_tag' => 'BULK-CROSS-004', 'serial_no' => 'BULK-PRIMARY-004', 'secondary_serial_no' => 'BULK-SECONDARY-004'],
        ],
    ])->sole();

    expect($created->secondary_serial_no)->toBe('BULK-SECONDARY-004');
});

it('searches secondary serials across assets global search active custody and custody documents', function () {
    $user = FilamentHelper::actingAs([
        'view_any_asset_asset',
        'view_asset_asset',
        'view_any_asset_asset::custody',
        'view_any_asset_custody::document',
        'create_asset_custody::document',
    ]);
    $user->update(['resource_permission' => PermissionType::GLOBAL->value]);

    $company = Company::query()->firstOrFail();
    $warehouse = AssetWarehouse::factory()->company($company)->active()->create();
    $employee = Employee::factory()->create([
        'company_id' => $company->id,
        'user_id'    => User::factory()->create()->id,
        'is_active'  => true,
    ]);
    $availableProduct = AssetProduct::factory()->company($company)->create([
        'name'          => 'Secondary Search Available',
        'type'          => AssetProductType::Asset,
        'tracking_mode' => AssetTrackingMode::Unit,
    ]);
    $heldProduct = AssetProduct::factory()->company($company)->create([
        'name'          => 'Secondary Search Held',
        'type'          => AssetProductType::Asset,
        'tracking_mode' => AssetTrackingMode::Unit,
    ]);
    $availableAsset = Asset::factory()->company($company)->forProduct($availableProduct)->available($warehouse)->create([
        'asset_tag'           => 'SECONDARY-SEARCH-AVAILABLE',
        'serial_no'           => 'PRIMARY-SEARCH-AVAILABLE',
        'secondary_serial_no' => 'IMEI-SEARCH-AVAILABLE',
    ]);
    $heldAsset = Asset::factory()->company($company)->forProduct($heldProduct)->heldByEmployee($employee)->create([
        'asset_tag'           => 'SECONDARY-SEARCH-HELD',
        'serial_no'           => 'PRIMARY-SEARCH-HELD',
        'secondary_serial_no' => 'IMEI-SEARCH-HELD',
    ]);
    $heldCustody = $heldAsset->custodies()->firstOrFail();

    Livewire::test(ListAssets::class)
        ->searchTable('IMEI-SEARCH-AVAILABLE')
        ->assertCanSeeTableRecords([$availableAsset])
        ->assertCanNotSeeTableRecords([$heldAsset]);

    expect(AssetResource::getGlobalSearchResults('IMEI-SEARCH-AVAILABLE')->pluck('title')->all())
        ->toContain($availableAsset->asset_tag)
        ->and(AssetResource::getGlobalSearchResultDetails($availableAsset))
        ->toContain('IMEI-SEARCH-AVAILABLE');

    Livewire::test(ListAssetCustodies::class)
        ->searchTable('IMEI-SEARCH-HELD')
        ->assertCanSeeTableRecords([$heldCustody]);

    $issue = Livewire::test(CreateCustodyDocument::class)
        ->fillForm([
            'company_id'        => $company->id,
            'type'              => CustodyDocumentType::Issue->value,
            'from_warehouse_id' => $warehouse->id,
            'to_employee_id'    => $employee->id,
        ]);
    $issueSelect = collect($issue->instance()->getSchema('form')->getFlatComponents())
        ->first(fn ($component): bool => $component instanceof Select && $component->getName() === 'asset_id');
    $issueResults = $issueSelect->getSearchResults('IMEI-SEARCH-AVAILABLE');

    expect($issueResults)->toHaveKey($availableAsset->id)
        ->and($issueResults[$availableAsset->id])->toContain('PRIMARY-SEARCH-AVAILABLE / IMEI-SEARCH-AVAILABLE');

    $return = Livewire::test(CreateCustodyDocument::class)
        ->fillForm([
            'company_id'       => $company->id,
            'type'             => CustodyDocumentType::Return->value,
            'from_employee_id' => $employee->id,
            'to_warehouse_id'  => $warehouse->id,
        ]);

    if (blank($return->get('data.lines'))) {
        $return->set('data.lines', [(string) Str::uuid() => []]);
    }

    $returnSelect = collect($return->instance()->getSchema('form')->getFlatComponents())
        ->first(fn ($component): bool => $component instanceof Select && $component->getName() === 'asset_id');

    expect($returnSelect->getSearchResults('IMEI-SEARCH-HELD'))
        ->toHaveKey("custody:{$heldCustody->id}");
});
