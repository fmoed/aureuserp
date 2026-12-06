<?php

namespace Webkul\TimeOff\Models;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Webkul\Chatter\Traits\HasChatter;
use Webkul\Chatter\Traits\HasLogActivity;
use Webkul\Employee\Models\Department;
use Webkul\Employee\Models\Employee;
use Webkul\Field\Traits\HasCustomFields;
use Webkul\Security\Models\User;
use Webkul\Support\Models\Calendar;
use Webkul\Support\Models\Company;
use Webkul\Support\Traits\BelongsToCompany;
use Webkul\TimeOff\Enums\LeaveValidationType;
use Webkul\TimeOff\Enums\RequestDateFromPeriod;
use Webkul\TimeOff\Enums\State;
use Webkul\TimeOff\Notifications\LeaveDecisionNotification;
use Webkul\TimeOff\Notifications\LeaveRequestSubmittedNotification;
use Webkul\TimeOff\Settings\TimeOffSettings;

class Leave extends Model
{
    use BelongsToCompany;
    use HasChatter, HasCustomFields, HasFactory, HasLogActivity;

    public const ACTIVITY_PLAN_PLUGIN = 'time-off';

    protected $table = 'time_off_leaves';

    public function getModelTitle(): string
    {
        return __('time-off::models/leave.title');
    }

    protected $fillable = [
        'user_id',
        'manager_id',
        'holiday_status_id',
        'employee_id',
        'employee_company_id',
        'company_id',
        'department_id',
        'calendar_id',
        'meeting_id',
        'first_approver_id',
        'second_approver_id',
        'creator_id',
        'private_name',
        'attachment',
        'state',
        'duration_display',
        'request_date_from_period',
        'request_date_from',
        'request_date_to',
        'notes',
        'request_unit_half',
        'request_unit_hours',
        'date_from',
        'date_to',
        'number_of_days',
        'number_of_hours',
        'request_hour_from',
        'request_hour_to',
    ];

    public function getLogAttributeLabels(): array
    {
        return [
            'user.name'                => __('time-off::models/leave.log-attributes.user'),
            'manger.name'              => __('time-off::models/leave.log-attributes.manager'),
            'holidayStatus.name'       => __('time-off::models/leave.log-attributes.holiday_status'),
            'employee.name'            => __('time-off::models/leave.log-attributes.employee'),
            'employeeCompany.name'     => __('time-off::models/leave.log-attributes.employee_company'),
            'department.name'          => __('time-off::models/leave.log-attributes.department'),
            'calendar.name'            => __('time-off::models/leave.log-attributes.calendar'),
            'firstApprover.name'       => __('time-off::models/leave.log-attributes.first_approver'),
            'lastApprover.name'        => __('time-off::models/leave.log-attributes.last_approver'),
            'private_name'             => __('time-off::models/leave.log-attributes.description'),
            'state'                    => __('time-off::models/leave.log-attributes.state'),
            'duration_display'         => __('time-off::models/leave.log-attributes.duration_display'),
            'request_date_from_period' => __('time-off::models/leave.log-attributes.request_date_from_period'),
            'request_date_from'        => __('time-off::models/leave.log-attributes.request_date_from'),
            'request_date_to'          => __('time-off::models/leave.log-attributes.request_date_to'),
            'notes'                    => __('time-off::models/leave.log-attributes.notes'),
            'request_unit_half'        => __('time-off::models/leave.log-attributes.request_unit_half'),
            'request_unit_hours'       => __('time-off::models/leave.log-attributes.request_unit_hours'),
            'date_from'                => __('time-off::models/leave.log-attributes.date_from'),
            'date_to'                  => __('time-off::models/leave.log-attributes.date_to'),
            'number_of_days'           => __('time-off::models/leave.log-attributes.number_of_days'),
            'number_of_hours'          => __('time-off::models/leave.log-attributes.number_of_hours'),
            'request_hour_from'        => __('time-off::models/leave.log-attributes.request_hour_from'),
            'request_hour_to'          => __('time-off::models/leave.log-attributes.request_hour_to'),
        ];
    }

    protected $casts = [
        'state'                    => State::class,
        'request_date_from_period' => RequestDateFromPeriod::class,
        'request_date_from'        => 'date',
        'date_from'                => 'date',
        'request_unit_half'        => 'boolean',
        'number_of_hours'          => 'decimal:4',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function manager(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'manager_id');
    }

