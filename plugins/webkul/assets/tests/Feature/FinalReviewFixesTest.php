<?php

require_once __DIR__.'/../../../support/tests/Helpers/TestBootstrapHelper.php';
require_once __DIR__.'/../../../support/tests/Helpers/FilamentHelper.php';

use Filament\Forms\Components\Select;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Webkul\Asset\Enums\AssetCondition;
use Webkul\Asset\Enums\AssetProductType;
use Webkul\Asset\Enums\AssetStatus;
use Webkul\Asset\Enums\AssetTrackingMode;
use Webkul\Asset\Enums\CustodyDocumentType;
use Webkul\Asset\Filament\Exports\AssetMovementExporter;
use Webkul\Asset\Filament\Resources\AssetMovementResource\Pages\ListAssetMovements;
use Webkul\Asset\Filament\Resources\CustodyDocumentResource;
use Webkul\Asset\Filament\Resources\CustodyDocumentResource\Pages\CreateCustodyDocument;
use Webkul\Asset\Filament\Resources\CustodyDocumentResource\Pages\ViewCustodyDocument;
use Webkul\Asset\Models\Asset;
use Webkul\Asset\Models\AssetCustody;
use Webkul\Asset\Models\AssetMovement;
use Webkul\Asset\Models\AssetProduct;
use Webkul\Asset\Models\AssetSite;
use Webkul\Asset\Models\AssetWarehouse;
use Webkul\Asset\Models\CustodyDocument;
use Webkul\Asset\Policies\CustodyDocumentPolicy;
use Webkul\Asset\Settings\AssetSettings;
use Webkul\Employee\Models\Employee;
use Webkul\Security\Enums\PermissionType;
use Webkul\Security\Models\User;
use Webkul\Support\Models\Company;

beforeEach(function () {
    TestBootstrapHelper::ensurePluginInstalled('assets');

    app(AssetSettings::class)->fill([
        'require_site_on_custody'           => false,
        'require_attachments_on_custody'    => false,
        'require_attachments_on_damage'     => false,
        'require_expected_return_date'      => false,
        'prevent_duplicate_product_custody' => false,
        'enable_site_assets'                => true,
    ])->save();
});

it('does not evaluate custody document guard relationships for global table users', function () {
    $user = FilamentHelper::actingAs([
        'view_any_asset_custody::document',
        'view_asset_custody::document',
    ]);
    $user->update(['resource_permission' => PermissionType::GLOBAL->value]);
    $user->refresh();
    Auth::guard('web')->setUser($user);

    $company = Company::query()->firstOrFail();
    $custodian = Employee::factory()->create([
        'company_id' => $company->id,
        'user_id'    => User::factory()->create()->id,
        'is_active'  => true,
    ]);
    $warehouse = AssetWarehouse::factory()->company($company)->active()->create([
        'custodian_employee_id' => $custodian->id,
    ]);
    $site = AssetSite::factory()->company($company)->custodyZone()->create([
        'default_custodian_employee_id' => $custodian->id,
    ]);
    $documents = CustodyDocument::factory()->count(5)->create([
        'company_id'        => $company->id,
        'type'              => CustodyDocumentType::Issue,
        'from_warehouse_id' => $warehouse->id,
        'to_site_id'        => $site->id,
    ]);

    $records = CustodyDocumentResource::getEloquentQuery()
        ->whereKey($documents->modelKeys())
        ->get();

    expect($records)->toHaveCount(5)
        ->and($records->every(fn (CustodyDocument $document): bool => ! $document->fromWarehouse->relationLoaded('custodian')))->toBeTrue()
        ->and($records->every(fn (CustodyDocument $document): bool => ! $document->toSite->relationLoaded('defaultCustodian')))->toBeTrue();

    $user->can('view_asset_custody::document');
    DB::flushQueryLog();
    DB::enableQueryLog();

    $policy = new CustodyDocumentPolicy;
    foreach ($records as $record) {
        expect($policy->view($user, $record))->toBeTrue();
    }

    expect(DB::getQueryLog())->toHaveCount(0);
    DB::disableQueryLog();
});

it('shows secondary serial numbers in custody print and view output', function () {
    FilamentHelper::actingAs([
        'view_any_asset_custody::document',
        'view_asset_custody::document',
        'view_asset_asset',
    ]);

    $company = Company::query()->firstOrFail();
    $warehouse = AssetWarehouse::factory()->company($company)->active()->create();
    $product = AssetProduct::factory()->company($company)->create([
        'type'          => AssetProductType::Asset,
        'tracking_mode' => AssetTrackingMode::Unit,
    ]);
    $asset = Asset::factory()->company($company)->forProduct($product)->available($warehouse)->create([
        'serial_no'           => 'PRIMARY-PRINT-001',
        'secondary_serial_no' => 'IMEI-PRINT-001',
    ]);
    $document = CustodyDocument::query()->create([
        'company_id'        => $company->id,
        'type'              => CustodyDocumentType::Issue,
        'from_warehouse_id' => $warehouse->id,
    ]);
    $document->lines()->create([
        'asset_id'        => $asset->id,
        'product_id'      => $product->id,
        'quantity'        => 1,
        'condition_after' => AssetCondition::New,
    ]);
    $document->load(['company', 'lines.asset', 'lines.product']);

    $html = view('assets::filament.resources.custody-documents.actions.print-custody-document', [
        'record' => $document,
        'isRtl'  => false,
        'terms'  => null,
    ])->render();

    expect($html)->toContain('PRIMARY-PRINT-001', 'IMEI-PRINT-001');

    Livewire::test(ViewCustodyDocument::class, ['record' => $document->getRouteKey()])
        ->assertOk()
        ->assertSee('IMEI-PRINT-001');
});

