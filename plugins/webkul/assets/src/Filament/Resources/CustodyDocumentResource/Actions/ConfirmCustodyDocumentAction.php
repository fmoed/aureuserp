<?php

namespace Webkul\Asset\Filament\Resources\CustodyDocumentResource\Actions;

use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Validation\ValidationException;
use Webkul\Asset\Enums\CustodyDocumentStatus;
use Webkul\Asset\Models\CustodyDocument;
use Webkul\Asset\Services\CustodyDocumentService;

class ConfirmCustodyDocumentAction
{
    public static function make(?string $name = 'confirm'): Action
    {
        return Action::make($name)
            ->label(__('assets::filament/resources/custody-document.actions.confirm.label'))
            ->icon('heroicon-o-check-badge')
            ->color('success')
            ->requiresConfirmation()
            ->modalHeading(__('assets::filament/resources/custody-document.actions.confirm.modal-heading'))
            ->modalDescription(__('assets::filament/resources/custody-document.actions.confirm.modal-description'))
            ->visible(fn (CustodyDocument $record): bool => $record->status === CustodyDocumentStatus::Draft
                && (bool) auth()->user()?->can('confirm', $record))
            ->authorize(fn (CustodyDocument $record): bool => (bool) auth()->user()?->can('confirm', $record))
            ->action(function (CustodyDocument $record, Action $action): void {
                try {
                    app(CustodyDocumentService::class)->confirm($record);
                } catch (ValidationException $e) {
                    Notification::make()
                        ->danger()
                        ->title(collect($e->errors())->flatten()->first())
                        ->send();

                    $action->halt();

                    return;
                }

                Notification::make()
                    ->success()
                    ->title(__('assets::filament/resources/custody-document.actions.confirm.notification.title'))
                    ->body(__('assets::filament/resources/custody-document.actions.confirm.notification.body'))
                    ->send();
            });
    }
}
