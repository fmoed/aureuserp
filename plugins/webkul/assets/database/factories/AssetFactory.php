<?php

namespace Webkul\Asset\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Webkul\Asset\Enums\AssetCondition;
use Webkul\Asset\Enums\AssetStatus;
use Webkul\Asset\Models\Asset;
use Webkul\Asset\Models\AssetCustody;
use Webkul\Asset\Models\AssetProduct;
use Webkul\Asset\Models\AssetSite;
use Webkul\Asset\Models\AssetWarehouse;
use Webkul\Employee\Models\Employee;
use Webkul\Security\Models\User;
use Webkul\Support\Database\Factories\Concerns\HasCompanyDefault;

/**
 * @extends Factory<Asset>
 */
class AssetFactory extends Factory
{
    use HasCompanyDefault {
        configure as configureCompanyDefault;
    }

    protected $model = Asset::class;

    public function configure(): static
    {
        return $this->configureCompanyDefault()->afterMaking(function (Asset $asset): void {
            if (blank($asset->product_id)) {
                $asset->product_id = AssetProduct::withoutGlobalScopes()
                    ->where('company_id', $asset->company_id)
                    ->where('is_active', true)
                    ->value('id')
                    ?? AssetProduct::factory()->create(['company_id' => $asset->company_id])->id;
            }

            if ($asset->status === AssetStatus::Available && blank($asset->warehouse_id)) {
                $asset->warehouse_id = AssetWarehouse::withoutGlobalScopes()
                    ->where('company_id', $asset->company_id)
                    ->where('is_active', true)
                    ->value('id')
                    ?? AssetWarehouse::factory()->create(['company_id' => $asset->company_id])->id;
            }
        });
    }

    public function definition(): array
    {
        return [
            'product_id'          => null,
            'warehouse_id'        => null,
            'asset_tag'           => fake()->unique()->bothify('AST-#####'),
            'serial_no'           => fake()->unique()->bothify('SN-########'),
            'secondary_serial_no' => null,
            'status'              => AssetStatus::Available,
            'condition'           => AssetCondition::New,
            'initial_quantity'    => 1,
            'available_quantity'  => 1,
            'purchase_date'       => null,
            'warranty_until'      => null,
            'unit_cost'           => null,
            'cost'                => null,
            'note'                => null,
            'creator_id'          => User::query()->value('id') ?? User::factory(),
        ];
    }

    public function forProduct(AssetProduct $product): static
    {
        return $this->state(fn () => [
            'product_id' => $product->id,
        ]);
    }

    public function withoutSerial(): static
    {
        return $this->state(fn () => [
            'serial_no' => null,
        ]);
    }

    public function available(?AssetWarehouse $warehouse = null): static
    {
        return $this->state(fn (array $attributes) => [
            'status'             => AssetStatus::Available,
            'warehouse_id'       => $warehouse?->id ?? $attributes['warehouse_id'] ?? null,
            'available_quantity' => $attributes['initial_quantity'] ?? 1,
        ]);
    }

    public function heldByEmployee(?Employee $employee = null, ?AssetSite $site = null): static
    {
        return $this->state(fn () => [
            'status'             => AssetStatus::Held,
            'warehouse_id'       => null,
            'available_quantity' => 0,
        ])->afterCreating(function (Asset $asset) use ($employee, $site): void {
            $resolvedEmployee = $employee ?? Employee::factory()->create([
                'company_id' => $asset->company_id,
                'user_id'    => User::factory(),
                'is_active'  => true,
            ]);

            AssetCustody::query()->create([
                'company_id'  => $asset->company_id,
                'asset_id'    => $asset->id,
                'product_id'  => $asset->product_id,
                'employee_id' => $resolvedEmployee->id,
                'site_id'     => $site?->id,
                'condition'   => $asset->condition,
                'quantity'    => $asset->initial_quantity ?? 1,
                'issued_at'   => now(),
            ]);
        });
    }

    public function heldBySite(?AssetSite $site = null, ?Employee $employee = null): static
    {
        return $this->state(fn () => [
            'status'             => AssetStatus::Held,
            'warehouse_id'       => null,
            'available_quantity' => 0,
        ])->afterCreating(function (Asset $asset) use ($site, $employee): void {
            $resolvedSite = $site ?? ($employee
                ? AssetSite::factory()->custodyZone()->create(['company_id' => $asset->company_id])
                : AssetSite::factory()->assetLocation()->create(['company_id' => $asset->company_id]));

            AssetCustody::query()->create([
                'company_id'  => $asset->company_id,
                'asset_id'    => $asset->id,
                'product_id'  => $asset->product_id,
                'employee_id' => $employee?->id,
                'site_id'     => $resolvedSite->id,
                'condition'   => $asset->condition,
                'quantity'    => $asset->initial_quantity ?? 1,
                'issued_at'   => now(),
            ]);
        });
    }

    public function atSite(?AssetSite $site = null): static
    {
        return $this->heldBySite($site, null);
    }

    public function scrapped(): static
    {
        return $this->state(fn () => [
            'status'             => AssetStatus::Scrapped,
            'condition'          => AssetCondition::Damaged,
            'warehouse_id'       => null,
            'available_quantity' => 0,
        ]);
    }

    public function lost(): static
    {
        return $this->state(fn () => [
            'status'             => AssetStatus::Lost,
            'warehouse_id'       => null,
            'available_quantity' => 0,
        ]);
    }
}
