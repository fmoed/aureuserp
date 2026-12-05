<?php

require_once __DIR__.'/../../../support/tests/Helpers/TestBootstrapHelper.php';
require_once __DIR__.'/../../../support/tests/Helpers/FilamentHelper.php';

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Webkul\Asset\Database\Seeders\RolePermissionSeeder;
use Webkul\Asset\Enums\AssetAccountingTreatment;
use Webkul\Asset\Enums\AssetCondition;
use Webkul\Asset\Enums\AssetProductType;
use Webkul\Asset\Enums\AssetStatus;
use Webkul\Asset\Enums\AssetTrackingMode;
use Webkul\Asset\Enums\CustodyDocumentStatus;
use Webkul\Asset\Enums\CustodyDocumentType;
use Webkul\Asset\Enums\MovementType;
use Webkul\Asset\Filament\Resources\AssetCustodyResource\Pages\ListAssetCustodies;
use Webkul\Asset\Filament\Resources\AssetResource;
use Webkul\Asset\Filament\Resources\AssetResource\Pages\EditAsset;
use Webkul\Asset\Filament\Resources\AssetResource\Pages\ListAssets;
use Webkul\Asset\Filament\Resources\CustodyDocumentResource;
use Webkul\Asset\Filament\Resources\CustodyDocumentResource\Pages\CreateCustodyDocument;
use Webkul\Asset\Filament\Resources\CustodyDocumentResource\Pages\ListCustodyDocuments;
use Webkul\Asset\Filament\Resources\CustodyDocumentResource\Pages\ViewCustodyDocument;
use Webkul\Asset\Models\Asset;
use Webkul\Asset\Models\AssetCategory;
use Webkul\Asset\Models\AssetCustody;
use Webkul\Asset\Models\AssetMovement;
use Webkul\Asset\Models\AssetProduct;
use Webkul\Asset\Models\AssetSite;
use Webkul\Asset\Models\AssetWarehouse;
use Webkul\Asset\Models\CustodyDocument;
use Webkul\Asset\Services\AssetCustodyService;
use Webkul\Asset\Services\CustodyDocumentService;
use Webkul\Asset\Settings\AssetSettings;
use Webkul\Employee\Models\Employee;
use Webkul\Security\Models\User;
use Webkul\Support\Models\Company;

beforeEach(function () {
    TestBootstrapHelper::ensurePluginInstalled('assets');

    $settings = app(AssetSettings::class);
    $settings->custody_document_prefix = 'CUS-';
    $settings->custody_document_padding = 5;
    $settings->capitalization_threshold = null;
    $settings->require_attachments_on_custody = false;
    $settings->require_attachments_on_damage = false;
    $settings->require_site_on_custody = false;
    $settings->save();
});

