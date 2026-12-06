<?php

require_once __DIR__.'/../../../support/tests/Helpers/TestBootstrapHelper.php';
require_once __DIR__.'/../../../support/tests/Helpers/SecurityHelper.php';

use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Livewire\Livewire;
use Webkul\Employee\Models\Employee;
use Webkul\Security\Models\User;
use Webkul\Support\Models\Calendar;
use Webkul\Support\Models\CalendarAttendance;
use Webkul\Support\Models\CalendarLeave;
use Webkul\TimeOff\Database\Factories\LeaveTypeFactory;
use Webkul\TimeOff\Enums\State;
use Webkul\TimeOff\Filament\Clusters\Management\Resources\TimeOffResource\Pages\CreateTimeOff;
use Webkul\TimeOff\Filament\Widgets\CalendarWidget;
use Webkul\TimeOff\Models\Leave;
use Webkul\TimeOff\Services\LeaveDurationCalculator;

beforeEach(function () {
    TestBootstrapHelper::ensurePluginInstalled('time-off');
    auth()->login(User::factory()->create());
});

function leaveCalendar(Employee $employee): Calendar
{
    $calendar = Calendar::factory()->create(['company_id' => $employee->company_id, 'is_active' => true]);

    foreach (['sunday', 'monday', 'tuesday', 'wednesday', 'thursday'] as $day) {
        CalendarAttendance::create(['calendar_id' => $calendar->id, 'name' => $day, 'day_of_week' => $day, 'day_period' => 'morning', 'hour_from' => '09:00', 'hour_to' => '17:00']);
    }

    $employee->update(['calendar_id' => $calendar->id]);

    return $calendar;
}

it('calculates Sunday through Thursday calendars and public holidays', function () {
    $employee = Employee::factory()->create(['user_id' => User::factory()]);
    $calendar = leaveCalendar($employee);
    $type = LeaveTypeFactory::new()->create(['company_id' => $employee->company_id, 'include_public_holidays_in_duration' => false]);
    $calculator = app(LeaveDurationCalculator::class);

    expect($calculator->calculate(Carbon::parse('2026-11-01'), Carbon::parse('2026-11-01'), $employee, $type))->toBe(1)
        ->and($calculator->calculate(Carbon::parse('2026-11-01'), Carbon::parse('2026-11-05'), $employee, $type))->toBe(5)
        ->and($calculator->calculate(Carbon::parse('2026-11-06'), Carbon::parse('2026-11-07'), $employee, $type))->toBe(0);

    CalendarLeave::create(['calendar_id' => $calendar->id, 'time_type' => 'leave', 'name' => 'Holiday', 'date_from' => '2026-11-03', 'date_to' => '2026-11-03']);

    expect($calculator->calculate(Carbon::parse('2026-11-01'), Carbon::parse('2026-11-05'), $employee, $type))->toBe(4);

    $start = Carbon::parse('2026-11-01 12:30:00');
    $end = Carbon::parse('2026-11-05 18:45:00');
    $calculator->calculate($start, $end, $employee, $type);

    expect($start->toDateTimeString())->toBe('2026-11-01 12:30:00')
        ->and($end->toDateTimeString())->toBe('2026-11-05 18:45:00');

    $type->update(['include_public_holidays_in_duration' => true]);

    expect($calculator->calculate(Carbon::parse('2026-11-01'), Carbon::parse('2026-11-05'), $employee, $type))->toBe(5);
});

it('falls back from unusable employee calendars to a working company calendar', function () {
    $employee = Employee::factory()->create(['user_id' => User::factory()]);
    $fallback = leaveCalendar($employee);
    $calculator = app(LeaveDurationCalculator::class);
    $invalidCalendars = [
        Calendar::factory()->create(['company_id' => $employee->company_id, 'is_active' => true]),
        Calendar::factory()->create(['company_id' => $employee->company_id, 'is_active' => false]),
        Calendar::factory()->create(['company_id' => $employee->company_id, 'is_active' => true]),
    ];

    foreach (array_slice($invalidCalendars, 1) as $calendar) {
        CalendarAttendance::create([
            'calendar_id' => $calendar->id,
            'name'        => 'Monday',
            'day_of_week' => 'monday',
            'day_period'  => 'morning',
            'hour_from'   => '09:00',
            'hour_to'     => '17:00',
        ]);
    }

    $invalidCalendars[2]->delete();

    foreach ($invalidCalendars as $calendar) {
        $employee->update(['calendar_id' => $calendar->id]);
        $employee->unsetRelation('calendar');

        expect($calculator->calendarFor($employee)?->id)->toBe($fallback->id);
    }
});

