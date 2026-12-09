<?php

declare(strict_types=1);

namespace Plugins\LoanCustomers\API\DTO;

use Plugins\LoanCustomers\Domain\CustomerStatus;

/**
 * A listing request. Every filter is optional and they combine with AND.
 *
 * `term` matches, case-insensitively, against the full name, the customer
 * number and the phone numbers. A term with at least three digits in it is also
 * matched as a PARTIAL phone number, so a walk-in who gives "0772" or "772 12"
 * finds the row without the full number being typed. `search` is v1's name for
 * the same term; a non-blank `q` wins over it.
 *
 * `period` is v1's registration window (today, week, month). An explicit
 * from/to range wins over it, as in v1. Resolved to a Kampala-day range by
 * {@see self::onWindow()}.
 */
final readonly class CustomerSearch
{
    public const int DEFAULT_PER_PAGE = 25;
    public const int MAX_PER_PAGE     = 100;
    public const int MAX_TERM         = 120;

    /** Default: archived customers are not part of the live book. */
    public const string ARCHIVED_EXCLUDE = 'exclude';
    public const string ARCHIVED_ONLY    = 'only';
    public const string ARCHIVED_INCLUDE = 'include';

    /** v1's loanStatus: the customer's OPEN loan (active or late) is in this state. */
    public const string LOAN_ACTIVE  = 'active';
    public const string LOAN_LATE    = 'late';
    /** v1's no_loan: no open loan, so a paid, closed or deleted loan counts as none. */
    public const string LOAN_NONE    = 'no_loan';

    public function __construct(
        public ?string $term = null,
        public ?int $branchId = null,
        public ?int $fieldOfficerId = null,
        public ?CustomerStatus $status = null,
        public int $page = 1,
        public int $perPage = self::DEFAULT_PER_PAGE,
        public string $archived = self::ARCHIVED_EXCLUDE,
        /** Registration date, YYYY-MM-DD, a Kampala day; inclusive. */
        public ?string $createdFrom = null,
        /** Registration date, YYYY-MM-DD, a Kampala day; inclusive. */
        public ?string $createdTo = null,
        /** v1's `period`: today, week or month. Null is no window. */
        public ?string $period = null,
        /** v1's `loanStatus`: active, late or no_loan. Null is every customer. */
        public ?string $loanStatus = null,
        /** Exact district name, matched case-insensitively against the district column. */
        public ?string $district = null,
        public CustomerSort $sort = CustomerSort::NameAsc,
    ) {
    }

    /**
     * Read the query string. Malformed values are dropped rather than rejected:
     * a list page should show something, and a bad filter is not a reason to
     * return an error to a field officer standing at a counter.
     *
     * @param array<string, mixed> $query
     */
    public static function fromQuery(array $query): self
    {
        return new self(
            term:           self::text($query['q'] ?? null) ?? self::text($query['search'] ?? null),
            branchId:       self::positiveInt($query['branch_id'] ?? null),
            fieldOfficerId: self::positiveInt($query['field_officer_id'] ?? null),
            status:         isset($query['status']) && is_string($query['status'])
                                ? CustomerStatus::tryFrom(strtolower(trim($query['status'])))
                                : null,
            page:           max(1, self::positiveInt($query['page'] ?? null) ?? 1),
            archived:       self::archivedFilter($query['archived'] ?? null),
            createdFrom:    self::day($query['from'] ?? null),
            createdTo:      self::day($query['to'] ?? null),
            perPage:        min(self::MAX_PER_PAGE, max(1, self::positiveInt($query['per_page'] ?? null) ?? self::DEFAULT_PER_PAGE)),
            period:         self::period($query['period'] ?? null),
            loanStatus:     self::loanStatus($query['loanStatus'] ?? null),
            district:       self::text($query['district'] ?? null),
            sort:           CustomerSort::fromQuery($query['sortBy'] ?? null),
        );
    }

    public function offset(): int
    {
        return ($this->page - 1) * $this->perPage;
    }

    /**
     * The same listing with v1's `period` resolved to a registration-day range
     * on the Kampala day $today (Y-m-d). An explicit from/to wins; with neither
     * the listing is returned unchanged.
     *
     * "week" has no upper bound, as v1's does ("on or after Monday").
     */
    public function onWindow(string $today): self
    {
        if ($this->period === null || $this->createdFrom !== null || $this->createdTo !== null) {
            return $this;
        }

        $day = new \DateTimeImmutable($today);

        [$from, $to] = match ($this->period) {
            'today' => [$today, $today],
            'week'  => [$day->modify('-' . ((int) $day->format('N') - 1) . ' days')->format('Y-m-d'), null],
            'month' => [$day->format('Y-m-01'), $day->format('Y-m-t')],
            default => [null, null],
        };

        return new self(
            term:           $this->term,
            branchId:       $this->branchId,
            fieldOfficerId: $this->fieldOfficerId,
            status:         $this->status,
            page:           $this->page,
            perPage:        $this->perPage,
            archived:       $this->archived,
            createdFrom:    $from,
            createdTo:      $to,
            period:         $this->period,
            loanStatus:     $this->loanStatus,
            district:       $this->district,
            sort:           $this->sort,
        );
    }

    /** A YYYY-MM-DD day, or null. Anything else is dropped, as every filter here is. */
    private static function day(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value ? $value : null;
    }

    /** A named window; `all` and anything else mean no window. */
    private static function period(mixed $value): ?string
    {
        $v = is_string($value) ? strtolower(trim($value)) : '';

        return in_array($v, ['today', 'week', 'month'], true) ? $v : null;
    }

    private static function loanStatus(mixed $value): ?string
    {
        $v = is_string($value) ? strtolower(trim($value)) : '';

        return in_array($v, [self::LOAN_ACTIVE, self::LOAN_LATE, self::LOAN_NONE], true) ? $v : null;
    }

    /** Trimmed, capped and never empty; a non-scalar value is no text at all. */
    private static function text(mixed $value): ?string
    {
        if ($value === null || !is_scalar($value)) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' ? null : mb_substr($text, 0, self::MAX_TERM);
    }

    private static function archivedFilter(mixed $value): string
    {
        $v = is_string($value) ? strtolower(trim($value)) : '';

        return in_array($v, [self::ARCHIVED_ONLY, self::ARCHIVED_INCLUDE], true) ? $v : self::ARCHIVED_EXCLUDE;
    }

    private static function positiveInt(mixed $value): ?int
    {
        if (!is_scalar($value)) {
            return null;
        }

        $int = filter_var($value, FILTER_VALIDATE_INT);

        return $int === false || $int < 1 ? null : $int;
    }
}