it('tracks quantity-based durable assets across multiple custody cycles without creating duplicate or child asset rows (AST-00814 scenario)', function () {
    $company = Company::factory()->create();
    $warehouse = AssetWarehouse::factory()->company($company)->active()->create();
    $site1 = AssetSite::factory()->company($company)->custodyZone()->create();
    $site2 = AssetSite::factory()->company($company)->custodyZone()->create();

    $employees = collect(range(1, 4))->map(fn () => Employee::factory()->create([
        'company_id' => $company->id,
        'user_id'    => User::factory()->create()->id,
        'is_active'  => true,
    ]));

    $product = AssetProduct::factory()->company($company)->create([
        'name'          => 'Safety Harness Kit',
        'type'          => AssetProductType::Asset,
        'tracking_mode' => AssetTrackingMode::Quantity,
        'cost'          => 250.00,
    ]);

    $asset = Asset::query()->create([
        'company_id'       => $company->id,
        'product_id'       => $product->id,
        'warehouse_id'     => $warehouse->id,
        'asset_tag'        => 'AST-00814',
        'initial_quantity' => 2,
    ]);

    expect((float) $asset->available_quantity)->toBe(2.0)
        ->and((float) $asset->held_quantity)->toBe(0.0)
        ->and($asset->serial_no)->toBeNull()
        ->and((float) $asset->unit_cost)->toBe(250.0)
        ->and((float) $asset->cost)->toBe(500.0);

    $service = app(AssetCustodyService::class);

    // Issue 1 to Employee 1 and 1 to Employee 2
    $service->issue($asset, ['employee_id' => $employees[0]->id, 'site_id' => $site1->id, 'quantity' => 1]);
    $service->issue($asset->fresh(), ['employee_id' => $employees[1]->id, 'site_id' => $site2->id, 'quantity' => 1]);

    $asset->refresh();
    expect(Asset::withTrashed()->where('company_id', $company->id)->count())->toBe(1)
        ->and(AssetCustody::where('asset_id', $asset->id)->count())->toBe(2)
        ->and($asset->status)->toBe(AssetStatus::Held)
        ->and((float) $asset->available_quantity)->toBe(0.0)
        ->and((float) $asset->held_quantity)->toBe(2.0);

    // Direct asset-level return without specifying custody slice fails unambiguously
    expect(fn () => $service->return($asset, ['warehouse_id' => $warehouse->id]))
        ->toThrow(ValidationException::class);

    // Issuing beyond available quantity fails
    expect(fn () => $service->issue($asset, ['employee_id' => $employees[2]->id, 'quantity' => 1]))
        ->toThrow(ValidationException::class);

    // Return Employee 1's custody slice -> hard-deletes that AssetCustody row, stock returns to warehouse
    $custody1 = AssetCustody::where('asset_id', $asset->id)->where('employee_id', $employees[0]->id)->firstOrFail();
    $service->return($custody1, ['warehouse_id' => $warehouse->id, 'quantity' => 1]);

    $asset->refresh();
    expect(AssetCustody::find($custody1->id))->toBeNull()
        ->and(AssetCustody::where('asset_id', $asset->id)->count())->toBe(1)
        ->and(Asset::withTrashed()->where('company_id', $company->id)->count())->toBe(1)
        ->and($asset->status)->toBe(AssetStatus::Available)
        ->and((float) $asset->available_quantity)->toBe(1.0)
        ->and((float) $asset->held_quantity)->toBe(1.0);

    // Issue to Employee 3, return Employee 2, issue to Employee 4 -> still 1 asset row & 2 active custodies
    $service->issue($asset, ['employee_id' => $employees[2]->id, 'quantity' => 1]);
    $custody2 = AssetCustody::where('asset_id', $asset->id)->where('employee_id', $employees[1]->id)->firstOrFail();
    $service->return($custody2, ['warehouse_id' => $warehouse->id, 'quantity' => 1]);
    $service->issue($asset->fresh(), ['employee_id' => $employees[3]->id, 'quantity' => 1]);

    $asset->refresh();
    expect(Asset::withTrashed()->where('company_id', $company->id)->count())->toBe(1)
        ->and(AssetCustody::where('asset_id', $asset->id)->count())->toBe(2)
        ->and(AssetCustody::where('asset_id', $asset->id)->pluck('employee_id')->all())
        ->toEqualCanonicalizing([$employees[2]->id, $employees[3]->id])
        ->and((float) $asset->available_quantity)->toBe(0.0)
        ->and((float) $asset->held_quantity)->toBe(2.0)
        ->and($asset->movements()->where('type', MovementType::Issued)->count())->toBe(4)
        ->and($asset->movements()->where('type', MovementType::Returned)->count())->toBe(2);
});

