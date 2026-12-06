<?php

namespace Webkul\Asset\Filament\Resources\CustodyDocumentResource\Schemas;

use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Webkul\Asset\Filament\Resources\AssetResource;
use Webkul\Asset\Models\Asset;
use Webkul\Asset\Models\CustodyDocument;
use Webkul\Asset\Models\CustodyDocumentLine;

class CustodyDocumentInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Group::make()
                    ->schema([
                        Section::make(__('assets::filament/resources/custody-document.form.sections.general'))
                            ->schema([
                                TextEntry::make('number')
                                    ->label(__('assets::filament/resources/custody-document.table.columns.number'))
                                    ->weight(FontWeight::Bold)
                                    ->copyable(),

                                TextEntry::make('type')
                                    ->label(__('assets::filament/resources/custody-document.form.fields.type'))
                                    ->badge(),

                                TextEntry::make('status')
                                    ->label(__('assets::filament/resources/custody-document.table.columns.status'))
                                    ->badge(),

                                TextEntry::make('occurred_at')
                                    ->label(__('assets::filament/resources/custody-document.table.columns.occurred-at'))
                                    ->dateTime(),

                                TextEntry::make('from_display')
                                    ->label(__('assets::filament/resources/custody-document.infolist.entries.from')),

                                TextEntry::make('to_display')
                                    ->label(__('assets::filament/resources/custody-document.infolist.entries.to')),

                                TextEntry::make('expected_return_at')
                                    ->label(__('assets::filament/resources/custody-document.infolist.entries.expected-return-at'))
                                    ->date()
                                    ->placeholder('—'),

                                TextEntry::make('note')
                                    ->label(__('assets::filament/resources/custody-document.form.fields.note'))
                                    ->placeholder('—')
                                    ->columnSpanFull(),
                            ])
                            ->columns(2),

                        Section::make(__('assets::filament/resources/custody-document.form.sections.lines'))
                            ->schema([
                                RepeatableEntry::make('lines')
                                    ->hiddenLabel()
                                    ->schema([
                                        TextEntry::make('asset.asset_tag')
                                            ->label(__('assets::filament/resources/asset.table.columns.asset-tag'))
                                            ->weight(FontWeight::Bold)
                                            ->url(fn (CustodyDocumentLine $line): ?string => $line->asset_id
                                                ? AssetResource::getUrl('view', ['record' => $line->asset_id])
                                                : null),

                                        TextEntry::make('product.name')
                                            ->label(__('assets::filament/resources/asset.table.columns.product')),

                                        TextEntry::make('asset.serial_no')
                                            ->label(__('assets::filament/resources/asset.table.columns.serial-no'))
                                            ->placeholder('—'),

                                        TextEntry::make('asset.secondary_serial_no')
                                            ->label(__('assets::filament/resources/asset.form.sections.general.fields.secondary-serial-no'))
                                            ->placeholder('—'),

                                        TextEntry::make('quantity')
                                            ->label(__('assets::filament/resources/asset-custody.table.columns.quantity'))
                                            ->formatStateUsing(fn ($state): string => Asset::formatQuantity($state)),

                                        TextEntry::make('condition_after')
                                            ->label(__('assets::filament/resources/asset.table.columns.condition'))
                                            ->badge(),
                                    ])
                                    ->columns(6),
                            ]),

                        Section::make(__('assets::filament/resources/asset-movement.infolist.sections.attachments'))
                            ->visible(fn (CustodyDocument $record): bool => ! empty($record->attachments))
                            ->schema([
                                ViewEntry::make('attachments')
                                    ->hiddenLabel()
                                    ->view('assets::filament.infolists.components.private-attachments', ['attachmentType' => 'document'])
                                    ->columnSpanFull(),
                            ]),
                    ])
                    ->columnSpan(['lg' => 2]),

                Group::make()
                    ->schema([
                        Section::make(__('assets::filament/resources/asset.infolist.sections.audit.title'))
                            ->schema([
                                TextEntry::make('company.name')
                                    ->label(__('assets::filament/resources/asset.form.sections.settings.fields.company')),

                                TextEntry::make('creator.name')
                                    ->label(__('assets::filament/resources/asset.infolist.sections.acquisition.entries.creator'))
                                    ->placeholder('—'),

                                TextEntry::make('confirmedBy.name')
                                    ->label(__('assets::filament/resources/custody-document.infolist.entries.confirmed-by'))
                                    ->placeholder('—'),

                                TextEntry::make('confirmed_at')
                                    ->label(__('assets::filament/resources/custody-document.infolist.entries.confirmed-at'))
                                    ->dateTime()
                                    ->placeholder('—'),
                            ]),
                    ])
                    ->columnSpan(['lg' => 1]),
            ])
            ->columns(3);
    }
}