it('dry-runs, writes, and idempotently repeats duration recalculation', function () {
    $employee = Employee::factory()->create(['user_id' => User::factory()]);
    $calendar = leaveCalendar($employee);
    $type = LeaveTypeFactory::new()->create(['company_id' => $employee->company_id, 'include_public_holidays_in_duration' => false]);
    CalendarLeave::create(['calendar_id' => $calendar->id, 'time_type' => 'leave', 'name' => 'Holiday', 'date_from' => '2026-11-03', 'date_to' => '2026-11-03']);
    $leave = Leave::create([
        'employee_id'       => $employee->id,
        'holiday_status_id' => $type->id,
        'request_date_from' => '2026-11-01',
        'request_date_to'   => '2026-11-05',
        'number_of_days'    => 99,
        'duration_display'  => '99 working days',
    ]);

    Artisan::call('time-off:recalculate-durations', ['--dry-run' => true]);

    expect(Artisan::output())->toContain("#{$leave->id}:")->toContain('-> 4')
        ->and($leave->refresh()->number_of_days)->toEqual(99);

    Artisan::call('time-off:recalculate-durations');

    expect($leave->refresh()->number_of_days)->toEqual(4)
        ->and($leave->duration_display)->toBe('4 working days');

    Artisan::call('time-off:recalculate-durations');

    expect(Artisan::output())->toContain('0 leave duration(s) recalculated.');

    $fallbackDates = Leave::create([
        'employee_id'        => $employee->id,
        'holiday_status_id'  => $type->id,
        'date_from'          => '2026-11-01',
        'date_to'            => '2026-11-05',
        'number_of_days'     => 99,
        'duration_display'   => '99 working days',
    ]);
    $undated = Leave::create([
        'employee_id'        => $employee->id,
        'holiday_status_id'  => $type->id,
        'number_of_days'     => 99,
        'duration_display'   => '99 working days',
    ]);

    Artisan::call('time-off:recalculate-durations');

    expect($fallbackDates->refresh()->number_of_days)->toEqual(4)
        ->and($undated->refresh()->number_of_days)->toEqual(99);
});

it('renders CreateTimeOff and updates duration display without recursion', function () {
    SecurityHelper::authenticateWithPermissions(['view_any_time_off_time::off', 'create_time_off_time::off']);
    auth()->shouldUse('web');

    $employee = Employee::factory()->create(['user_id' => User::factory()]);
    leaveCalendar($employee);
    $type = LeaveTypeFactory::new()->create(['company_id' => $employee->company_id]);

    Livewire::test(CreateTimeOff::class)
        ->assertOk()
        ->assertSee(__('time-off::filament/widgets/calendar-widget.form.fields.please-select-dates'))
        ->set('data.employee_id', $employee->id)
        ->set('data.holiday_status_id', $type->id)
        ->set('data.request_date_from', '2026-11-01')
        ->set('data.request_date_to', '2026-11-05')
        ->assertSee('5 working days')
        ->set('data.request_unit_half', true)
        ->assertSee('0.5 day');
});

it('fetches CalendarWidget leave events using calendar workdays', function () {
    $user = User::factory()->create();
    auth()->login($user);

    $employee = Employee::factory()->create(['user_id' => $user->id]);
    leaveCalendar($employee);
    $type = LeaveTypeFactory::new()->create(['company_id' => $employee->company_id]);

    $leave = Leave::create([
        'user_id'           => $user->id,
        'employee_id'       => $employee->id,
        'holiday_status_id' => $type->id,
        'state'             => State::CONFIRM,
        'request_date_from' => '2026-11-01',
        'request_date_to'   => '2026-11-05',
        'number_of_days'    => 5,
    ]);

    $events = app(CalendarWidget::class)->fetchEvents([
        'start' => '2026-11-01',
        'end'   => '2026-11-30',
    ]);

    expect($events)->toHaveCount(1)
        ->and($events[0]['id'])->toBe($leave->id)
        ->and($events[0]['extendedProps']['business_days'])->toBe(5)
        ->and($events[0]['extendedProps']['weekend_days'])->toBe(0);
});
