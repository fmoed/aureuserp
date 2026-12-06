<?php

namespace Webkul\TimeOff\Console\Commands;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Webkul\Support\Models\Scopes\CompanyScope;
use Webkul\TimeOff\Models\Leave;
use Webkul\TimeOff\Services\LeaveDurationCalculator;

class RecalculateLeaveDurationsCommand extends Command
{
    protected $signature = 'time-off:recalculate-durations {--dry-run}';

    protected $description = 'Recalculate leave durations from employee calendars';

    public function handle(LeaveDurationCalculator $calculator): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $changed = 0;

        Leave::withoutGlobalScope(CompanyScope::class)
            ->with(['employee.calendar', 'holidayStatus'])
            ->chunkById(100, function ($leaves) use ($calculator, $dryRun, &$changed): void {
                foreach ($leaves as $leave) {
                    if ($leave->request_unit_half || $leave->request_unit_hours) {
                        continue;
                    }

                    $rawStart = $leave->request_date_from ?? $leave->date_from;
                    if (! $rawStart) {
                        continue;
                    }
                    $rawEnd = $leave->request_date_to ?? $leave->date_to;
                    if (! $rawEnd) {
                        continue;
                    }
                    $start = Carbon::parse($rawStart);
                    $end = Carbon::parse($rawEnd);
                    $days = $calculator->calculate($start, $end, $leave->employee, $leave->holidayStatus);
                    $display = $days.' working day'.($days === 1 ? '' : 's');

                    if ((float) $leave->number_of_days === (float) $days && $leave->duration_display === $display) {
                        continue;
                    }

                    $changed++;
                    $this->line("#{$leave->getKey()}: {$leave->number_of_days} -> {$days}");

                    if (! $dryRun) {
                        $leave->update([
                            'number_of_days'   => $days,
                            'duration_display' => $display,
                        ]);
                    }
                }
            });

        $this->info("{$changed} leave duration(s) ".($dryRun ? 'would change.' : 'recalculated.'));

        return self::SUCCESS;
    }
}
