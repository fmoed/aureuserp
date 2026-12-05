<?php

namespace Webkul\Asset\Filament\Clusters;

use BackedEnum;
use Filament\Clusters\Cluster;
use Webkul\Support\Enums\NavigationGroup;

class Custody extends Cluster
{
    protected static ?string $slug = 'assets/custodies';

    protected static ?int $navigationSort = 2;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-hand-raised';

    public static function getNavigationLabel(): string
    {
        return __('assets::filament/clusters/custody.navigation.title');
    }

    public static function getNavigationGroup(): string|\UnitEnum
    {
        return NavigationGroup::Assets;
    }
}
