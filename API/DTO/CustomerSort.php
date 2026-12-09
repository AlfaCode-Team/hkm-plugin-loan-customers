<?php

declare(strict_types=1);

namespace Plugins\LoanCustomers\API\DTO;

/**
 * The customer list's sort order: v1's `sortBy`, as a CLOSED set.
 *
 * Each case maps to a fixed ORDER BY fragment here in PHP. A client string is
 * never interpolated into SQL: it is matched against these values, and anything
 * else is no sort at all, so the default applies.
 *
 * Every order ends with `id`, so two rows that tie on the sort key still come
 * back in the same order on every page.
 */
enum CustomerSort: string
{
    case NameAsc     = 'name_asc';
    case NameDesc    = 'name_desc';
    case Newest      = 'newest';
    case Oldest      = 'oldest';
    case BalanceDesc = 'balance_desc';
    case BalanceAsc  = 'balance_asc';

    /**
     * The open loan's balance, or 0 when there is none. COALESCE keeps the
     * no-loan customers at zero on every driver, where a bare NULL would sort
     * first on PostgreSQL and last on MySQL.
     */
    private const string BALANCE = "COALESCE((SELECT MAX(lb.loan_balance) FROM loans lb"
        . " WHERE lb.customer_id = customers.id AND lb.status IN ('active', 'late')"
        . " AND lb.deleted_at IS NULL), 0)";

    /** The ORDER BY clause, without the keyword. Literal text only. */
    public function orderBy(): string
    {
        return match ($this) {
            self::NameAsc     => 'full_name ASC, id ASC',
            self::NameDesc    => 'full_name DESC, id DESC',
            self::Newest      => 'created_at DESC, id DESC',
            self::Oldest      => 'created_at ASC, id ASC',
            self::BalanceDesc => self::BALANCE . ' DESC, full_name ASC, id ASC',
            self::BalanceAsc  => self::BALANCE . ' ASC, full_name ASC, id ASC',
        };
    }

    /** Anything that is not one of the six names is no sort at all. */
    public static function fromQuery(mixed $value): self
    {
        return is_string($value) ? (self::tryFrom(trim($value)) ?? self::NameAsc) : self::NameAsc;
    }
}
