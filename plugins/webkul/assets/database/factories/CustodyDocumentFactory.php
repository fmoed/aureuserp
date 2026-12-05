<?php

namespace Webkul\Asset\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Webkul\Asset\Enums\CustodyDocumentStatus;
use Webkul\Asset\Enums\CustodyDocumentType;
use Webkul\Asset\Models\CustodyDocument;
use Webkul\Security\Models\User;
use Webkul\Support\Database\Factories\Concerns\HasCompanyDefault;

/**
 * @extends Factory<CustodyDocument>
 */
class CustodyDocumentFactory extends Factory
{
    use HasCompanyDefault;

    protected $model = CustodyDocument::class;

    public function definition(): array
    {
        return [
            'number'               => fake()->unique()->bothify('CUS-#####'),
            'type'                 => CustodyDocumentType::Issue,
            'status'               => CustodyDocumentStatus::Draft,
            'write_off_reason'     => null,
            'source'               => 'manual',
            'from_warehouse_id'    => null,
            'from_employee_id'     => null,
            'from_site_id'         => null,
            'to_warehouse_id'      => null,
            'to_employee_id'       => null,
            'to_site_id'           => null,
            'occurred_at'          => now(),
            'expected_return_at'   => null,
            'confirmed_by_user_id' => null,
            'confirmed_at'         => null,
            'creator_id'           => User::query()->value('id') ?? User::factory(),
            'note'                 => null,
            'attachments'          => null,
        ];
    }
}
