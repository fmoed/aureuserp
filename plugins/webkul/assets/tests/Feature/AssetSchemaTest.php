<?php

require_once __DIR__.'/../../../support/tests/Helpers/TestBootstrapHelper.php';

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Webkul\Asset\Enums\AssetCondition;
use Webkul\Asset\Enums\AssetSiteUsage;
use Webkul\Asset\Enums\AssetSourceType;
use Webkul\Asset\Enums\AssetStatus;
use Webkul\Asset\Enums\MovementType;
use Webkul\Asset\Models\Asset;
use Webkul\Asset\Models\AssetCategory;
use Webkul\Asset\Models\AssetCustody;
use Webkul\Asset\Models\AssetMovement;
use Webkul\Asset\Models\AssetProduct;
use Webkul\Asset\Models\AssetSite;
use Webkul\Asset\Models\AssetSiteType;
use Webkul\Asset\Models\AssetWarehouse;
use Webkul\Asset\Services\AssetCustodyService;
use Webkul\Employee\Models\Employee;
use Webkul\Security\Models\User;
use Webkul\Support\Exceptions\CrossCompanyException;
use Webkul\Support\Models\Company;

beforeEach(function () {
    TestBootstrapHelper::ensurePluginInstalled('assets');
});

it('seeds the 5 default shared site types with null company_id', function () {
    $defaultNames = ['Office', 'Server Room', 'Workshop', 'Field', 'Vehicle'];

    $types = AssetSiteType::withoutGlobalScopes()->whereNull('company_id')->pluck('name')->all();

    foreach ($defaultNames as $name) {
        expect($types)->toContain($name);
    }
});

it('creates assets with unique tags and serial numbers per company and assigns warehouse', function () {
    $company = Company::factory()->create();
    $warehouse = AssetWarehouse::factory()->company($company)->create();

    $first = Asset::factory()->company($company)->create([
        'warehouse_id' => $warehouse->id,
        'asset_tag'    => 'AST-00001',
        'serial_no'    => 'SN-1',
    ]);
    $second = Asset::factory()->company($company)->create([
        'warehouse_id' => $warehouse->id,
        'asset_tag'    => 'AST-00002',
        'serial_no'    => 'SN-2',
    ]);

    expect($first->exists)->toBeTrue()
        ->and($first->status)->toBe(AssetStatus::Available)
        ->and($first->condition)->toBe(AssetCondition::New)
        ->and($first->warehouse_id)->toBe($warehouse->id)
        ->and($second->warehouse_id)->toBe($warehouse->id);
});

it('rejects duplicate asset tags and serial numbers within the same company', function () {
    $company = Company::factory()->create();

    Asset::factory()->company($company)->create(['asset_tag' => 'AST-00001', 'serial_no' => 'SN-1']);

    expect(fn () => Asset::factory()->company($company)->create(['asset_tag' => 'AST-00001', 'serial_no' => 'SN-9']))
        ->toThrow(QueryException::class);
});

it('rejects duplicate serial numbers even after the asset is soft deleted', function () {
    $company = Company::factory()->create();

    $asset = Asset::factory()->company($company)->create(['asset_tag' => 'AST-00001', 'serial_no' => 'SN-1']);
    $asset->delete();

    expect(fn () => Asset::factory()->company($company)->create(['asset_tag' => 'AST-00002', 'serial_no' => 'SN-1']))
        ->toThrow(ValidationException::class);
});

it('allows multiple null serial numbers and the same serial in another company', function () {
    $company = Company::factory()->create();
    $otherCompany = Company::factory()->create();

    Asset::factory()->company($company)->create(['asset_tag' => 'AST-00001', 'serial_no' => null]);
    Asset::factory()->company($company)->create(['asset_tag' => 'AST-00002', 'serial_no' => null]);
    Asset::factory()->company($otherCompany)->create(['asset_tag' => 'AST-00001', 'serial_no' => 'SN-1']);
    Asset::factory()->company($company)->create(['asset_tag' => 'AST-00003', 'serial_no' => 'SN-1']);

    expect(Asset::withoutGlobalScopes()->count())->toBe(4);
});

it('enforces mandatory warehouse for available assets', function () {
    $company = Company::factory()->create();

    $asset = Asset::factory()->company($company)->make(['status' => AssetStatus::Available]);
    $asset->warehouse_id = null;

    expect(fn () => $asset->save())
        ->toThrow(ValidationException::class);
});