it('creates a multi-line draft custody document, confirms it atomically, enforces immutability, and streams printable PDF', function () {
    FilamentHelper::actingAs([
        'view_any_asset_custody::document',
        'view_asset_custody::document',
        'create_asset_custody::document',
        'update_asset_custody::document',
        'delete_asset_custody::document',
    ]);

    $company = Company::query()->firstOrFail();
    $warehouse = AssetWarehouse::factory()->company($company)->active()->create();
    $site = AssetSite::factory()->company($company)->custodyZone()->create();
    $employee = Employee::factory()->create([
        'company_id' => $company->id,
        'user_id'    => User::factory()->create()->id,
        'is_active'  => true,
    ]);

    $unitProduct = AssetProduct::factory()->company($company)->create([
        'type'          => AssetProductType::Asset,
        'tracking_mode' => AssetTrackingMode::Unit,
        'cost'          => 3000.00,
    ]);
    $qtyProduct = AssetProduct::factory()->company($company)->create([
        'type'          => AssetProductType::Asset,
        'tracking_mode' => AssetTrackingMode::Quantity,
        'cost'          => 150.00,
    ]);

    $unitAsset = Asset::factory()->company($company)->forProduct($unitProduct)->available($warehouse)->create();
    $qtyAsset = Asset::query()->create([
        'company_id'       => $company->id,
        'product_id'       => $qtyProduct->id,
        'warehouse_id'     => $warehouse->id,
        'initial_quantity' => 5,
    ]);

    $document = CustodyDocument::query()->create([
        'company_id'        => $company->id,
        'type'              => CustodyDocumentType::Issue,
        'from_warehouse_id' => $warehouse->id,
        'to_employee_id'    => $employee->id,
        'to_site_id'        => $site->id,
        'occurred_at'       => now(),
        'note'              => 'Onboarding kit handover',
    ]);

    $document->lines()->createMany([
        [
            'asset_id'         => $unitAsset->id,
            'product_id'       => $unitProduct->id,
            'quantity'         => 1,
            'condition_before' => AssetCondition::New,
            'condition_after'  => AssetCondition::Good,
        ],
        [
            'asset_id'         => $qtyAsset->id,
            'product_id'       => $qtyProduct->id,
            'quantity'         => 2,
            'condition_before' => AssetCondition::New,
            'condition_after'  => AssetCondition::New,
        ],
    ]);

    // While Draft: no custody or issued movement exists
    expect($document->number)->toBe('CUS-00001')
        ->and($document->status)->toBe(CustodyDocumentStatus::Draft)
        ->and(AssetCustody::count())->toBe(0)
        ->and($unitAsset->fresh()->status)->toBe(AssetStatus::Available);

    // Confirm via ViewCustodyDocument action
    Livewire::test(ViewCustodyDocument::class, ['record' => $document->getRouteKey()])
        ->assertOk()
        ->assertActionVisible('confirm')
        ->callAction('confirm')
        ->assertHasNoActionErrors();

    $document->refresh();
    $unitAsset->refresh();
    $qtyAsset->refresh();

    expect($document->status)->toBe(CustodyDocumentStatus::Confirmed)
        ->and($document->confirmed_at)->not->toBeNull()
        ->and($unitAsset->status)->toBe(AssetStatus::Held)
        ->and((float) $unitAsset->available_quantity)->toBe(0.0)
        ->and((float) $qtyAsset->available_quantity)->toBe(3.0)
        ->and((float) $qtyAsset->held_quantity)->toBe(2.0)
        ->and(AssetCustody::count())->toBe(2)
        ->and(AssetMovement::where('custody_document_id', $document->id)->count())->toBe(2);

    // Immutability after confirmation
    expect(fn () => $document->fresh()->update(['to_employee_id' => null]))->toThrow(ValidationException::class)
        ->and(fn () => $document->fresh()->delete())->toThrow(ValidationException::class)
        ->and(fn () => $document->lines()->first()->update(['quantity' => 9]))->toThrow(ValidationException::class);

    // Signed receipt attachment upload remains permitted once after confirmation, then locks permanently
    $document->fresh()->update(['attachments' => ['assets/signed/cus-00001.pdf']]);
    expect($document->fresh()->attachments)->toBe(['assets/signed/cus-00001.pdf']);

    expect(fn () => $document->fresh()->update(['attachments' => ['assets/signed/tampered.pdf']]))
        ->toThrow(ValidationException::class);

    // Printable PDF stream works
    Livewire::test(ViewCustodyDocument::class, ['record' => $document->getRouteKey()])
        ->assertActionHidden('uploadSignedAttachments')
        ->callAction('printDocument')
        ->assertFileDownloaded('Custody-Document-CUS-00001.pdf');
});