it('uses exact day boundaries in movement table and export filters', function () {
    FilamentHelper::actingAs(['view_any_asset_asset::movement']);

    $company = Company::query()->firstOrFail();
    $asset = Asset::factory()->company($company)->create();
    $start = AssetMovement::factory()->issue()->create([
        'company_id'  => $company->id,
        'asset_id'    => $asset->id,
        'occurred_at' => '2026-02-15 00:00:00',
    ]);
    $end = AssetMovement::factory()->issue()->create([
        'company_id'  => $company->id,
        'asset_id'    => $asset->id,
        'occurred_at' => '2026-02-15 23:59:59',
    ]);
    $nextDay = AssetMovement::factory()->issue()->create([
        'company_id'  => $company->id,
        'asset_id'    => $asset->id,
        'occurred_at' => '2026-02-16 00:00:00',
    ]);

    Livewire::test(ListAssetMovements::class)
        ->filterTable('occurred_at', ['from' => '2026-02-15', 'until' => '2026-02-15'])
        ->assertCanSeeTableRecords([$start, $end])
        ->assertCanNotSeeTableRecords([$nextDay]);

    $exportedIds = AssetMovementExporter::applyExportOptions(
        AssetMovement::withoutGlobalScopes()->whereKey([$start->id, $end->id, $nextDay->id]),
        ['date_from' => '2026-02-15', 'date_until' => '2026-02-15'],
    )->pluck('id')->all();

    expect($exportedIds)->toEqualCanonicalizing([$start->id, $end->id]);
});

it('keeps duplicate quantity custody slices distinct in return documents', function () {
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
    $siteA = AssetSite::factory()->company($company)->custodyZone()->create(['name' => 'Slice Site A']);
    $siteB = AssetSite::factory()->company($company)->custodyZone()->create(['name' => 'Slice Site B']);
    $product = AssetProduct::factory()->company($company)->create([
        'type'          => AssetProductType::Asset,
        'tracking_mode' => AssetTrackingMode::Quantity,
    ]);
    $asset = Asset::query()->create([
        'company_id'         => $company->id,
        'product_id'         => $product->id,
        'asset_tag'          => 'SLICE-ASSET-001',
        'status'             => AssetStatus::Held,
        'initial_quantity'   => 5,
        'available_quantity' => 0,
    ]);
    $sliceA = AssetCustody::query()->create([
        'company_id'  => $company->id,
        'asset_id'    => $asset->id,
        'product_id'  => $product->id,
        'employee_id' => $employee->id,
        'site_id'     => $siteA->id,
        'condition'   => AssetCondition::Good,
        'quantity'    => 3,
        'issued_at'   => now()->subDay(),
    ]);
    $sliceB = AssetCustody::query()->create([
        'company_id'  => $company->id,
        'asset_id'    => $asset->id,
        'product_id'  => $product->id,
        'employee_id' => $employee->id,
        'site_id'     => $siteB->id,
        'condition'   => AssetCondition::Fair,
        'quantity'    => 2,
        'issued_at'   => now()->subDay(),
    ]);

    $component = Livewire::test(CreateCustodyDocument::class)
        ->fillForm([
            'company_id'       => $company->id,
            'type'             => CustodyDocumentType::Return->value,
            'from_employee_id' => $employee->id,
            'to_warehouse_id'  => $warehouse->id,
        ]);

    if (blank($component->get('data.lines'))) {
        $component->set('data.lines', [(string) Str::uuid() => []]);
    }

    $lineKey = array_key_first($component->get('data.lines'));
    $assetSelect = collect($component->instance()->getSchema('form')->getFlatComponents())
        ->first(fn ($field): bool => $field instanceof Select
            && $field->getName() === 'asset_id'
            && str_contains($field->getStatePath(), (string) $lineKey));
    $results = $assetSelect->getSearchResults('SLICE-ASSET-001');

    expect($results)->toHaveKeys(["custody:{$sliceA->id}", "custody:{$sliceB->id}"])
        ->and($results["custody:{$sliceA->id}"])->toContain('Slice Site A', AssetCondition::Good->getLabel())
        ->and($results["custody:{$sliceB->id}"])->toContain('Slice Site B', AssetCondition::Fair->getLabel());

    $component->set("data.lines.{$lineKey}.asset_id", "custody:{$sliceB->id}");
    $line = $component->get("data.lines.{$lineKey}");

    expect((int) $line['selected_asset_id'])->toBe($asset->id)
        ->and((int) $line['custody_id'])->toBe($sliceB->id)
        ->and((int) $line['from_site_id'])->toBe($siteB->id)
        ->and((float) $line['max_quantity'])->toBe(2.0)
        ->and($line['condition_before'])->toBe(AssetCondition::Fair->value);

    $component
        ->call('create')
        ->assertHasNoFormErrors();

    $created = CustodyDocument::query()
        ->where('type', CustodyDocumentType::Return)
        ->latest('id')
        ->firstOrFail();
    $createdLine = $created->lines()->firstOrFail();

    expect($createdLine->asset_id)->toBe($asset->id)
        ->and($createdLine->custody_id)->toBe($sliceB->id)
        ->and($createdLine->from_site_id)->toBe($siteB->id);
});
