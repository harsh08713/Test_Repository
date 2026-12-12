<?php

namespace App\Modules\Accounting\Services;

use App\Modules\Accounting\Enums\VoucherType;
use App\Modules\Accounting\Exceptions\PostingRefused;
use App\Modules\Accounting\Models\Voucher;
use App\Modules\Accounting\Models\VoucherLine;
use App\Modules\Shared\Models\Scopes\Tenancy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Puts an **approved** voucher into the books — one ledger entry per line, **exactly once, however many times it is asked for**.
 *
 * It is asked when the voucher is approved (the DocumentApproved listener), by the retry command and by the "Post now" button; every one of those is safe:
 * inside a transaction the voucher's row is locked and `posted_at` is checked again, so a second caller finds it done, and `unique(voucher_line_id)` on the
 * books is the backstop. Before writing, the books are asked again (financial year, book lock, accounts usable and not frozen — a lock set after the
 * approval still holds) and the lines must balance. A failure rolls everything back, is written on the voucher (`post_error`) where somebody sees it, and is
 * retried by `accounts:post-vouchers`. Posting a reversal marks the voucher it reverses as reversed, under that voucher's row lock.
 *
 * In the same transaction BillBook makes the bills the voucher enters and sets its money against bills (A2), so the books and the bills move together or not at all.
 */
final class VoucherPoster
{
    public function __construct(private readonly VoucherService $vouchers, private readonly BillBook $bills) {}

    /** Post it. Returns false when there was nothing to do (not approved, cancelled, or already posted). */
    public function post(Voucher|int $voucher): bool
    {
        $id = $voucher instanceof Voucher ? (int) $voucher->getKey() : $voucher;
        $current = Voucher::withoutGlobalScopes(Tenancy::SCOPES)->whereKey($id)->first(['id', 'approval_status', 'posted_at', 'cancelled_at']);

        if ($current === null || ! $current->isApproved() || $current->posted_at !== null || $current->cancelled_at !== null) {
            return false;
        }

        try {
            return DB::transaction(fn () => $this->make($id), 3);
        } catch (Throwable $e) {
            Voucher::withoutGlobalScopes(Tenancy::SCOPES)->whereKey($id)->update([
                'post_attempted_at' => now(),
                'post_error' => Str::limit($e instanceof PostingRefused ? $e->getMessage() : class_basename($e).': '.$e->getMessage(), 480, '…'),
            ]);

            throw $e;
        }
    }

    private function make(int $id): bool
    {
        $voucher = Voucher::withoutGlobalScopes(Tenancy::SCOPES)->whereKey($id)->lockForUpdate()->firstOrFail();

        if ($voucher->posted_at !== null || ! $voucher->isApproved() || $voucher->cancelled_at !== null) {
            return false;   // another caller got there first
        }

        $lines = VoucherLine::withoutGlobalScopes(Tenancy::SCOPES)->where('voucher_id', $id)->orderBy('line_no')->get();
        $debit = $lines->reduce(fn (string $c, VoucherLine $l) => bcadd($c, (string) $l->debit, 2), '0.00');
        $credit = $lines->reduce(fn (string $c, VoucherLine $l) => bcadd($c, (string) $l->credit, 2), '0.00');

        if ($lines->count() < 2 || bccomp($debit, $credit, 2) !== 0 || bccomp($debit, (string) $voucher->total_amount, 2) !== 0) {
            throw new PostingRefused('The voucher does not balance, so it was not posted.');
        }

        if (($problem = $this->vouchers->problemWithBooks($voucher, $lines->pluck('ledger_id')->map(fn ($l) => (int) $l)->unique()->values()->all())) !== null) {
            throw new PostingRefused($problem);
        }

        if ($voucher->reverses_voucher_id !== null) {
            $original = Voucher::withoutGlobalScopes(Tenancy::SCOPES)->whereKey($voucher->reverses_voucher_id)->lockForUpdate()->firstOrFail();

            if ($original->posted_at === null || $original->reversed_at !== null) {
                throw new PostingRefused('The voucher this reverses is not in the books as it was (it has been reversed already), so the reversal was not posted.');
            }

            $original->forceFill(['reversed_at' => now(), 'reversed_by_voucher_id' => $voucher->getKey()])->save();
        }

        $now = now();
        $rows = $lines->toBase()->map(fn (VoucherLine $l) => [
            'company_id' => (int) $voucher->company_id, 'location_id' => (int) $voucher->location_id, 'financial_year_id' => (int) $voucher->financial_year_id,
            'voucher_id' => $id, 'voucher_line_id' => (int) $l->getKey(), 'voucher_type' => $voucher->voucher_type->value, 'voucher_number' => $voucher->voucher_number,
            'entry_date' => $voucher->voucher_date->toDateString(), 'is_opening' => $voucher->voucher_type === VoucherType::Opening,
            'ledger_id' => (int) $l->ledger_id, 'cost_center_id' => $l->cost_center_id, 'debit' => (string) $l->debit, 'credit' => (string) $l->credit,
            'narration' => $l->narration ?? $voucher->narration, 'created_by' => $voucher->approved_by, 'created_at' => $now,
        ])->all();

        DB::table('ledger_entries')->insert($rows);   // the books: unique(voucher_line_id) refuses a second copy of any line

        // A2: the bills it enters and the money it sets against bills (a reversal undoes the original's) — in the same transaction as the books
        $this->bills->applyPosting($voucher, $lines);

        $voucher->forceFill(['posted_at' => $now, 'post_attempted_at' => $now, 'post_error' => null])->save();

        activity('vouchers')->performedOn($voucher)->event('posted')->withProperties(['entries' => count($rows), 'total' => $debit])->log('posted to the books');

        return true;
    }
}