it('clears warehouse and creates custody record when asset status is held', function () {
    $company = Company::factory()->create();
    $employee = Employee::factory()->create(['company_id' => $company->id, 'user_id' => User::factory(), 'is_active' => true]);

    $asset = Asset::factory()->company($company)->heldByEmployee($employee)->create();
    $custody = $asset->custodies()->first();

    expect($asset->status)->toBe(AssetStatus::Held)
        ->and($asset->warehouse_id)->toBeNull()
        ->and((float) $asset->available_quantity)->toBe(0.0)
        ->and($custody)->not->toBeNull()
        ->and($custody->employee_id)->toBe($employee->id);

    expect(fn () => AssetCustody::query()->create([
        'company_id'  => $company->id,
        'asset_id'    => $asset->id,
        'employee_id' => null,
        'site_id'     => null,
        'quantity'    => 1,
    ]))->toThrow(ValidationException::class);
});

it('clears warehouse and holds zero open custody when asset is scrapped or lost', function () {
    $company = Company::factory()->create();

    $scrapped = Asset::factory()->company($company)->scrapped()->create();
    $lost = Asset::factory()->company($company)->lost()->create();

    expect($scrapped->warehouse_id)->toBeNull()
        ->and((float) $scrapped->available_quantity)->toBe(0.0)
        ->and($scrapped->custodies()->count())->toBe(0)
        ->and($lost->warehouse_id)->toBeNull()
        ->and((float) $lost->available_quantity)->toBe(0.0)
        ->and($lost->custodies()->count())->toBe(0);
});

it('automatically creates an initial registered movement on asset creation', function () {
    $company = Company::factory()->create();
    $warehouse = AssetWarehouse::factory()->company($company)->create();

    $asset = Asset::factory()->company($company)->create([
        'warehouse_id' => $warehouse->id,
        'note'         => 'Initial manual addition',
    ]);

    $movement = AssetMovement::where('asset_id', $asset->id)->first();

    expect($movement)->not->toBeNull()
        ->and($movement->type)->toBe(MovementType::Registered)
        ->and($movement->source_type)->toBe(AssetSourceType::Manual)
        ->and($movement->to_warehouse_id)->toBe($warehouse->id)
        ->and($movement->from_display)->toBe('Manual Entry')
        ->and($movement->to_display)->toBe($warehouse->name);
});

it('resolves model relationships and casts', function () {
    $company = Company::factory()->create();
    $warehouse = AssetWarehouse::factory()->company($company)->create();
    $product = AssetProduct::factory()->company($company)->create();
    $site = AssetSite::factory()->company($company)->custodyZone()->create();
    $employee = Employee::factory()->create(['company_id' => $company->id, 'user_id' => User::factory(), 'is_active' => true]);

    $asset = Asset::factory()->company($company)->forProduct($product)->heldByEmployee($employee, $site)->create();
    $custody = $asset->custodies()->first();

    expect($asset->product)->not->toBeNull()
        ->and($asset->product->id)->toBe($product->id)
        ->and($asset->name)->toBe($product->name)
        ->and($asset->model)->toBe($product->model)
        ->and($asset->category)->toBe($product->category?->full_name)
        ->and($custody)->not->toBeNull()
        ->and($custody->site->id)->toBe($site->id)
        ->and($custody->employee->id)->toBe($employee->id)
        ->and($custody->holder_display)->toBe($employee->name.' — '.$site->name);
});

it('stores default custodian on site and rejects cross-company default custodian', function () {
    $company = Company::factory()->create();
    $otherCompany = Company::factory()->create();

    $employee = Employee::factory()->create([
        'company_id' => $company->id,
        'user_id'    => User::factory(),
    ]);
    $foreignEmployee = Employee::factory()->create([
        'company_id' => $otherCompany->id,
        'user_id'    => User::factory(),
    ]);

    $site = AssetSite::factory()->company($company)->create([
        'default_custodian_employee_id' => $employee->id,
    ]);

    expect($site->fresh()->default_custodian_employee_id)->toBe($employee->id)
        ->and($site->defaultCustodian->id)->toBe($employee->id);

    expect(fn () => AssetSite::factory()->company($company)->create([
        'default_custodian_employee_id' => $foreignEmployee->id,
    ]))->toThrow(CrossCompanyException::class);
});

