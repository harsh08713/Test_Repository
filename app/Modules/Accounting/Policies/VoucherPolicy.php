<?php

namespace App\Modules\Accounting\Policies;

use App\Models\User;
use App\Modules\Accounting\Enums\VoucherType;
use App\Modules\Accounting\Models\Voucher;
use App\Modules\Shared\Policies\BaseDocumentPolicy;
use Illuminate\Database\Eloquent\Model;

/**
 * Vouchers: each kind has its own rights in the matrix (`payment_voucher.*`, `receipt_voucher.*`, `contra_voucher.*`, `journal_voucher.*`,
 * `opening_balance.*`), at the branches the person works in — so the right asked is the one of **the voucher's own kind**. A voucher that waits for approval,
 * is approved or is cancelled is never edited; a posted one is reversed by someone who may make that kind of voucher. Nothing is deleted.
 */
class VoucherPolicy extends BaseDocumentPolicy
{
    protected function form(): string
    {
        return VoucherType::Journal->form();   // only for abilities with no voucher; every other ability asks the voucher's own kind
    }

    /** May the person see any kind of voucher (the list)? */
    public function viewAny(User $user): bool
    {
        return self::kindsFor($user, 'view') !== [];
    }

    public function view(User $user, Model $model): bool
    {
        return $this->may($user, $model, 'view') && $this->withinTenant($user, $model);
    }

    /** Make a voucher — of a given kind when one is named, else of any kind. */
    public function create(User $user, ?string $type = null): bool
    {
        $kind = $type === null ? null : VoucherType::tryFrom($type);

        return $type === null ? self::kindsFor($user, 'create') !== [] : ($kind !== null && $user->can($kind->form().'.create'));
    }

    public function update(User $user, Model $model): bool
    {
        return $this->may($user, $model, 'edit') && $this->withinTenant($user, $model)
            && $model instanceof Voucher && $model->isEditableByWorkflow() && ! $model->isReversal();
    }

    public function delete(User $user, Model $model): bool
    {
        return false;
    }

    /** Give up a draft (or a voucher sent back). */
    public function cancel(User $user, Voucher $voucher): bool
    {
        return $this->may($user, $voucher, 'edit') && $this->withinTenant($user, $voucher) && $voucher->isEditableByWorkflow();
    }

    /** Reverse a posted voucher: making the reversal is making a voucher of that kind. */
    public function reverse(User $user, Voucher $voucher): bool
    {
        return $this->may($user, $voucher, 'create') && $this->withinTenant($user, $voucher)
            && $voucher->isPosted() && $voucher->reversed_at === null && ! $voucher->isReversal() && $voucher->voucher_type !== VoucherType::Opening;
    }

    /** Ask the poster again for an approved voucher that could not be posted (a lock lifted, an account thawed). */
    public function post(User $user, Voucher $voucher): bool
    {
        // an automatic voucher has no approver of its own kind: whoever looks after automatic posting asks again (A3a)
        $may = $voucher->isAutomatic() ? $user->can('posting_rule.edit') : $this->may($user, $voucher, 'approve');

        return $may && $this->withinTenant($user, $voucher) && $voucher->isApproved() && ! $voucher->isPosted() && ! $voucher->isCancelled();
    }

    public function approve(User $user, Model $model): bool
    {
        return $this->may($user, $model, 'approve') && $this->withinTenant($user, $model);
    }

    public function comment(User $user, Model $model): bool
    {
        return $this->view($user, $model) && ($this->may($user, $model, 'comment') || $this->may($user, $model, 'edit'));
    }

    public function submit(User $user, Model $model): bool
    {
        return $this->may($user, $model, 'edit') && $this->withinTenant($user, $model) && $model instanceof Voucher && $model->isEditableByWorkflow();
    }

    public function viewAudit(User $user, Voucher $voucher): bool
    {
        return $this->may($user, $voucher, 'view_audit') && $this->view($user, $voucher);
    }

    /**
     * The kinds of voucher the person holds an action on.
     *
     * @return list<VoucherType>
     */
    public static function kindsFor(User $user, string $action): array
    {
        return array_values(array_filter(VoucherType::ordered(), fn (VoucherType $t) => $user->can($t->form().'.'.$action)));
    }

    private function may(User $user, Model $model, string $action): bool
    {
        return $model instanceof Voucher && $user->can($model->voucher_type->form().'.'.$action);
    }
}
