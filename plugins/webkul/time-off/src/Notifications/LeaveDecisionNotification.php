<?php

namespace Webkul\TimeOff\Notifications;

use Illuminate\Support\Facades\Route;
use Webkul\TimeOff\Filament\Clusters\MyTime\Resources\MyTimeOffResource;

class LeaveDecisionNotification extends LeaveNotification
{
    protected function title(): string
    {
        return __('time-off::notifications.decision.title');
    }

    protected function body(): string
    {
        return __('time-off::notifications.decision.body', ['state' => $this->leave->state->getLabel()]);
    }

    protected function icon(): string
    {
        return $this->leave->state->value === 'refuse' ? 'heroicon-o-x-circle' : 'heroicon-o-check-circle';
    }

    protected function color(): string
    {
        return $this->leave->state->value === 'refuse' ? 'danger' : 'success';
    }

    protected function url(): ?string
    {
        if (Route::has(MyTimeOffResource::getRouteBaseName().'.view')) {
            return MyTimeOffResource::getUrl('view', ['record' => $this->leave]);
        }

        return parent::url();
    }
}
