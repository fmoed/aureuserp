<?php

namespace Webkul\Asset;

use Filament\Panel;
use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Webkul\Asset\Database\Seeders\DatabaseSeeder;
use Webkul\Asset\Database\Seeders\RolePermissionSeeder;
use Webkul\Asset\Filament\Resources\AssetSiteResource\RelationManagers\SiteAssetsRelationManager;
use Webkul\Asset\Models\Asset;
use Webkul\Asset\Models\AssetCategory;
use Webkul\Asset\Models\AssetCustody;
use Webkul\Asset\Models\AssetMovement;
use Webkul\Asset\Models\AssetProduct;
use Webkul\Asset\Models\AssetSite;
use Webkul\Asset\Models\AssetWarehouse;
use Webkul\Asset\Models\CustodyDocument;
use Webkul\Asset\Observers\EmployeeObserver;
use Webkul\Asset\Policies\AssetCategoryPolicy;
use Webkul\Asset\Policies\AssetCustodyPolicy;
use Webkul\Asset\Policies\AssetMovementPolicy;
use Webkul\Asset\Policies\AssetPolicy;
use Webkul\Asset\Policies\AssetProductPolicy;
use Webkul\Asset\Policies\AssetSitePolicy;
use Webkul\Asset\Policies\AssetWarehousePolicy;
use Webkul\Asset\Policies\CustodyDocumentPolicy;
use Webkul\Asset\Services\AssetCustodyService;
use Webkul\Asset\Services\CustodyDocumentService;
use Webkul\Asset\Settings\AssetSettings;
use Webkul\Chatter\Services\ChatterCleanupService;
use Webkul\Employee\Models\Employee;
use Webkul\PluginManager\Console\Commands\InstallCommand;
use Webkul\PluginManager\Console\Commands\UninstallCommand;
use Webkul\PluginManager\Package;
use Webkul\PluginManager\PackageServiceProvider;
use Webkul\Support\Services\SequenceService;

class AssetServiceProvider extends PackageServiceProvider
{
    public static string $name = 'assets';

    public static string $viewNamespace = 'assets';

    public function configureCustomPackage(Package $package): void
    {
        $package->name(static::$name)
            ->hasViews()
            ->hasTranslations()
            ->hasRoute('web')
            ->hasMigrations([
                '2026_03_20_000001_create_asset_sites_table',
                '2026_03_20_000002_create_assets_table',
                '2026_03_20_000003_create_custody_documents_and_custodies_tables',
                '2026_03_20_000004_create_asset_movements_table',
            ])
            ->runsMigrations()
            ->hasSettings([
                '2026_03_20_000001_create_assets_settings',
            ])
            ->runsSettings()
            ->hasDependencies(['employees'])
            ->hasSeeder(DatabaseSeeder::class)
            ->hasInstallCommand(function (InstallCommand $command): void {
                $command
                    ->installDependencies()
                    ->runsMigrations()
                    ->endWith(function (InstallCommand $command): void {
                        $command->call(RolePermissionSeeder::class);
                    });
            })
            ->hasUninstallCommand(function (UninstallCommand $command): void {
                $command->endWith(function (): void {
                    SequenceService::purge([
                        AssetCustodyService::SEQUENCE_CODE,
                        CustodyDocumentService::SEQUENCE_CODE,
                    ]);

                    ChatterCleanupService::purgeForModels([
                        Asset::class,
                        AssetProduct::class,
                        AssetSite::class,
                        AssetWarehouse::class,
                        CustodyDocument::class,
                    ]);
                });
            })
            ->icon('assets');
    }

    public function packageRegistered(): void
    {
        $this->app->scoped(AssetSettings::class);

        Panel::configureUsing(fn (Panel $panel) => $panel->plugin(AssetPlugin::make()));

        FilamentView::registerRenderHook(
            PanelsRenderHook::RESOURCE_RELATION_MANAGER_BEFORE,
            fn (): View => view('table-views::filament.resources.pages.list-records.favorites-views'),
            scopes: SiteAssetsRelationManager::class,
        );
    }

    public function packageBooted(): void
    {
        Gate::policy(Asset::class, AssetPolicy::class);
        Gate::policy(AssetCategory::class, AssetCategoryPolicy::class);
        Gate::policy(AssetCustody::class, AssetCustodyPolicy::class);
        Gate::policy(AssetMovement::class, AssetMovementPolicy::class);
        Gate::policy(AssetProduct::class, AssetProductPolicy::class);
        Gate::policy(AssetSite::class, AssetSitePolicy::class);
        Gate::policy(AssetWarehouse::class, AssetWarehousePolicy::class);
        Gate::policy(CustodyDocument::class, CustodyDocumentPolicy::class);

        if (! Package::isPluginInstalled(static::$name)) {
            return;
        }

        Employee::observe(EmployeeObserver::class);
    }
}
