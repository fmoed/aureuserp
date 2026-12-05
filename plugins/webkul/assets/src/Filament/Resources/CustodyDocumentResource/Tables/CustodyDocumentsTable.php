<?php

namespace Webkul\Asset\Filament\Resources\CustodyDocumentResource\Tables;

use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Webkul\Asset\Enums\CustodyDocumentStatus;
use Webkul\Asset\Enums\CustodyDocumentType;
use Webkul\Asset\Filament\Resources\CustodyDocumentResource;
use Webkul\Asset\Filament\Resources\CustodyDocumentResource\Actions\ConfirmCustodyDocumentAction;
use Webkul\Asset\Filament\Resources\CustodyDocumentResource\Actions\PrintCustodyDocumentAction;
use Webkul\Asset\Models\CustodyDocument;
use Webkul\Asset\Services\CustodyDocumentService;

class CustodyDocumentsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->defaultPaginationPageOption(25)
            ->paginationPageOptions([10, 25, 50, 100])
            ->columns([
                TextColumn::make('number')
                    ->label(__('assets::filament/resources/custody-document.table.columns.number'))
                    ->searchable()
                    ->sortable()
                    ->weight('bold')
                    ->copyable(),

                TextColumn::make('type')
                    ->label(__('assets::filament/resources/custody-document.form.fields.type'))
                    ->badge()
                    ->sortable(),

                TextColumn::make('status')
                    ->label(__('assets::filament/resources/custody-document.table.columns.status'))
                    ->badge()
                    ->sortable(),

                TextColumn::make('from_display')
                    ->label(__('assets::filament/resources/custody-document.infolist.entries.from'))
                    ->wrap(),

                TextColumn::make('to_display')
                    ->label(__('assets::filament/resources/custody-document.infolist.entries.to'))
                    ->wrap(),

                TextColumn::make('lines_count')
                    ->label(__('assets::filament/resources/custody-document.table.columns.lines-count'))
                    ->sortable(),

                TextColumn::make('occurred_at')
                    ->label(__('assets::filament/resources/custody-document.table.columns.occurred-at'))
                    ->dateTime()
                    ->sortable(),

                TextColumn::make('confirmedBy.name')
                    ->label(__('assets::filament/resources/custody-document.infolist.entries.confirmed-by'))
                    ->placeholder('—')
                    ->toggleable(),
            ])
            ->filters([
                SelectFilter::make('type')
                    ->label(__('assets::filament/resources/custody-document.form.fields.type'))
                    ->options(CustodyDocumentType::class)
                    ->multiple(),

                SelectFilter::make('status')
                    ->label(__('assets::filament/resources/custody-document.table.columns.status'))
                    ->options(CustodyDocumentStatus::class)
                    ->multiple(),

                SelectFilter::make('employee_id')
                    ->label(__('assets::filament/resources/asset-movement.table.filters.employee'))
                    ->relationship('toEmployee', 'name')
                    ->searchable()
                    ->query(function (Builder $query, array $data): Builder {
                        $employeeId = $data['value'] ?? null;

                        if (blank($employeeId)) {
                            return $query;
                        }

                        return $query->where(fn (Builder $employeeQuery) => $employeeQuery
                            ->where('to_employee_id', $employeeId)
                            ->orWhere('from_employee_id', $employeeId));
                    }),

                Filter::make('occurred_at')
                    ->schema([
                        DatePicker::make('from')
                            ->label(__('assets::filament/resources/asset-movement.table.filters.date-from'))
                            ->native(false),
                        DatePicker::make('until')
                            ->label(__('assets::filament/resources/asset-movement.table.filters.date-until'))
                            ->native(false),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['from'] ?? null, fn (Builder $dateQuery, $date) => $dateQuery->where('occurred_at', '>=', Carbon::parse($date)->startOfDay()))
                        ->when($data['until'] ?? null, fn (Builder $dateQuery, $date) => $dateQuery->where('occurred_at', '<=', Carbon::parse($date)->endOfDay()))),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make()
                    ->visible(fn (CustodyDocument $record): bool => $record->isDraft() && (bool) auth()->user()?->can('update', $record)),
                ConfirmCustodyDocumentAction::make(),
                PrintCustodyDocumentAction::make(),
                ActionGroup::make([
                    Action::make('duplicate')
                        ->label(__('assets::filament/resources/custody-document.actions.duplicate.label'))
                        ->icon('heroicon-o-document-duplicate')
                        ->visible(fn (CustodyDocument $record): bool => $record->type === CustodyDocumentType::Issue && CustodyDocumentResource::canCreate())
                        ->url(fn (CustodyDocument $record): string => CustodyDocumentResource::getUrl('create', ['duplicate_from' => $record->getKey()])),
                    Action::make('cancelDraft')
                        ->label(__('assets::filament/resources/custody-document.actions.cancel.label'))
                        ->icon('heroicon-o-x-circle')
                        ->color('danger')
                        ->requiresConfirmation()
                        ->visible(fn (CustodyDocument $record): bool => $record->isDraft() && (bool) auth()->user()?->can('update', $record))
                        ->action(function (CustodyDocument $record, Action $action): void {
                            try {
                                app(CustodyDocumentService::class)->cancel($record);
                            } catch (ValidationException $e) {
                                Notification::make()
                                    ->danger()
                                    ->title(collect($e->errors())->flatten()->first())
                                    ->send();

                                $action->halt();
                            }
                        }),
                    DeleteAction::make()
                        ->visible(fn (CustodyDocument $record): bool => $record->isDraft() && (bool) auth()->user()?->can('delete', $record)),
                ]),
            ]);
    }
}
