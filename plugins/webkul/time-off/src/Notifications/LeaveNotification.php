<?php

namespace Webkul\TimeOff\Notifications;

use Filament\Actions\Action;
use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Webkul\Security\Models\User;
use Webkul\Support\Models\Company;
use Webkul\Support\Models\Scopes\CompanyScope;
use Webkul\TimeOff\Filament\Clusters\Management\Resources\TimeOffResource;
use Webkul\TimeOff\Models\Leave;
use Webkul\TimeOff\Settings\TimeOffSettings;

abstract class LeaveNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public Leave $leave) {}

    public function via(object $notifiable): array
    {
        $channels = ['database'];

        if (TimeOffSettings::emailNotificationsEnabled() && filled($notifiable->routeNotificationFor('mail', $this) ?? $notifiable->email ?? null)) {
            $channels[] = 'mail';
        }

        return $channels;
    }

    public function toDatabase(object $notifiable): array
    {
        $notification = FilamentNotification::make()
            ->title($this->title())
            ->body($this->body())
            ->icon($this->icon())
            ->iconColor($this->color());

        if ($url = $this->url()) {
            $notification->actions([
                Action::make('view_leave')
                    ->label(__('time-off::notifications.action'))
                    ->url($url)
                    ->markAsRead(),
            ]);
        }

        return $notification->getDatabaseMessage();
    }

    public function toMail(object $notifiable): MailMessage
    {
        $company = $this->resolveCompanyContext($notifiable);

        $mail = (new MailMessage)
            ->subject($this->title())
            ->markdown('time-off::mail.leave', [
                'greeting'    => __('time-off::notifications.greeting', ['name' => $notifiable->name]),
                'body'        => $this->body(),
                'actionText'  => __('time-off::notifications.action'),
                'actionUrl'   => $this->url(),
                'companyName' => $company['name'],
                'companyLogo' => $company['logo'],
                'headerUrl'   => config('app.url') ?: $this->url(),
            ]);

        if (filled(config('mail.from.address'))) {
            $mail->from((string) config('mail.from.address'), $company['name']);
        }

        if (filled($company['email'])) {
            $mail->replyTo($company['email'], $company['name']);
        }

        return $mail;
    }

    abstract protected function title(): string;

    abstract protected function body(): string;

    abstract protected function icon(): string;

    abstract protected function color(): string;

    /**
     * @return array{name: string, logo: ?string, email: ?string}
     */
    private function resolveCompanyContext(object $notifiable): array
    {
        $company = $notifiable instanceof User
            ? $notifiable->employee()
                ->withoutGlobalScope(CompanyScope::class)
                ->with('company.partner')
                ->first()
                ?->company
            : null;

        $company ??= $this->leave->employee?->company;
        $company ??= Company::query()
            ->withoutGlobalScope(CompanyScope::class)
            ->with('partner')
            ->first();

        $logo = $company?->logo ?: $company?->partner?->avatar;

        return [
            'name'  => $company?->name ?: (string) config('app.name'),
            'logo'  => filled($logo) ? $this->resolveLogoUrl($logo) : null,
            'email' => $company?->email,
        ];
    }

    private function resolveLogoUrl(string $logo): ?string
    {
        if (str_starts_with($logo, 'http://') || str_starts_with($logo, 'https://')) {
            return $logo;
        }

        $logo = ltrim($logo, '/');
        $configured = (string) config('filesystems.default', 'public');
        $disk = Storage::disk($configured === 'local' ? 'public' : $configured);

        if (! $disk->exists($logo)) {
            return null;
        }

        $url = $disk->url($logo);

        if (! str_starts_with($url, 'http://') && ! str_starts_with($url, 'https://')) {
            $url = url($url);
        }

        return preg_replace('#(?<!:)/{2,}#', '/', $url) ?? $url;
    }

    protected function url(): ?string
    {
        if (Route::has(TimeOffResource::getRouteBaseName().'.view')) {
            return TimeOffResource::getUrl('view', ['record' => $this->leave]);
        }

        return null;
    }
}
