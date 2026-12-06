<?php

require_once __DIR__.'/../../../support/tests/Helpers/TestBootstrapHelper.php';
require_once __DIR__.'/../../../support/tests/Helpers/SecurityHelper.php';

use Webkul\Employee\Models\Employee;
use Webkul\Security\Enums\PermissionType;
use Webkul\Security\Models\Team;
use Webkul\Security\Models\User;
use Webkul\TimeOff\Database\Factories\LeaveTypeFactory;
use Webkul\TimeOff\Enums\State;
use Webkul\TimeOff\Models\Leave;
use Webkul\TimeOff\Policies\LeavePolicy;

beforeEach(function () {
    TestBootstrapHelper::ensurePluginInstalled('time-off');
});

function createPolicyUser(PermissionType $scope, array $permissions = ['update_time_off_time::off', 'delete_time_off_time::off']): User
{
    $user = SecurityHelper::authenticateWithPermissions($permissions);

    $user->forceFill([
        'resource_permission' => $scope,
    ])->saveQuietly();

    return $user;
}

function createLeaveForPolicyTest(?User $leaveUser, ?User $employeeUser, int $companyId): Leave
{
    $employee = $employeeUser
        ? ($employeeUser->employee()->first() ?? Employee::factory()->create([
            'user_id'    => $employeeUser->id,
            'company_id' => $companyId,
        ]))
        : Employee::factory()->create([
            'user_id'    => null,
            'company_id' => $companyId,
        ]);

    $type = LeaveTypeFactory::new()->create([
        'company_id' => $companyId,
    ]);

    return Leave::create([
        'user_id'           => $leaveUser?->id,
        'employee_id'       => $employee->id,
        'company_id'        => $companyId,
        'holiday_status_id' => $type->id,
        'state'             => State::CONFIRM,
        'request_date_from' => '2026-11-01',
        'request_date_to'   => '2026-11-01',
        'number_of_days'    => 1,
    ]);
}

it('resolves group permissions using the owner user instead of employee without crashing', function () {
    $actor = createPolicyUser(PermissionType::GROUP);
    $companyId = $actor->default_company_id;

    $teammate = User::factory()->create(['default_company_id' => $companyId]);
    $outsider = User::factory()->create(['default_company_id' => $companyId]);

    $team = Team::create(['name' => 'Support Team', 'creator_id' => $actor->id]);
    $team->users()->sync([$actor->id, $teammate->id]);
    $actor->unsetRelation('teams');

    $ownLeave = createLeaveForPolicyTest($actor, $actor, $companyId);
    $teammateLeave = createLeaveForPolicyTest($teammate, $teammate, $companyId);
    $legacyTeammateLeave = createLeaveForPolicyTest(null, $teammate, $companyId);
    $outsiderLeave = createLeaveForPolicyTest($outsider, $outsider, $companyId);
    $unlinkedEmployeeLeave = createLeaveForPolicyTest(null, null, $companyId);

    $policy = new LeavePolicy;

    expect($policy->update($actor, $ownLeave))->toBeTrue()
        ->and($policy->delete($actor, $ownLeave))->toBeTrue()
        ->and($policy->update($actor, $teammateLeave))->toBeTrue()
        ->and($policy->delete($actor, $teammateLeave))->toBeTrue()
        ->and($policy->update($actor, $legacyTeammateLeave))->toBeTrue()
        ->and($policy->delete($actor, $legacyTeammateLeave))->toBeTrue()
        ->and($policy->update($actor, $outsiderLeave))->toBeFalse()
        ->and($policy->delete($actor, $outsiderLeave))->toBeFalse()
        ->and($policy->update($actor, $unlinkedEmployeeLeave))->toBeFalse()
        ->and($policy->delete($actor, $unlinkedEmployeeLeave))->toBeFalse();
});

it('resolves individual permissions using user ownership including legacy null user_id leaves', function () {
    $actor = createPolicyUser(PermissionType::INDIVIDUAL);
    $companyId = $actor->default_company_id;

    $otherUser = User::factory()->create(['default_company_id' => $companyId]);

    $ownLeave = createLeaveForPolicyTest($actor, $actor, $companyId);
    $legacyOwnLeave = createLeaveForPolicyTest(null, $actor, $companyId);
    $otherLeave = createLeaveForPolicyTest($otherUser, $otherUser, $companyId);

    $policy = new LeavePolicy;

    expect($policy->update($actor, $ownLeave))->toBeTrue()
        ->and($policy->delete($actor, $ownLeave))->toBeTrue()
        ->and($policy->update($actor, $legacyOwnLeave))->toBeTrue()
        ->and($policy->delete($actor, $legacyOwnLeave))->toBeTrue()
        ->and($policy->update($actor, $otherLeave))->toBeFalse()
        ->and($policy->delete($actor, $otherLeave))->toBeFalse();
});

it('allows global permission users to update and delete leaves even when user relations are null', function () {
    $actor = createPolicyUser(PermissionType::GLOBAL);
    $unlinkedLeave = createLeaveForPolicyTest(null, null, $actor->default_company_id);

    $policy = new LeavePolicy;

    expect($policy->update($actor, $unlinkedLeave))->toBeTrue()
        ->and($policy->delete($actor, $unlinkedLeave))->toBeTrue();
});

it('denies users lacking update or delete permissions regardless of scope', function () {
    $actor = createPolicyUser(PermissionType::GLOBAL, []);
    $ownLeave = createLeaveForPolicyTest($actor, $actor, $actor->default_company_id);

    $policy = new LeavePolicy;

    expect($policy->update($actor, $ownLeave))->toBeFalse()
        ->and($policy->delete($actor, $ownLeave))->toBeFalse();
});
