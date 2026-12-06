<?php

namespace Webkul\Asset\Filament\Resources\CustodyDocumentResource\Pages;

use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;
use Webkul\Asset\Filament\Resources\CustodyDocumentResource;
use Webkul\Asset\Filament\Resources\CustodyDocumentResource\Actions\ConfirmCustodyDocumentAction;
use Webkul\Asset\Filament\Resources\CustodyDocumentResource\Actions\PrintCustodyDocumentAction;
use Webkul\Support\Filament\Concerns\HandlesCrossCompanyException;

class EditCustodyDocument extends EditRecord
{
    use HandlesCrossCompanyException;

    protected static string $resource = CustodyDocumentResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ConfirmCustodyDocumentAction::make(),
            PrintCustodyDocumentAction::make(),
            ViewAction::make(),
            DeleteAction::make(),
        ];
    }
}