it('casts attachments as arrays on asset movements', function () {
    $asset = Asset::factory()->create();

    $movement = AssetMovement::factory()->create([
        'company_id'  => $asset->company_id,
        'asset_id'    => $asset->id,
        'attachments' => ['assets/movements/doc1.pdf', 'assets/movements/photo1.jpg'],
    ]);

    expect($movement->fresh()->attachments)->toBe(['assets/movements/doc1.pdf', 'assets/movements/photo1.jpg']);
});

it('supports multi-level hierarchical asset categories and circular reference protection', function () {
    $parent = AssetCategory::factory()->create(['name' => 'Computers & IT']);
    $child = AssetCategory::factory()->withParent($parent)->create(['name' => 'Laptops']);
    $grandchild = AssetCategory::factory()->withParent($child)->create(['name' => 'MacBooks']);

    expect($parent->full_name)->toBe('Computers & IT')
        ->and($child->full_name)->toBe('Computers & IT / Laptops')
        ->and($child->parent_path)->toBe('/'.$parent->id.'/')
        ->and($grandchild->full_name)->toBe('Computers & IT / Laptops / MacBooks')
        ->and($grandchild->parent_path)->toBe('/'.$parent->id.'/'.$child->id.'/');

    expect(function () use ($parent, $grandchild) {
        $parent->parent_id = $grandchild->id;
        $parent->save();
    })->toThrow(ValidationException::class);
});

it('filters asset categories recursively using applySubtreeFilter', function () {
    $parent = AssetCategory::factory()->create(['name' => 'Electronics']);
    $child = AssetCategory::factory()->withParent($parent)->create(['name' => 'Smartphones']);
    $other = AssetCategory::factory()->create(['name' => 'Furniture']);

    $company = Company::factory()->create();
    $prod1 = AssetProduct::factory()->company($company)->create(['category_id' => $parent->id]);
    $prod2 = AssetProduct::factory()->company($company)->create(['category_id' => $child->id]);
    $prod3 = AssetProduct::factory()->company($company)->create(['category_id' => $other->id]);

    $query = AssetProduct::query();
    AssetCategory::applySubtreeFilter($query, $parent->id, 'category_id');
    $results = $query->pluck('id')->all();

    expect($results)->toContain($prod1->id)
        ->and($results)->toContain($prod2->id)
        ->and($results)->not->toContain($prod3->id);
});

it('supports multi-level hierarchical asset sites, uniform usage propagation, and circular reference protection', function () {
    $company = Company::factory()->create();

    $root = AssetSite::factory()->company($company)->assetLocation()->create(['name' => 'HQ']);
    $child = AssetSite::factory()->company($company)->withParent($root)->create(['name' => 'Building A']);
    $grandchild = AssetSite::factory()->company($company)->withParent($child)->create(['name' => 'Server Room 1']);

    expect($root->full_name)->toBe('HQ')
        ->and($child->full_name)->toBe('HQ / Building A')
        ->and($child->parent_path)->toBe('/'.$root->id.'/')
        ->and($child->usage_type)->toBe(AssetSiteUsage::AssetLocation)
        ->and($grandchild->full_name)->toBe('HQ / Building A / Server Room 1')
        ->and($grandchild->parent_path)->toBe('/'.$root->id.'/'.$child->id.'/')
        ->and($grandchild->usage_type)->toBe(AssetSiteUsage::AssetLocation);

    expect(function () use ($root, $grandchild) {
        $root->parent_id = $grandchild->id;
        $root->save();
    })->toThrow(ValidationException::class);

    $conflictingChild = AssetSite::factory()->company($company)->custodyZone()->create([
        'name'      => 'Conflicting Child',
        'parent_id' => $root->id,
    ]);
    expect($conflictingChild->usage_type)->toBe(AssetSiteUsage::AssetLocation);

    $otherCompany = Company::factory()->create();
    expect(function () use ($root, $otherCompany) {
        AssetSite::factory()->company($otherCompany)->create([
            'name'      => 'Foreign Child',
            'parent_id' => $root->id,
        ]);
    })->toThrow(CrossCompanyException::class);
});