it('loads all multi-zone employee custodies into a Return document for full employee clearance', function () {
    FilamentHelper::actingAs([
        'view_any_asset_custody::document',
        'create_asset_custody::document',
        'update_asset_custody::document',
    ]);

    $company = Company::query()->firstOrFail();
    $warehouse = AssetWarehouse::factory()->company($company)->active()->create();
    $zoneA = AssetSite::factory()->company($company)->custodyZone()->create(['name' => 'Zone A']);
    $zoneB = AssetSite::factory()->company($company)->custodyZone()->create(['name' => 'Zone B']);
    $employee = Employee::factory()->create([
        'company_id' => $company->id,
        'user_id'    => User::factory()->create()->id,
        'is_active'  => true,
    ]);

    $assetA = Asset::factory()->company($company)->heldByEmployee($employee, $zoneA)->create();
    $assetB = Asset::factory()->company($company)->heldByEmployee($employee, $zoneB)->create();

    Livewire::test(CreateCustodyDocument::class)
        ->fillForm([
            'company_id'       => $company->id,
            'type'             => CustodyDocumentType::Return->value,
            'from_employee_id' => $employee->id,
            'to_warehouse_id'  => $warehouse->id,
            'occurred_at'      => now(),
        ])
        ->callFormComponentAction('from_employee_id', 'loadEmployeeCustodies')
        ->call('create')
        ->assertHasNoFormErrors();

    $document = CustodyDocument::query()->where('type', CustodyDocumentType::Return)->firstOrFail();

    expect($document->lines()->count())->toBe(2);

    app(CustodyDocumentService::class)->confirm($document);

    expect(AssetCustody::where('employee_id', $employee->id)->count())->toBe(0)
        ->and($assetA->fresh()->status)->toBe(AssetStatus::Available)
        ->and($assetA->fresh()->warehouse_id)->toBe($warehouse->id)
        ->and($assetB->fresh()->status)->toBe(AssetStatus::Available)
        ->and($assetB->fresh()->warehouse_id)->toBe($warehouse->id);

    $movA = AssetMovement::where('custody_document_id', $document->id)->where('asset_id', $assetA->id)->firstOrFail();
    $movB = AssetMovement::where('custody_document_id', $document->id)->where('asset_id', $assetB->id)->firstOrFail();

    expect($movA->from_site_id)->toBe($zoneA->id)
        ->and($movB->from_site_id)->toBe($zoneB->id);
});

it('resolves asset accounting treatment against capitalization_threshold and rejects capitalized consumables', function () {
    $company = Company::factory()->create();
    $warehouse = AssetWarehouse::factory()->company($company)->active()->create();

    app(AssetSettings::class)->fill(['capitalization_threshold' => 1000.0])->save();

    $autoProduct = AssetProduct::factory()->company($company)->create([
        'type'                         => AssetProductType::Asset,
        'tracking_mode'                => AssetTrackingMode::Unit,
        'default_accounting_treatment' => null,
        'cost'                         => 0,
    ]);

    $lowValueAsset = Asset::query()->create([
        'company_id'   => $company->id,
        'product_id'   => $autoProduct->id,
        'warehouse_id' => $warehouse->id,
        'cost'         => 500.00,
    ]);

    $highValueAsset = Asset::query()->create([
        'company_id'   => $company->id,
        'product_id'   => $autoProduct->id,
        'warehouse_id' => $warehouse->id,
        'cost'         => 2500.00,
    ]);

    expect($lowValueAsset->accounting_treatment)->toBe(AssetAccountingTreatment::Expensed)
        ->and($highValueAsset->accounting_treatment)->toBe(AssetAccountingTreatment::Capitalized);

    $consumableProduct = AssetProduct::factory()->company($company)->create([
        'type' => AssetProductType::Consumable,
    ]);

    expect(fn () => Asset::query()->create([
        'company_id'           => $company->id,
        'product_id'           => $consumableProduct->id,
        'warehouse_id'         => $warehouse->id,
        'initial_quantity'     => 10,
        'accounting_treatment' => AssetAccountingTreatment::Capitalized,
    ]))->toThrow(ValidationException::class);
});

