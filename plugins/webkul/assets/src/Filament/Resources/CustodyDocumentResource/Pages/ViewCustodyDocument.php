<?php

namespace Webkul\Asset\Filament\Resources\CustodyDocumentResource\Pages;

use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Validation\ValidationException;
use Webkul\Asset\Enums\CustodyDocumentType;
use Webkul\Asset\Filament\Resources\AssetResource\Actions\Concerns\HasCustodyHolderFields;
use Webkul\Asset\Filament\Resources\CustodyDocumentResource;
use Webkul\Asset\Filament\Resources\CustodyDocumentResource\Actions\ConfirmCustodyDocumentAction;
use Webkul\Asset\Filament\Resources\CustodyDocumentResource\Actions\PrintCustodyDocumentAction;
use Webkul\Asset\Models\CustodyDocument;
use Webkul\Chatter\Filament\Actions\ChatterAction;

class ViewCustodyDocument extends ViewRecord
{
    use HasCustodyHolderFields;

    protected static string $resource = CustodyDocumentResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ConfirmCustodyDocumentAction::make(),
            PrintCustodyDocumentAction::make(),
            Action::make('duplicate')
                ->label(__('assets::filament/resources/custody-document.actions.duplicate.label'))
                ->icon('heroicon-o-document-duplicate')
                ->visible(fn (CustodyDocument $record): bool => $record->type === CustodyDocumentType::Issue && CustodyDocumentResource::canCreate())
                ->url(fn (CustodyDocument $record): string => CustodyDocumentResource::getUrl('create', ['duplicate_from' => $record->getKey()])),
            Action::make('uploadSignedAttachments')
                ->label(__('assets::filament/resources/custody-document.actions.upload-attachments.label'))
                ->icon('heroicon-o-paper-clip')
                ->color('gray')
                ->visible(fn (CustodyDocument $record): bool => $record->isConfirmed() && empty($record->attachments) && CustodyDocumentResource::canCreate())
                ->fillForm(fn (CustodyDocument $record): array => [
                    'note' => $record->note,
                ])
                ->schema([
                    static::attachmentUploadField('attachments', __('assets::filament/resources/custody-document.form.fields.attachments'))
                        ->required(),
                    Textarea::make('note')
                        ->label(__('assets::filament/resources/custody-document.form.fields.note'))
                        ->rows(3),
                ])
                ->action(function (CustodyDocument $record, array $data, Action $action): void {
                    try {
                        $record->update([
                            'attachments' => $data['attachments'] ?? null,
                            'note'        => $data['note'] ?? $record->note,
                        ]);

                        $record->addMessage([
                            'body' => __('assets::filament/resources/custody-document.actions.upload-attachments.saved'),
                            'type' => 'comment',
                        ]);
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
                        ->title(__('assets::filament/resources/custody-document.actions.upload-attachments.saved'))
                        ->send();
                }),
            EditAction::make()
                ->visible(fn (CustodyDocument $record): bool => $record->isDraft() && (bool) auth()->user()?->can('update', $record)),
            ChatterAction::make()
                ->resource(static::$resource),
            DeleteAction::make()
                ->visible(fn (CustodyDocument $record): bool => $record->isDraft() && (bool) auth()->user()?->can('delete', $record)),
        ];
    }
}
