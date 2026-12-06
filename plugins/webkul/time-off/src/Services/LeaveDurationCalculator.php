<?php

namespace Webkul\TimeOff\Services;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Webkul\Employee\Models\Employee;
use Webkul\Support\Models\Calendar;
use Webkul\Support\Models\CalendarLeave;
use Webkul\Support\Models\Scopes\CompanyScope;
use Webkul\TimeOff\Models\LeaveType;

class LeaveDurationCalculator
{
    public function calculate(Carbon $start, Carbon $end, ?Employee $employee, ?LeaveType $leaveType): int
    {
        $calendar = $this->calendarFor($employee);

        if (! $calendar) {
            return $this->weekdays($start, $end);
        }

        $workdays = $this->workdaysFor($calendar);

        if ($workdays === []) {
            return 0;
        }

        $holidays = $leaveType?->include_public_holidays_in_duration
            ? []
            : $this->holidaysFor($calendar, $employee, $start, $end);

        $days = 0;
        $current = $start->copy()->startOfDay();

        while ($current->lte($end)) {
            if (in_array($current->dayOfWeek, $workdays, true) && ! in_array($current->toDateString(), $holidays, true)) {
                $days++;
            }

            $current->addDay();
        }

        return $days;
    }

    public function calendarFor(?Employee $employee): ?Calendar
    {
        if ($employee?->calendar_id) {
            $calendar = $employee->calendar;

            if (
                $calendar?->is_active
                && $calendar->attendance()
                    ->whereNull('display_type')
                    ->where('day_period', '!=', 'lunch')
                    ->whereNull('resource_id')
                    ->exists()
            ) {
                return $calendar;
            }
        }

        $companyId = $employee?->company_id;

        foreach ([$companyId, null] as $candidateCompanyId) {
            $calendar = Calendar::withoutGlobalScope(CompanyScope::class)
                ->where('is_active', true)
                ->where('company_id', $candidateCompanyId)
                ->whereHas('attendance', fn (Builder $query) => $query
                    ->whereNull('display_type')
                    ->where('day_period', '!=', 'lunch')
                    ->whereNull('resource_id'))
                ->first();

            if ($calendar) {
                return $calendar;
            }
        }

        return null;
    }

    /** @return list<int> */
    public function workdaysFor(?Calendar $calendar): array
    {
        if (! $calendar) {
            return [];
        }

        return $calendar->attendance()
            ->whereNull('display_type')
            ->where('day_period', '!=', 'lunch')
            ->whereNull('resource_id')
            ->pluck('day_of_week')
            ->map(fn (string $day): int => Carbon::parse("next {$day}")->dayOfWeek)
            ->unique()
            ->values()
            ->all();
    }

    /** @return list<string> */
    private function holidaysFor(Calendar $calendar, ?Employee $employee, Carbon $start, Carbon $end): array
    {
        return CalendarLeave::withoutGlobalScope(CompanyScope::class)
            ->where('time_type', 'leave')
            ->whereNull('resource_id')
            ->where(function (Builder $query) use ($calendar, $employee): void {
                $query->where('calendar_id', $calendar->getKey())
                    ->orWhere(function (Builder $query) use ($employee): void {
                        $query->whereNull('calendar_id')
                            ->where(function (Builder $query) use ($employee): void {
                                $query->where('company_id', $employee?->company_id)->orWhereNull('company_id');
                            });
                    });
            })
            ->where('date_from', '<=', $end->copy()->endOfDay())
            ->where('date_to', '>=', $start->copy()->startOfDay())
            ->get(['date_from', 'date_to'])
            ->flatMap(function (CalendarLeave $holiday): array {
                $days = [];
                $date = Carbon::parse($holiday->date_from)->startOfDay();
                $end = Carbon::parse($holiday->date_to)->startOfDay();

                while ($date->lte($end)) {
                    $days[] = $date->toDateString();
                    $date->addDay();
                }

                return $days;
            })
            ->unique()
            ->values()
            ->all();
    }

    private function weekdays(Carbon $start, Carbon $end): int
    {
        $days = 0;
        $current = $start->copy();

        while ($current->lte($end)) {
            if (! $current->isWeekend()) {
                $days++;
            }

            $current->addDay();
        }

        return $days;
    }
}