    public function holidayStatus(): BelongsTo
    {
        return $this->belongsTo(LeaveType::class, 'holiday_status_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'employee_id');
    }

    public function employeeCompany(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'employee_company_id');
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'department_id');
    }

    public function calendar(): BelongsTo
    {
        return $this->belongsTo(Calendar::class, 'calendar_id');
    }

    public function firstApprover(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'first_approver_id');
    }

    public function secondApprover(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'second_approver_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creator_id');
    }

    protected static function boot()
    {
        parent::boot();

        static::creating(function (self $leave): void {
            $leave->creator_id ??= Auth::id();
            $leave->company_id ??= current_company_id();

            if ($leave->holidayStatus?->leave_validation_type === LeaveValidationType::NO_VALIDATION) {
                $leave->state = State::VALIDATE_TWO;
            }
        });

        static::created(function (self $leave): void {
            if ($leave->state === State::CONFIRM && TimeOffSettings::notifyApproverOnRequest()) {
                DB::afterCommit(fn () => $leave->notifyApprover());
            }

            if ($leave->state === State::VALIDATE_TWO && TimeOffSettings::notifyEmployeeOnDecision()) {
                $leave->notifyDecisionOrNextApprover();
            }
        });
    }

    public function leaveApproverUserId(): ?int
    {
        return $this->employee?->leave_manager_id ?? $this->employee?->parent?->user_id;
    }

    public function canApprove(User $user): bool
    {
        $type = $this->holidayStatus?->leave_validation_type ?? LeaveValidationType::HR;

        return match ($type) {
            LeaveValidationType::MANAGER => $this->state === State::CONFIRM && $this->leaveApproverUserId() === $user->getKey(),
            LeaveValidationType::HR      => $this->state === State::CONFIRM && $this->isLeaveOfficer($user),
            LeaveValidationType::BOTH    => ($this->state === State::CONFIRM && $this->leaveApproverUserId() === $user->getKey())
                || ($this->state === State::VALIDATE_ONE && $this->isLeaveOfficer($user)),
            default => false,
        };
    }

    public function approve(User $user): self
    {
        return DB::transaction(function () use ($user): self {
            $leave = static::query()->with(['employee.parent', 'holidayStatus.notifiedTimeOffOfficers'])->lockForUpdate()->findOrFail($this->getKey());

            if (! $leave->canApprove($user)) {
                throw new AuthorizationException;
            }

            $type = $leave->holidayStatus?->leave_validation_type ?? LeaveValidationType::HR;
            $approverId = $leave->approverEmployeeId($user);
            $attributes = match ($type) {
                LeaveValidationType::BOTH => $leave->state === State::CONFIRM
                    ? ['state' => State::VALIDATE_ONE, 'first_approver_id' => $approverId]
                    : ['state' => State::VALIDATE_TWO, 'second_approver_id' => $approverId],
                LeaveValidationType::MANAGER => ['state' => State::VALIDATE_TWO, 'first_approver_id' => $approverId],
                LeaveValidationType::HR      => ['state' => State::VALIDATE_TWO, 'second_approver_id' => $approverId],
                default                      => ['state' => State::VALIDATE_TWO],
            };

            $leave->update($attributes);
            $leave->notifyDecisionOrNextApprover();

            return $leave;
        });
    }

    public function refuse(User $user): self
    {
        return DB::transaction(function () use ($user): self {
            $leave = static::query()->with(['employee.parent', 'holidayStatus.notifiedTimeOffOfficers'])->lockForUpdate()->findOrFail($this->getKey());

            if (! $leave->canApprove($user)) {
                throw new AuthorizationException;
            }

            $leave->update(['state' => State::REFUSE]);
            $leave->notifyDecisionOrNextApprover();

            return $leave;
        });
    }

    private function approverEmployeeId(User $user): ?int
    {
        return $user->employee()->value('id');
    }

    private function isLeaveOfficer(User $user): bool
    {
        if (
            $user->can('update_time_off_time::off')
            || $user->can('update_time_off_leave')
            || $user->hasRole(array_filter([
                config('filament-shield.super_admin.name'),
                'super_admin',
            ]))
        ) {
            return true;
        }

        $leaveType = $this->holidayStatus;

        if (! $leaveType) {
            return false;
        }

        if ($leaveType->relationLoaded('notifiedTimeOffOfficers')) {
            return $leaveType->notifiedTimeOffOfficers->contains($user);
        }

        return $leaveType->notifiedTimeOffOfficers()->whereKey($user->getKey())->exists();
    }

    private function notifyApprover(): void
    {
        $this->loadMissing(['employee.parent', 'holidayStatus.notifiedTimeOffOfficers']);
        $recipients = $this->holidayStatus?->leave_validation_type === LeaveValidationType::HR
            ? $this->holidayStatus->notifiedTimeOffOfficers
            : collect([$this->leaveApproverUserId()])->filter()->map(fn (int $id) => User::find($id));

        $recipients->filter()->each(fn (User $user) => $user->notify(new LeaveRequestSubmittedNotification($this)));
    }

    private function notifyDecisionOrNextApprover(): void
    {
        DB::afterCommit(function (): void {
            $this->refresh()->loadMissing(['employee', 'holidayStatus.notifiedTimeOffOfficers']);

            if ($this->state === State::VALIDATE_ONE && TimeOffSettings::notifyApproverOnRequest()) {
                $this->holidayStatus->notifiedTimeOffOfficers->each(fn (User $user) => $user->notify(new LeaveRequestSubmittedNotification($this)));
            }

            if (in_array($this->state, [State::VALIDATE_TWO, State::REFUSE], true) && TimeOffSettings::notifyEmployeeOnDecision()) {
                $this->employee?->user?->notify(new LeaveDecisionNotification($this));
            }
        });
    }
}
