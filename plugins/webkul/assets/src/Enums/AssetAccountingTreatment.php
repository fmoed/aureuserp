<?php

namespace Webkul\Asset\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasDescription;
use Filament\Support\Contracts\HasIcon;
use Filament\Support\Contracts\HasLabel;

enum AssetAccountingTreatment: string implements HasColor, HasDescription, HasIcon, HasLabel
{
    case Capitalized = 'capitalized';

    case Expensed = 'expensed';

    public function getLabel(): string
    {
        return match ($this) {
            self::Capitalized => __('assets::enums/asset-accounting-treatment.capitalized'),
            self::Expensed    => __('assets::enums/asset-accounting-treatment.expensed'),
        };
    }

    public function getDescription(): string
    {
        return match ($this) {
            self::Capitalized => __('assets::enums/asset-accounting-treatment.capitalized-description'),
            self::Expensed    => __('assets::enums/asset-accounting-treatment.expensed-description'),
        };
    }

    public function getColor(): string|array|null
    {
        return match ($this) {
            self::Capitalized => 'success',
            self::Expensed    => 'gray',
        };
    }

    public function getIcon(): ?string
    {
        return match ($this) {
            self::Capitalized => 'heroicon-m-building-library',
            self::Expensed    => 'heroicon-m-receipt-percent',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            self::Capitalized->value => self::Capitalized->getLabel(),
            self::Expensed->value    => self::Expensed->getLabel(),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function descriptions(): array
    {
        return [
            self::Capitalized->value => self::Capitalized->getDescription(),
            self::Expensed->value    => self::Expensed->getDescription(),
        ];
    }
}
