<?php

namespace App\Modules\Accounting\Services;

use App\Models\User;
use App\Modules\Accounting\Models\BookLock;
use App\Modules\Shared\Models\Location;
use App\Modules\Shared\Models\Scopes\Tenancy;
use App\Modules\Shared\Support\Format;
use App\Modules\Shared\Tenancy\TenantContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Book locks (the "date freeze" of the brief) — the one door for them. A lock says **nothing dated on or before this day may be saved, sent for approval or
 * posted**: for the whole company, or for one branch. The lock that applies to a branch is the later of the company's and the branch's own. Locks are
 * append-only history: setting one (or lifting it, with no date) adds a row; the newest row of each scope is in force. A reason is always required.
 *
 * The voucher checks and the poster ask `problem()`; the poster asks it inside its transaction, so a voucher approved before a lock was set is still refused
 * at posting time (it waits, with the reason on it, until the lock is lifted or the voucher is re-dated).
 */
final class BookLocks
{
    public function __construct(private readonly TenantContext $tenant) {}

    /** The day a branch's books are locked through (the later of the company-wide lock and the branch's own), or null. */
    public function lockedThrough(int $companyId, int $locationId): ?string
    {
        $dates = array_filter([$this->latest($companyId, null)?->locked_through?->toDateString(), $this->latest($companyId, $locationId)?->locked_through?->toDateString()]);

        return $dates === [] ? null : max($dates);
    }

    /** Why nothing dated `$date` may be posted at this branch, or null. */
    public function problem(int $companyId, int $locationId, string $date): ?string
    {
        $through = $this->lockedThrough($companyId, $locationId);

        return $through !== null && $date <= $through
            ? 'The books of this branch are locked up to '.Format::date($through).': nothing dated on or before it can be entered or posted. Ask the person who locked them, or use a later date.'
            : null;
    }

    /**
     * Lock (or, with a null date, unlock) the books of the company (`$locationId` null) or of one branch.
     *
     * @throws ValidationException
     */
    public function set(int $companyId, ?int $locationId, ?string $through, string $reason, User $actor): BookLock
    {
        $reason = trim((string) preg_replace('/\s+/u', ' ', $reason));
        $errors = [];

        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 500) {
            $errors['reason'] = 'Say why (5 to 500 characters): the lock and every change of it are kept as history.';
        }

        if ($through !== null) {
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $through);

            if ($parsed === false || $parsed->format('Y-m-d') !== $through) {
                $errors['through'] = 'Enter a valid date.';
            } elseif ($through >= now()->toDateString()) {
                $errors['through'] = 'Lock the books up to a day that has passed (yesterday at the latest).';
            }
        }

        if ($locationId !== null) {
            $branch = Location::withoutGlobalScopes(Tenancy::SCOPES)->where('company_id', $companyId)->whereKey($locationId)->first();
            $reach = $this->tenant->accessibleLocationIdsFor($actor, $companyId);

            if ($branch === null || ($reach !== null && ! in_array($locationId, $reach, true))) {
                $errors['branch'] = 'Choose a branch you work in.';
            }
        } elseif ($this->tenant->accessibleLocationIdsFor($actor, $companyId) !== null) {
            $errors['branch'] = 'Only someone who works in every branch can lock the books of the whole company.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return DB::transaction(function () use ($companyId, $locationId, $through, $reason, $actor) {
            $lock = new BookLock;
            $lock->forceFill(['company_id' => $companyId, 'location_id' => $locationId, 'locked_through' => $through, 'reason' => $reason, 'created_by' => $actor->getKey()])->save();

            activity('book_locks')->causedBy($actor)->event($through === null ? 'unlocked' : 'locked')
                ->withProperties(['company_id' => $companyId, 'location_id' => $locationId, 'locked_through' => $through, 'reason' => $reason])
                ->log($through === null ? 'books unlocked' : 'books locked');

            return $lock;
        });
    }

    /**
     * The locks in force: the company-wide one and each branch's own (only rows that lock something).
     *
     * @return array{company: BookLock|null, branches: Collection<int, BookLock>}
     */
    public function current(int $companyId): array
    {
        $latestIds = BookLock::withoutGlobalScopes(Tenancy::SCOPES)->where('company_id', $companyId)
            ->selectRaw('max(id) as id')->groupBy('location_id')->pluck('id');

        $rows = BookLock::withoutGlobalScopes(Tenancy::SCOPES)->with(['location:id,name,code', 'author:id,name'])->whereIn('id', $latestIds)->get();

        return [
            'company' => $rows->first(fn (BookLock $l) => $l->location_id === null && $l->locked_through !== null),
            'branches' => $rows->filter(fn (BookLock $l) => $l->location_id !== null && $l->locked_through !== null)->sortBy(fn (BookLock $l) => $l->location?->name)->values(),
        ];
    }

    /** @return Collection<int, BookLock> newest first */
    public function history(int $companyId, int $limit = 30): Collection
    {
        return BookLock::withoutGlobalScopes(Tenancy::SCOPES)->with(['location:id,name,code', 'author:id,name'])->where('company_id', $companyId)->orderByDesc('id')->limit($limit)->get();
    }

    private function latest(int $companyId, ?int $locationId): ?BookLock
    {
        return BookLock::withoutGlobalScopes(Tenancy::SCOPES)->where('company_id', $companyId)
            ->when($locationId === null, fn ($q) => $q->whereNull('location_id'), fn ($q) => $q->where('location_id', $locationId))
            ->orderByDesc('id')->first();
    }
}
