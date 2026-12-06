<?php

namespace Webkul\TimeOff\Filament\Clusters\Settings\Pages;

use BackedEnum;
use BezhanSalleh\FilamentShield\Traits\HasPageShield;
use Filament\Forms\Components\Toggle;
use Filament\Pages\SettingsPage;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Webkul\Support\Filament\Clusters\Settings;
use Webkul\TimeOff\Settings\TimeOffSettings;

class ManageTimeOff extends SettingsPage
{
    use HasPageShield;

    protected static ?string $cluster = Settings::class;

    protected static ?int $navigationSort = 5;

    protected static ?string $slug = 'time-off/manage-time-off';

    protected static string $settings = TimeOffSettings::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-calendar-days';

    protected static function getPagePermission(): ?string
    {
        return 'page_time_off_manage_time_off';
    }

    public static function getNavigationLabel(): string
    {
        return __('time-off::filament/clusters/settings/pages/manage-time-off.navigation-label');
    }

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return __('time-off::filament/clusters/settings/pages/manage-time-off.navigation-group');
    }

    public function getTitle(): string
    {
        return __('time-off::filament/clusters/settings/pages/manage-time-off.title');
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('time-off::filament/clusters/settings/pages/manage-time-off.notifications.title'))->schema([
                Toggle::make('email_notifications_enabled')->label(__('time-off::filament/clusters/settings/pages/manage-time-off.notifications.email-enabled'))->default(true),
                Toggle::make('notify_approver_on_request')->label(__('time-off::filament/clusters/settings/pages/manage-time-off.notifications.notify-approver'))->default(true),
                Toggle::make('notify_employee_on_decision')->label(__('time-off::filament/clusters/settings/pages/manage-time-off.notifications.notify-employee'))->default(true),
            ]),
        ]);
    }
}
