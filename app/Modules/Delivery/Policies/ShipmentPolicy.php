<?php

namespace App\Modules\Delivery\Policies;

use App\Models\User;
use App\Modules\Delivery\Models\Shipment;
use App\Modules\Delivery\Services\ShipmentAccess;
use App\Modules\Shared\Enums\PermissionAction;
use App\Modules\Shared\Policies\BaseDocumentPolicy;
use Illuminate\Database\Eloquent\Model;

/**
 * Shipments, at the branches the person works in, and only those ShipmentAccess lets them see. `shipment.create` books one of an invoice they may ship;
 * `shipment.edit` corrects a booked one, cancels it before it leaves and records its progress; our own delivery staff (`shipment.deliver`) record the progress of
 * the deliveries assigned to them. Nothing is deleted.
 */
class ShipmentPolicy extends BaseDocumentPolicy
{
    protected function form(): string
    {
        return 'shipment';
    }

    public function viewAny(User $user): bool
    {
        return $user->can('shipment.view') || $user->can('shipment.view_all');
    }

    public function view(User $user, Model $model): bool
    {
        return $model instanceof Shipment && $this->withinTenant($user, $model) && app(ShipmentAccess::class)->sees($user, $model);
    }

    public function update(User $user, Model $model): bool
    {
        return $model instanceof Shipment && $this->allows($user, PermissionAction::Edit) && $this->view($user, $model) && $model->isBooked();
    }

    public function cancel(User $user, Shipment $shipment): bool
    {
        return $this->update($user, $shipment);
    }

    /** Record a step of its journey: the office (`shipment.edit`), or the delivery person it is assigned to. */
    public function track(User $user, Shipment $shipment): bool
    {
        if ($shipment->isFinished() || ! $this->withinTenant($user, $shipment)) {
            return false;
        }

        return ($this->allows($user, PermissionAction::Edit) && $this->view($user, $shipment)) || app(ShipmentAccess::class)->delivers($user, $shipment);
    }

    public function delete(User $user, Model $model): bool
    {
        return false;
    }

    public function viewAudit(User $user, Shipment $shipment): bool
    {
        return $user->can('shipment.view_audit') && $this->view($user, $shipment);
    }
}