it('enforces RBAC separation for Custody Officer vs Asset master register', function () {
    (new RolePermissionSeeder)->run();

    $company = Company::query()->firstOrFail();
    $warehouse = AssetWarehouse::factory()->company($company)->active()->create();
    $product = AssetProduct::factory()->company($company)->create([
        'category_id' => AssetCategory::factory()->company($company)->create()->id,
    ]);
    $asset = Asset::factory()->company($company)->forProduct($product)->available($warehouse)->create();

    $officer = FilamentHelper::actingAsCompanyUser($company, []);
    $custodyOfficerRole = Role::findByName('Custody Officer', 'web');
    $officer->assignRole($custodyOfficerRole);
    Auth::shouldUse('web');
    Auth::guard('web')->setUser($officer);

    expect(AssetResource::canViewAny())->toBeTrue()
        ->and(AssetResource::canEdit($asset))->toBeFalse()
        ->and(AssetResource::canDelete($asset))->toBeFalse()
        ->and(CustodyDocumentResource::canViewAny())->toBeTrue()
        ->and(CustodyDocumentResource::canCreate())->toBeTrue();

    Livewire::test(ListAssets::class)->assertOk();
    Livewire::test(ListAssetCustodies::class)->assertOk();
    Livewire::test(ListCustodyDocuments::class)->assertOk();
    Livewire::test(EditAsset::class, ['record' => $asset->getRouteKey()])->assertForbidden();
});

it('searches custody document line assets by tag, serial, and product name (without id) and hides quantity for unit-tracked assets', function () {
    FilamentHelper::actingAs([
        'view_any_asset_custody::document',
        'create_asset_custody::document',
        'update_asset_custody::document',
    ]);

    $company = Company::query()->firstOrFail();
    $warehouse = AssetWarehouse::factory()->company($company)->active()->create();
    $employee = Employee::factory()->create([
        'company_id' => $company->id,
        'user_id'    => User::factory()->create()->id,
        'is_active'  => true,
    ]);

    $unitProduct = AssetProduct::factory()->company($company)->create([
        'name'          => 'Samsung Galaxy Tab Ultra',
        'model'         => 'SM-MOD-ONLY',
        'type'          => AssetProductType::Asset,
        'tracking_mode' => AssetTrackingMode::Unit,
    ]);
    $qtyProduct = AssetProduct::factory()->company($company)->create([
        'name'          => 'Bulk Monitor Stand',
        'type'          => AssetProductType::Asset,
        'tracking_mode' => AssetTrackingMode::Quantity,
    ]);

    // Seed 30 assets before target so it sits beyond initial 25 options
    Asset::factory()->count(30)->company($company)->available($warehouse)->create();

    $targetUnit = Asset::factory()->company($company)->forProduct($unitProduct)->available($warehouse)->create([
        'asset_tag' => 'AST-99809',
        'serial_no' => 'SN-GALAXY-809',
    ]);

    $targetQty = Asset::query()->create([
        'company_id'       => $company->id,
        'product_id'       => $qtyProduct->id,
        'warehouse_id'     => $warehouse->id,
        'asset_tag'        => 'AST-99900',
        'initial_quantity' => 5,
    ]);

    $livewire = Livewire::test(CreateCustodyDocument::class)
        ->fillForm([
            'company_id'        => $company->id,
            'type'              => CustodyDocumentType::Issue->value,
            'from_warehouse_id' => $warehouse->id,
            'to_employee_id'    => $employee->id,
        ]);

    $lineKey = array_key_first($livewire->get('data.lines'));
    $assetSelect = collect($livewire->instance()->getSchema('form')->getFlatComponents())
        ->first(fn ($component) => method_exists($component, 'getName') && $component->getName() === 'asset_id');

    expect($assetSelect->getSearchResults((string) $targetUnit->id))->not->toHaveKey($targetUnit->id)
        ->and($assetSelect->getSearchResults('SM-MOD-ONLY'))->not->toHaveKey($targetUnit->id)
        ->and($assetSelect->getSearchResults('AST-99809'))->toHaveKey($targetUnit->id)
        ->and($assetSelect->getSearchResults('SN-GALAXY-809'))->toHaveKey($targetUnit->id)
        ->and($assetSelect->getSearchResults('Samsung Galaxy Tab'))->toHaveKey($targetUnit->id)
        ->and($assetSelect->getSearchResults('Bulk Monitor Stand'))->toHaveKey($targetQty->id);

    // Selecting unit-tracked asset keeps quantity hidden and submits cleanly with quantity = 1
    $livewire
        ->set("data.lines.{$lineKey}.asset_id", $targetUnit->id)
        ->assertFormFieldIsHidden("lines.{$lineKey}.quantity")
        ->call('create')
        ->assertHasNoFormErrors();

    $createdDoc = CustodyDocument::query()->whereHas('lines', fn ($q) => $q->where('asset_id', $targetUnit->id))->firstOrFail();
    expect((float) $createdDoc->lines()->firstOrFail()->quantity)->toBe(1.0);

    // Switching to a quantity-tracked asset reveals quantity
    $qtyLivewire = Livewire::test(CreateCustodyDocument::class)
        ->fillForm([
            'company_id'        => $company->id,
            'type'              => CustodyDocumentType::Issue->value,
            'from_warehouse_id' => $warehouse->id,
            'to_employee_id'    => $employee->id,
        ]);
    $qtyLineKey = array_key_first($qtyLivewire->get('data.lines'));
    $qtyLivewire
        ->set("data.lines.{$qtyLineKey}.asset_id", $targetQty->id)
        ->assertFormFieldIsVisible("lines.{$qtyLineKey}.quantity");

    // Model-level guard forces quantity = 1 for unit-tracked assets
    $doc = CustodyDocument::query()->create([
        'company_id'        => $company->id,
        'type'              => CustodyDocumentType::Issue,
        'from_warehouse_id' => $warehouse->id,
        'to_employee_id'    => $employee->id,
    ]);
    $unitLine = $doc->lines()->create([
        'asset_id' => $targetUnit->id,
        'quantity' => 5,
    ]);

    expect((float) $unitLine->fresh()->quantity)->toBe(1.0);
});