it('supports direct placement creation of held fixed site assets and employee custody', function () {
    $company = Company::factory()->create();
    $product = AssetProduct::factory()->company($company)->create();
    $siteLocation = AssetSite::factory()->company($company)->assetLocation()->create(['name' => 'Data Center']);
    $custodyZone = AssetSite::factory()->company($company)->custodyZone()->create(['name' => 'Sales Office']);
    $employee = Employee::factory()->create(['company_id' => $company->id, 'user_id' => User::factory(), 'is_active' => true]);
    $service = app(AssetCustodyService::class);

    $fixedAsset = $service->register([
        'company_id'        => $company->id,
        'product_id'        => $product->id,
        'initial_placement' => 'site_asset',
        'site_id'           => $siteLocation->id,
    ]);

    $fixedCustody = $fixedAsset->custodies()->first();

    expect($fixedAsset->status)->toBe(AssetStatus::Held)
        ->and($fixedAsset->warehouse_id)->toBeNull()
        ->and($fixedCustody)->not->toBeNull()
        ->and($fixedCustody->site_id)->toBe($siteLocation->id)
        ->and($fixedCustody->employee_id)->toBeNull()
        ->and($fixedCustody->holder_display)->toBe($siteLocation->name);

    $fixedIssued = AssetMovement::where('asset_id', $fixedAsset->id)
        ->where('type', MovementType::Issued)
        ->first();

    expect($fixedIssued)->not->toBeNull()
        ->and($fixedIssued->custody_document_id)->not->toBeNull()
        ->and($fixedIssued->to_site_id)->toBe($siteLocation->id)
        ->and($fixedIssued->to_employee_id)->toBeNull();

    $empAsset = $service->register([
        'company_id'        => $company->id,
        'product_id'        => $product->id,
        'initial_placement' => 'employee_custody',
        'site_id'           => $custodyZone->id,
        'employee_id'       => $employee->id,
    ]);

    $empCustody = $empAsset->custodies()->first();

    expect($empAsset->status)->toBe(AssetStatus::Held)
        ->and($empCustody)->not->toBeNull()
        ->and($empCustody->employee_id)->toBe($employee->id)
        ->and($empCustody->site_id)->toBe($custodyZone->id)
        ->and($empCustody->holder_display)->toBe($employee->name.' — '.$custodyZone->name);

    $empIssued = AssetMovement::where('asset_id', $empAsset->id)
        ->where('type', MovementType::Issued)
        ->first();

    expect($empIssued)->not->toBeNull()
        ->and($empIssued->to_employee_id)->toBe($employee->id)
        ->and($empIssued->to_site_id)->toBe($custodyZone->id);

    expect(function () use ($service, $company, $product, $custodyZone): void {
        $service->register([
            'company_id'        => $company->id,
            'product_id'        => $product->id,
            'initial_placement' => 'site_asset',
            'site_id'           => $custodyZone->id,
        ]);
    })->toThrow(ValidationException::class);

    expect(function () use ($service, $company, $product, $siteLocation, $employee): void {
        $service->register([
            'company_id'        => $company->id,
            'product_id'        => $product->id,
            'initial_placement' => 'employee_custody',
            'site_id'           => $siteLocation->id,
            'employee_id'       => $employee->id,
        ]);
    })->toThrow(ValidationException::class);
});

it('adds product type, tracking mode, accounting treatment, and custody separation tables', function () {
    expect(Schema::hasColumn('asset_products', 'type'))->toBeTrue()
        ->and(Schema::hasColumn('asset_products', 'tracking_mode'))->toBeTrue()
        ->and(Schema::hasColumn('asset_products', 'default_accounting_treatment'))->toBeTrue()
        ->and(Schema::hasColumn('assets', 'initial_quantity'))->toBeTrue()
        ->and(Schema::hasColumn('assets', 'available_quantity'))->toBeTrue()
        ->and(Schema::hasColumn('assets', 'unit_cost'))->toBeTrue()
        ->and(Schema::hasColumn('assets', 'accounting_treatment'))->toBeTrue()
        ->and(Schema::hasColumn('assets', 'current_employee_id'))->toBeFalse()
        ->and(Schema::hasColumn('assets', 'parent_asset_id'))->toBeFalse()
        ->and(Schema::hasColumn('asset_movements', 'quantity'))->toBeTrue()
        ->and(Schema::hasColumn('asset_movements', 'custody_document_id'))->toBeTrue()
        ->and(Schema::hasTable('asset_custodies'))->toBeTrue()
        ->and(Schema::hasTable('custody_documents'))->toBeTrue()
        ->and(Schema::hasTable('custody_document_lines'))->toBeTrue();
});
