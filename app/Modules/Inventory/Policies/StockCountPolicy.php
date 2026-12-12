<?php

namespace App\Modules\Inventory\Policies;

use App\Models\User;
use App\Modules\Inventory\Models\StockCount;
use App\Modules\Shared\Policies\BaseDocumentPolicy;
use Illuminate\Database\Eloquent\Model;

/**
 * Stock counts: `stock_count.create` starts one, `stock_count.edit` counts (records, adds lines, recounts, finishes, cancels and sends it for approval),
 * `stock_count.approve` decides it — all at the branches the person works in. A pending or approved count is locked; none is deleted.
 */
class StockCountPolicy extends BaseDocumentPolicy
{
    protected function form(): string
    {
        return 'stock_count';
    }

    public function delete(User $user, Model $model): bool
    {
        return false;
    }

    public function viewAudit(User $user, StockCount $count): bool
    {
        return $user->can('stock_count.view_audit') && $this->view($user, $count);
    }
}