it('stores and serves custody attachments privately with authentication, permission, and company scoping checks', function () {
    Storage::fake('local');

    $company = Company::query()->firstOrFail();
    $otherCompany = Company::factory()->create();
    $warehouse = AssetWarehouse::factory()->company($company)->active()->create();
    $employee = Employee::factory()->create([
        'company_id' => $company->id,
        'user_id'    => User::factory()->create()->id,
        'is_active'  => true,
    ]);
    $asset = Asset::factory()->company($company)->available($warehouse)->create();

    $path = 'assets/attachments/signed-voucher-01.pdf';
    Storage::disk('local')->put($path, '%PDF-1.4 signed');

    $document = CustodyDocument::query()->create([
        'company_id'        => $company->id,
        'type'              => CustodyDocumentType::Issue,
        'from_warehouse_id' => $warehouse->id,
        'to_employee_id'    => $employee->id,
        'attachments'       => [$path],
    ]);
    $document->lines()->create([
        'asset_id' => $asset->id,
        'quantity' => 1,
    ]);

    app(CustodyDocumentService::class)->confirm($document);
    $document = $document->fresh();
    $movement = AssetMovement::query()->where('custody_document_id', $document->id)->firstOrFail();

    $docUrl = route('assets.attachments.show', ['type' => 'document', 'id' => $document->id, 'index' => 0]);
    $movUrl = route('assets.attachments.show', ['type' => 'movement', 'id' => $movement->id, 'index' => 0]);

    // 1. Unauthenticated guest is redirected (never serves private document)
    auth()->logout();
    test()->get($docUrl)->assertRedirect();

    // 2. Authenticated user without view permission gets 403
    FilamentHelper::actingAs([]);
    Auth::shouldUse('web');
    test()->get($docUrl)->assertForbidden();
    test()->get($movUrl)->assertForbidden();

    // 3. Authorized user receives the private file with no-store headers + ViewCustodyDocument displays it
    FilamentHelper::actingAs(['view_any_asset_custody::document', 'view_asset_custody::document', 'view_asset_asset']);
    Auth::shouldUse('web');

    $response = test()->get($docUrl);
    $response->assertOk();
    expect($response->headers->get('Cache-Control'))->toContain('private', 'no-store');

    test()->get($movUrl)->assertOk();

    Livewire::test(ViewCustodyDocument::class, ['record' => $document->getRouteKey()])
        ->assertOk()
        ->assertSee('signed-voucher-01.pdf')
        ->assertSee($docUrl)
        ->assertActionHidden('uploadSignedAttachments');

    // 4. Cross-company user cannot access another company's document (404 via CompanyScope)
    FilamentHelper::actingAsCompanyUser($otherCompany, ['view_asset_custody::document', 'view_asset_asset']);
    Auth::shouldUse('web');
    test()->get($docUrl)->assertNotFound();
    test()->get($movUrl)->assertNotFound();
});
