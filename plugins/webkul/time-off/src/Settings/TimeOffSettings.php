<?php

namespace Webkul\TimeOff\Settings;

use Spatie\LaravelSettings\Settings;
use Throwable;

class TimeOffSettings extends Settings
{
    public bool $email_notifications_enabled = true;

    public bool $notify_approver_on_request = true;

    public bool $notify_employee_on_decision = true;

    public static function group(): string
    {
        return 'time_off';
    }

    public static function emailNotificationsEnabled(): bool
    {
        return (bool) static::value('email_notifications_enabled', true);
    }

    public static function notifyApproverOnRequest(): bool
    {
        return (bool) static::value('notify_approver_on_request', true);
    }

    public static function notifyEmployeeOnDecision(): bool
    {
        return (bool) static::value('notify_employee_on_decision', true);
    }

    private static function value(string $property, mixed $default): mixed
    {
        try {
            $value = app(self::class)->{$property};
        } catch (Throwable) {
            return $default;
        }

        return $value ?? $default;
    }
}
