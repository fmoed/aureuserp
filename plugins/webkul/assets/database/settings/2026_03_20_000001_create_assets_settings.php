<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        $defaults = [
            'assets.tag_prefix'                              => 'AST-',
            'assets.auto_generate_tag'                       => true,
            'assets.tag_padding'                             => 5,
            'assets.default_condition'                       => 'new',
            'assets.require_serial_by_default'               => false,
            'assets.default_warehouse_id'                    => null,
            'assets.enable_site_assets'                      => true,
            'assets.require_site_on_custody'                 => false,
            'assets.default_custody_duration_days'           => null,
            'assets.require_expected_return_date'            => false,
            'assets.prevent_duplicate_product_custody'       => false,
            'assets.require_attachments_on_custody'          => false,
            'assets.custody_document_prefix'                 => 'CUS-',
            'assets.custody_document_padding'                => 5,
            'assets.custody_receipt_terms'                   => null,
            'assets.enable_consumables_batch_issue'          => true,
            'assets.auto_fill_consumable_employees_by_site'  => true,
            'assets.default_consumable_issue_quantity'       => 1,
            'assets.require_site_on_consumable_issue'        => false,
            'assets.require_attachments_on_consumable_issue' => false,
            'assets.require_attachments_on_damage'           => true,
            'assets.require_attachments_on_termination'      => false,
            'assets.restrict_termination_to_managers'        => false,
            'assets.termination_approval_cost_threshold'     => null,
            'assets.capitalization_threshold'                => null,
        ];

        foreach ($defaults as $key => $value) {
            if (! $this->migrator->exists($key)) {
                $this->migrator->add($key, $value);
            }
        }
    }

    public function down(): void
    {
        foreach ([
            'assets.tag_prefix',
            'assets.auto_generate_tag',
            'assets.tag_padding',
            'assets.default_condition',
            'assets.require_serial_by_default',
            'assets.default_warehouse_id',
            'assets.enable_site_assets',
            'assets.require_site_on_custody',
            'assets.default_custody_duration_days',
            'assets.require_expected_return_date',
            'assets.prevent_duplicate_product_custody',
            'assets.require_attachments_on_custody',
            'assets.custody_document_prefix',
            'assets.custody_document_padding',
            'assets.custody_receipt_terms',
            'assets.enable_consumables_batch_issue',
            'assets.auto_fill_consumable_employees_by_site',
            'assets.default_consumable_issue_quantity',
            'assets.require_site_on_consumable_issue',
            'assets.require_attachments_on_consumable_issue',
            'assets.require_attachments_on_damage',
            'assets.require_attachments_on_termination',
            'assets.restrict_termination_to_managers',
            'assets.termination_approval_cost_threshold',
            'assets.capitalization_threshold',
        ] as $key) {
            $this->migrator->deleteIfExists($key);
        }
    }
};
