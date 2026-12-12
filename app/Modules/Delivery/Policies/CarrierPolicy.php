<?php

namespace App\Modules\Delivery\Policies;

use App\Models\User;
use App\Modules\Shared\Policies\BaseDocumentPolicy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/** Carriers: a plain master of the company (`carrier.*`). One that a shipment names is switched off, never deleted. */
class CarrierPolicy extends BaseDocumentPolicy
{
    protected function form(): string
    {
        return 'carrier';
    }

    public function delete(User $user, Model $model): bool
    {
        return parent::delete($user, $model) && DB::table('shipments')->where('carrier_id', $model->getKey())->doesntExist();
    }
}
