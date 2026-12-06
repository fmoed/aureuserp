<?php

namespace Webkul\Asset\Policies;

use Illuminate\Auth\Access\HandlesAuthorization;
use Webkul\Asset\Enums\CustodyDocumentStatus;
use Webkul\Asset\Enums\CustodyDocumentType;
use Webkul\Asset\Models\CustodyDocument;
use Webkul\Asset\Policies\Concerns\ChecksAssetScopedAccess;
use Webkul\Security\Models\User;

class CustodyDocumentPolicy
{
    use ChecksAssetScopedAccess, HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        return $user->can('view_any_asset_custody::document') || $user->can('view_any_asset_asset');
    }

    public function view(User $user, CustodyDocument $document): bool
    {
        if (! $user->can('view_asset_custody::document') && ! $user->can('view_asset_asset')) {
            return false;
        }

        return $this->hasDocumentScopeAccess($user, $document);
    }

    public function create(User $user): bool
    {
        return $user->can('create_asset_custody::document') || $user->can('update_asset_asset');
    }

    public function update(User $user, CustodyDocument $document): bool
    {
        if ($document->status !== CustodyDocumentStatus::Draft) {
            return false;
        }

        $canUpdate = $user->can('update_asset_custody::document') || $user->can('update_asset_asset');

        if (! $canUpdate) {
            return false;
        }

        return $this->hasDocumentScopeAccess($user, $document);
    }

    public function confirm(User $user, CustodyDocument $document): bool
    {
        if ($document->status !== CustodyDocumentStatus::Draft) {
            return false;
        }

        if ($document->type === CustodyDocumentType::WriteOff) {
            $canWriteOff = $user->can('delete_asset_custody::document') || $user->can('delete_asset_asset');

            if (! $canWriteOff || ! $this->hasDocumentScopeAccess($user, $document)) {
                return false;
            }

            $totalCost = (float) $document->lines->sum(
                fn ($line): float => round((float) ($line->unit_cost ?? 0) * (float) $line->quantity, 4)
            );

            return AssetPolicy::passesTerminationGovernance($user, $totalCost);
        }

        $canConfirm = $user->can('update_asset_custody::document')
            || $user->can('create_asset_custody::document')
            || $user->can('update_asset_asset');

        return $canConfirm && $this->hasDocumentScopeAccess($user, $document);
    }

    public function delete(User $user, CustodyDocument $document): bool
    {
        if ($document->status !== CustodyDocumentStatus::Draft) {
            return false;
        }

        $canDelete = $user->can('delete_asset_custody::document') || $user->can('delete_asset_asset');

        return $canDelete && $this->hasDocumentScopeAccess($user, $document);
    }

    public function deleteAny(User $user): bool
    {
        return $user->can('delete_any_asset_custody::document') || $user->can('delete_any_asset_asset');
    }

    protected function hasDocumentScopeAccess(User $user, CustodyDocument $document): bool
    {
        return $this->hasScopedUserAccess($user, fn (): array => [
            $document->creator_id,
            $document->confirmed_by_user_id,
            $document->fromEmployee?->user_id,
            $document->toEmployee?->user_id,
            $document->fromSite?->defaultCustodian?->user_id,
            $document->toSite?->defaultCustodian?->user_id,
            $document->fromWarehouse?->custodian?->user_id,
            $document->toWarehouse?->custodian?->user_id,
        ]);
    }
}
