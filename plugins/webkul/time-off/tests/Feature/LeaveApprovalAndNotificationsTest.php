<?php

require_once __DIR__.'/../../../support/tests/Helpers/TestBootstrapHelper.php';
require_once __DIR__.'/../../../support/tests/Helpers/SecurityHelper.php';

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Webkul\Employee\Models\Employee;
use Webkul\Security\Models\User;
use Webkul\Support\Models\Company;
use Webkul\TimeOff\Database\Factories\LeaveTypeFactory;
use Webkul\TimeOff\Enums\LeaveValidationType;
use Webkul\TimeOff\Enums\State;
use Webkul\TimeOff\Models\Leave;
use Webkul\TimeOff\Models\LeaveType;
use Webkul\TimeOff\Notifications\LeaveDecisionNotification;
use Webkul\TimeOff\Notifications\LeaveRequestSubmittedNotification;
use Webkul\TimeOff\Settings\TimeOffSettings;
use Webkul\TimeOff\Traits\TimeOffHelper;

beforeEach(function () {
    TestBootstrapHelper::ensurePluginInstalled('time-off');
    auth()->login(User::factory()->create());
});

function approvalLeave(LeaveValidationType $validation, User $manager, User $officer): Leave
{
    if (! $manager->employee()->exists()) {
        Employee::factory()->create(['user_id' => $manager->id]);
    }

    if (! $officer->employee()->exists()) {
        Employee::factory()->create(['user_id' => $officer->id]);
    }
    $requester = User::factory()->create();
    $employee = Employee::factory()->create([
        'user_id'          => $requester->id,
        'leave_manager_id' => $manager->id,
    ]);
    $type = LeaveTypeFactory::new()->create([
        'company_id'            => $employee->company_id,
        'leave_validation_type' => $validation->value,
    ]);
    $type->notifiedTimeOffOfficers()->sync([$officer->id]);

    return Leave::create([
        'employee_id'       => $employee->id,
        'holiday_status_id' => $type->id,
        'state'             => State::CONFIRM,
        'request_date_from' => '2026-11-01',
        'request_date_to'   => '2026-11-01',
        'number_of_days'    => 1,
    ]);
}

it('records approving employees for manager and HR validation', function () {
    $manager = User::factory()->create();
    $officer = User::factory()->create();

    $managerLeave = approvalLeave(LeaveValidationType::MANAGER, $manager, $officer);
    $managerLeave->approve($manager);
    $managerLeave->refresh();

    expect($managerLeave->state)->toBe(State::VALIDATE_TWO)
        ->and($managerLeave->first_approver_id)->toBe($manager->employee->id)
        ->and($managerLeave->firstApprover)->toBeInstanceOf(Employee::class);

    $hrLeave = approvalLeave(LeaveValidationType::HR, $manager, $officer);
    $hrLeave->approve($officer);
    $hrLeave->refresh();

    expect($hrLeave->state)->toBe(State::VALIDATE_TWO)
        ->and($hrLeave->second_approver_id)->toBe($officer->employee->id)
        ->and($hrLeave->secondApprover)->toBeInstanceOf(Employee::class);
});

it('allows an HR administrator without an employee or leave-type assignment to approve', function () {
    $admin = SecurityHelper::authenticateWithPermissions(['update_time_off_time::off']);
    $employee = Employee::factory()->create(['user_id' => User::factory()->create()->id]);
    $type = LeaveTypeFactory::new()->create([
        'company_id'            => $employee->company_id,
        'leave_validation_type' => LeaveValidationType::HR->value,
    ]);
    $leave = Leave::create([
        'employee_id'       => $employee->id,
        'holiday_status_id' => $type->id,
        'state'             => State::CONFIRM,
        'request_date_from' => '2026-11-01',
        'request_date_to'   => '2026-11-01',
        'number_of_days'    => 1,
    ]);
    $type->delete();

    expect($admin->employee()->exists())->toBeFalse()
        ->and(DB::table('time_off_user_leave_types')->where('user_id', $admin->id)->exists())->toBeFalse();

    $leave->approve($admin);

    expect($leave->refresh()->state)->toBe(State::VALIDATE_TWO)
        ->and($leave->second_approver_id)->toBeNull();
});

it('uses the configured two-stage validation and records approving employees', function () {
    $manager = User::factory()->create();
    $officer = User::factory()->create();
    $leave = approvalLeave(LeaveValidationType::BOTH, $manager, $officer);

    $leave->approve($manager);
    $leave->refresh();

    expect($leave->state)->toBe(State::VALIDATE_ONE)
        ->and($leave->first_approver_id)->toBe($manager->employee->id);

    $leave->approve($officer);
    $leave->refresh();

    expect($leave->state)->toBe(State::VALIDATE_TWO)
        ->and($leave->second_approver_id)->toBe($officer->employee->id);
});

