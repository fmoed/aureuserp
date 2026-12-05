<?php

namespace Webkul\Asset\Policies;

use Illuminate\Auth\Access\HandlesAuthorization;
use Webkul\Asset\Models\AssetCustody;
use Webkul\Asset\Policies\Concerns\ChecksAssetScopedAccess;
use Webkul\Security\Models\User;

class AssetCustodyPolicy
{
    use ChecksAssetScopedAccess, HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        return $user->can('view_any_asset_asset::custody') || $user->can('view_any_asset_asset');
    }

    public function view(User $user, AssetCustody $custody): bool
    {
        if (! $user->can('view_asset_asset::custody') && ! $user->can('view_asset_asset')) {
            return false;
        }

        return $this->hasCustodyScopeAccess($user, $custody);
    }

    public function manage(User $user, AssetCustody $custody): bool
    {
        $canManage = $user->can('create_asset_custody::document')
            || $user->can('update_asset_custody::document')
            || $user->can('update_asset_asset');

        if (! $canManage) {
            return false;
        }

        return $this->hasCustodyScopeAccess($user, $custody);
    }

    public function writeOff(User $user, AssetCustody $custody): bool
    {
        $canWriteOff = $user->can('delete_asset_custody::document') || $user->can('delete_asset_asset');

        if (! $canWriteOff || ! $this->hasCustodyScopeAccess($user, $custody)) {
            return false;
        }

        $unitCost = (float) ($custody->asset?->unit_cost ?? $custody->asset?->cost ?? 0);
        $totalCost = round($unitCost * (float) $custody->quantity, 4);

        return AssetPolicy::passesTerminationGovernance($user, $totalCost);
    }

    protected function hasCustodyScopeAccess(User $user, AssetCustody $custody): bool
    {
        return $this->hasScopedUserAccess($user, fn (): array => [
            $custody->employee?->user_id,
            $custody->site?->defaultCustodian?->user_id,
            $custody->asset?->creator_id,
            $custody->asset?->warehouse?->custodian?->user_id,
        ]);
    }
}
