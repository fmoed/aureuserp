<?php

namespace Webkul\Asset\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasIcon;
use Filament\Support\Contracts\HasLabel;

enum CustodyDocumentStatus: string implements HasColor, HasIcon, HasLabel
{
    case Draft = 'draft';

    case Confirmed = 'confirmed';

    case Cancelled = 'cancelled';

    public function getLabel(): string
    {
        return match ($this) {
            self::Draft     => __('assets::enums/custody-document-status.draft'),
            self::Confirmed => __('assets::enums/custody-document-status.confirmed'),
            self::Cancelled => __('assets::enums/custody-document-status.cancelled'),
        };
    }

    public function getColor(): string|array|null
    {
        return match ($this) {
            self::Draft     => 'gray',
            self::Confirmed => 'success',
            self::Cancelled => 'danger',
        };
    }

    public function getIcon(): ?string
    {
        return match ($this) {
            self::Draft     => 'heroicon-m-pencil-square',
            self::Confirmed => 'heroicon-m-check-badge',
            self::Cancelled => 'heroicon-m-x-circle',
        };
    }
}