it('rejects unauthorized approvers and auto-validates no-validation leave types', function () {
    $manager = User::factory()->create();
    $officer = User::factory()->create();
    $leave = approvalLeave(LeaveValidationType::MANAGER, $manager, $officer);

    expect(fn () => $leave->approve($officer))->toThrow(AuthorizationException::class);

    $company = Company::factory()->create();
    $type = LeaveTypeFactory::new()->create([
        'company_id'            => $company->id,
        'leave_validation_type' => LeaveValidationType::NO_VALIDATION->value,
    ]);
    $automatic = Leave::create([
        'employee_id'       => Employee::factory()->create(['user_id' => User::factory()->create()->id])->id,
        'holiday_status_id' => $type->id,
        'state'             => State::CONFIRM,
        'request_date_from' => '2026-11-01',
        'request_date_to'   => '2026-11-01',
        'number_of_days'    => 1,
    ]);

    expect($automatic->state)->toBe(State::VALIDATE_TWO);
});

it('queues database-only request notifications when email is disabled', function () {
    $settings = app(TimeOffSettings::class);
    $settings->email_notifications_enabled = false;
    $settings->save();

    $manager = User::factory()->create();
    $officer = User::factory()->create();

    Notification::fake();
    DB::partialMock()
        ->shouldReceive('afterCommit')
        ->once()
        ->andReturnUsing(fn (Closure $callback) => $callback());

    approvalLeave(LeaveValidationType::MANAGER, $manager, $officer);

    Notification::assertSentTo($manager, LeaveRequestSubmittedNotification::class, function (LeaveRequestSubmittedNotification $notification, array $channels): bool {
        return $notification instanceof ShouldQueue && $channels === ['database'];
    });
});

it('does not notify approvers when request notifications are disabled', function () {
    $settings = app(TimeOffSettings::class);
    $settings->notify_approver_on_request = false;
    $settings->save();

    Notification::fake();

    $manager = User::factory()->create();
    $officer = User::factory()->create();
    approvalLeave(LeaveValidationType::MANAGER, $manager, $officer);

    Notification::assertNothingSent();
});

it('includes the company identity in leave mail', function () {
    $company = Company::factory()->create(['name' => 'Aureus Co.']);
    $employee = Employee::factory()->create([
        'company_id' => $company->id,
        'user_id'    => User::factory()->create()->id,
    ]);
    $type = LeaveTypeFactory::new()->create(['company_id' => $company->id]);
    $leave = Leave::create([
        'employee_id'       => $employee->id,
        'holiday_status_id' => $type->id,
        'state'             => State::VALIDATE_TWO,
        'request_date_from' => '2026-11-01',
        'request_date_to'   => '2026-11-01',
        'number_of_days'    => 1,
    ]);

    $mail = (new LeaveDecisionNotification($leave))->toMail(User::factory()->create());
    $html = (string) $mail->render();

    expect($mail->markdown)->toBe('time-off::mail.leave')
        ->and($mail->viewData['companyName'])->toBe('Aureus Co.')
        ->and($mail->viewData)->toHaveKey('companyLogo')
        ->and($html)->toContain('Aureus Co.');
});

it('keeps a selected inactive leave type available without listing inactive types for new requests', function () {
    $company = Company::factory()->create();
    $employee = Employee::factory()->create(['company_id' => $company->id]);
    $active = LeaveTypeFactory::new()->create(['company_id' => $company->id, 'is_active' => true]);
    $inactive = LeaveTypeFactory::new()->create(['company_id' => $company->id, 'is_active' => false]);
    $helper = new class
    {
        use TimeOffHelper;

        public function leaveTypeOptions(Builder $query, ?int $employeeId, ?int $selectedLeaveTypeId): Builder
        {
            return $this->leaveTypeOptionsQuery($query, $employeeId, $selectedLeaveTypeId);
        }
    };

    $newRequestTypes = $helper->leaveTypeOptions(LeaveType::query(), $employee->id, null)->pluck('id');
    $existingRequestTypes = $helper->leaveTypeOptions(LeaveType::query(), $employee->id, $inactive->id)->pluck('id');

    expect($newRequestTypes)->toContain($active->id)->not->toContain($inactive->id)
        ->and($existingRequestTypes)->toContain($active->id, $inactive->id);
});
