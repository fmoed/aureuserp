<?php

namespace Webkul\Asset\Filament\Resources\AssetResource\Pages;

use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Webkul\Asset\Filament\Resources\AssetResource;
use Webkul\Asset\Services\AssetCustodyService;
use Webkul\Support\Filament\Concerns\HandlesCrossCompanyException;

class CreateAsset extends CreateRecord
{
    use HandlesCrossCompanyException;

    protected static string $resource = AssetResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        return app(AssetCustodyService::class)->register($data);
    }

    protected function getCreatedNotification(): ?Notification
    {
        return Notification::make()
            ->success()
            ->title(__('assets::filament/resources/asset.pages.create.notification.title'))
            ->body(__('assets::filament/resources/asset.pages.create.notification.body'));
    }
}
