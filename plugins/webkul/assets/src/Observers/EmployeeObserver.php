<?php

namespace Webkul\Asset\Observers;

use Illuminate\Validation\ValidationException;
use Webkul\Asset\Models\AssetCustody;
use Webkul\Asset\Models\AssetMovement;
use Webkul\Asset\Models\CustodyDocument;
use Webkul\Employee\Models\Employee;
use Webkul\PluginManager\Package;

class EmployeeObserver
{
    public function updating(Employee $employee): void
    {
        if (! Package::isPluginInstalled('assets')) {
            return;
        }

        if (! $employee->isDirty('is_active') || $employee->is_active) {
            return;
        }

        if (! $this->hasOpenCustody($employee)) {
            return;
        }

        throw ValidationException::withMessages([
            'is_active' => __('assets::observers/employee.deactivation-open-custody', ['employee' => $employee->name]),
        ]);
    }

    public function deleting(Employee $employee): void
    {
        if (! Package::isPluginInstalled('assets')) {
            return;
        }

        if ($this->hasOpenCustody($employee)) {
            throw ValidationException::withMessages([
                'employee_id' => __('assets::observers/employee.has-open-custody', ['employee' => $employee->name]),
            ]);
        }

        if (method_exists($employee, 'isForceDeleting') && $employee->isForceDeleting()) {
            $hasHistory = AssetMovement::withoutGlobalScopes()
                ->where(fn ($q) => $q->where('from_employee_id', $employee->id)->orWhere('to_employee_id', $employee->id))
                ->exists()
                || CustodyDocument::withoutGlobalScopes()
                    ->where(fn ($q) => $q->where('from_employee_id', $employee->id)->orWhere('to_employee_id', $employee->id))
                    ->exists();

            if ($hasHistory) {
                throw ValidationException::withMessages([
                    'employee_id' => __('assets::observers/employee.has-movement-history', ['employee' => $employee->name]),
                ]);
            }
        }
    }

    protected function hasOpenCustody(Employee $employee): bool
    {
        return AssetCustody::withoutGlobalScopes()
            ->where('employee_id', $employee->id)
            ->exists();
    }
}
