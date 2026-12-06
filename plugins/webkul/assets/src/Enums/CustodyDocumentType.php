<?php

namespace Webkul\Asset\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasIcon;
use Filament\Support\Contracts\HasLabel;

enum CustodyDocumentType: string implements HasColor, HasIcon, HasLabel
{
    case Issue = 'issue';

    case Return = 'return';

    case Transfer = 'transfer';

    case WriteOff = 'write_off';

    public function getLabel(): string
    {
        return match ($this) {
            self::Issue    => __('assets::enums/custody-document-type.issue'),
            self::Return   => __('assets::enums/custody-document-type.return'),
            self::Transfer => __('assets::enums/custody-document-type.transfer'),
            self::WriteOff => __('assets::enums/custody-document-type.write-off'),
        };
    }

    public function getColor(): string|array|null
    {
        return match ($this) {
            self::Issue    => 'warning',
            self::Return   => 'success',
            self::Transfer => 'info',
            self::WriteOff => 'danger',
        };
    }

    public function getIcon(): ?string
    {
        return match ($this) {
            self::Issue    => 'heroicon-m-arrow-right-circle',
            self::Return   => 'heroicon-m-arrow-uturn-left',
            self::Transfer => 'heroicon-m-arrows-right-left',
            self::WriteOff => 'heroicon-m-trash',
        };
    }
}
