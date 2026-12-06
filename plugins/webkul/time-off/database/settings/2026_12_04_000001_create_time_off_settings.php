<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('time_off.email_notifications_enabled', true);
        $this->migrator->add('time_off.notify_approver_on_request', true);
        $this->migrator->add('time_off.notify_employee_on_decision', true);
    }

    public function down(): void
    {
        $this->migrator->deleteIfExists('time_off.email_notifications_enabled');
        $this->migrator->deleteIfExists('time_off.notify_approver_on_request');
        $this->migrator->deleteIfExists('time_off.notify_employee_on_decision');
    }
};
