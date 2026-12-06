<?php

namespace Webkul\TimeOff\Notifications;

class LeaveRequestSubmittedNotification extends LeaveNotification
{
    protected function title(): string
    {
        return __('time-off::notifications.request.title');
    }

    protected function body(): string
    {
        return __('time-off::notifications.request.body', ['employee' => $this->leave->employee?->name]);
    }

    protected function icon(): string
    {
        return 'heroicon-o-calendar-days';
    }

    protected function color(): string
    {
        return 'warning';
    }
}
