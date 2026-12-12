<?php

namespace App\Modules\Tenders\Enums;

/**
 * Where a tender stands. A bid goes identified → preparing → submitted → (technical →) financial → won or lost; it can be dropped (no bid), thrown out at the
 * technical stage (disqualified) or called off by the buyer (cancelled). The last five are final. Moves are only TenderService's, along `next()`.
 */
enum TenderStage: string
{
    case Identified = 'identified';
    case Preparing = 'preparing';
    case Submitted = 'submitted';
    case Technical = 'technical';
    case Financial = 'financial';
    case Won = 'won';
    case Lost = 'lost';
    case Disqualified = 'disqualified';
    case NoBid = 'no_bid';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Identified => 'Identified',
            self::Preparing => 'Preparing the bid',
            self::Submitted => 'Bid submitted',
            self::Technical => 'Technical evaluation',
            self::Financial => 'Price bids opened',
            self::Won => 'Won',
            self::Lost => 'Lost',
            self::Disqualified => 'Disqualified',
            self::NoBid => 'Not bidding',
            self::Cancelled => 'Cancelled by the buyer',
        };
    }

    public function badge(): string
    {
        return match ($this) {
            self::Identified => 'bg-slate-100 text-slate-700',
            self::Preparing => 'bg-sky-100 text-sky-800',
            self::Submitted, self::Technical => 'bg-indigo-100 text-indigo-800',
            self::Financial => 'bg-amber-100 text-amber-800',
            self::Won => 'bg-emerald-100 text-emerald-800',
            self::Lost, self::Disqualified => 'bg-rose-100 text-rose-700',
            self::NoBid, self::Cancelled => 'bg-slate-200 text-slate-700',
        };
    }

    /** Before the bid goes in: the lines and prices can still change (through a fresh approval once approved). */
    public function isBeforeSubmission(): bool
    {
        return in_array($this, [self::Identified, self::Preparing], true);
    }

    /** The bid is with the buyer and waiting for a result. */
    public function isUnderEvaluation(): bool
    {
        return in_array($this, [self::Submitted, self::Technical, self::Financial], true);
    }

    public function isFinal(): bool
    {
        return in_array($this, [self::Won, self::Lost, self::Disqualified, self::NoBid, self::Cancelled], true);
    }

    /** @return list<self> where it may go from here */
    public function next(): array
    {
        return match ($this) {
            self::Identified => [self::Preparing, self::NoBid, self::Cancelled],
            self::Preparing => [self::Submitted, self::NoBid, self::Cancelled],
            self::Submitted => [self::Technical, self::Financial, self::Disqualified, self::Cancelled],
            self::Technical => [self::Financial, self::Disqualified, self::Cancelled],
            self::Financial => [self::Won, self::Lost, self::Cancelled],
            default => [],
        };
    }

    public function canMoveTo(self $to): bool
    {
        return in_array($to, $this->next(), true);
    }

    /** @return list<string> */
    public static function open(): array
    {
        return array_values(array_map(fn (self $s) => $s->value, array_filter(self::cases(), fn (self $s) => ! $s->isFinal())));
    }
}
