<?php

namespace Webkul\Asset\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Webkul\Asset\Enums\AssetCondition;
use Webkul\Asset\Enums\AssetStatus;
use Webkul\Asset\Models\Asset;
use Webkul\Asset\Models\AssetCustody;
use Webkul\Employee\Models\Employee;
use Webkul\Security\Models\User;
use Webkul\Support\Database\Factories\Concerns\HasCompanyDefault;

/**
 * @extends Factory<AssetCustody>
 */
class AssetCustodyFactory extends Factory
{
    use HasCompanyDefault;

    protected $model = AssetCustody::class;

    public function definition(): array
    {
        return [
            'asset_id' => fn (array $attributes) => Asset::factory()->create([
                'company_id'         => $attributes['company_id'],
                'status'             => AssetStatus::Held,
                'warehouse_id'       => null,
                'available_quantity' => 0,
            ])->id,
            'product_id'  => null,
            'employee_id' => fn (array $attributes) => Employee::factory()->create([
                'company_id' => $attributes['company_id'],
                'user_id'    => User::factory(),
                'is_active'  => true,
            ])->id,
            'site_id'            => null,
            'condition'          => AssetCondition::New,
            'quantity'           => 1,
            'issued_at'          => now(),
            'expected_return_at' => null,
            'last_document_id'   => null,
            'note'               => null,
        ];
    }
}
