<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\LoanCustomers;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Plugins\LoanCustomers\API\DTO\CustomerSearch;
use Plugins\LoanCustomers\API\DTO\CustomerSort;
use Plugins\LoanCustomers\Application\Services\CustomerService;
use Tests\Unit\Plugins\LoanCustomers\Support\CustomerHarness;
use Tests\Unit\Plugins\LoanCustomers\Support\FixedClock;

/**
 * v1's customer-list parameters that were not yet on v2: `period` (registration
 * window), `loanStatus`, `district`, `sortBy`, and `search` as the v1 name for
 * the free-text term. The clock is Sunday 15 Nov 2026, 12:00 in Kampala.
 *
 * A malformed value is DROPPED here, as every customer filter is: see
 * CustomerSearch::fromQuery.
 */
#[CoversClass(CustomerService::class)]
#[CoversClass(CustomerSearch::class)]
#[CoversClass(CustomerSort::class)]
final class CustomerListParamsTest extends TestCase
{
    private ?CustomerHarness $harness = null;
    private int $phone = 772100000;

    protected function tearDown(): void
    {
        // Positively identified: the one file this test created.
        $this->harness?->destroy();
        $this->harness = null;
    }

    private function harness(): CustomerHarness
    {
        return $this->harness ??= new CustomerHarness(
            new FixedClock(new \DateTimeImmutable('2026-11-15 09:00:00', new \DateTimeZone('UTC'))),
        );
    }

    /**
     * A customer registered at $utc (a UTC wall-clock string). Returns the id.
     *
     * @param array<string, mixed> $extra
     */
    private function customer(string $utc, string $first, array $extra = []): int
    {
        $h = $this->harness();
        $h->clock->set($utc);

        return (int) $h->customers->create(CustomerHarness::create($extra + [
            'first_name' => $first,
            'phone'      => '0' . (++$this->phone),
        ]))['id'];
    }

    /** Put the clock back to "now" before a list, since creating moved it. */
    private function atNoon(): void
    {
        $this->harness()->clock->set('2026-11-15 09:00:00');
    }

    /**
     * @param array<string, mixed> $query
     * @return list<int>
     */
    private function ids(array $query): array
    {
        $this->atNoon();

        return array_map(
            static fn(array $r): int => (int) $r['id'],
            $this->harness()->customers->list(CustomerSearch::fromQuery($query))['items'],
        );
    }

    // -- period -------------------------------------------------------------

    public function test_period_today_is_the_kampala_day(): void
    {
        $today     = $this->customer('2026-11-15 10:00:00', 'Today');       // 13:00 Kampala, 15 Nov
        $this->customer('2026-11-14 10:00:00', 'Yesterday');

        self::assertSame([$today], $this->ids(['period' => 'today']));
    }

    public function test_period_week_starts_on_the_monday_as_v1_does(): void
    {
        // 15 Nov 2026 is a Sunday, so this week began on Monday 9 Nov.
        $this->customer('2026-11-08 10:00:00', 'Sunday Before');
        $monday = $this->customer('2026-11-09 10:00:00', 'Monday');
        $sunday = $this->customer('2026-11-15 10:00:00', 'Today');

        self::assertEqualsCanonicalizing([$monday, $sunday], $this->ids(['period' => 'week']));
    }

    public function test_period_month_is_the_kampala_calendar_month(): void
    {
        // 31 Oct 22:00 UTC is already 1 Nov in Kampala: it belongs to November.
        $firstKampala = $this->customer('2026-10-31 22:00:00', 'Edge In');
        $this->customer('2026-10-31 10:00:00', 'October');
        $late = $this->customer('2026-11-30 10:00:00', 'Late In');
        $this->customer('2026-11-30 22:00:00', 'December in Kampala');

        self::assertEqualsCanonicalizing([$firstKampala, $late], $this->ids(['period' => 'month']));
    }

    public function test_an_explicit_from_to_range_wins_over_period(): void
    {
        $this->customer('2026-11-15 10:00:00', 'Today');
        $older = $this->customer('2026-11-02 10:00:00', 'Older');

        self::assertSame(
            [$older],
            $this->ids(['period' => 'today', 'from' => '2026-11-01', 'to' => '2026-11-05']),
        );
    }

    public function test_an_unknown_period_is_dropped_and_the_whole_book_is_listed(): void
    {
        $a = $this->customer('2026-11-15 10:00:00', 'A');
        $b = $this->customer('2026-01-02 10:00:00', 'B');

        self::assertEqualsCanonicalizing([$a, $b], $this->ids(['period' => 'fortnight']));
        self::assertNull(CustomerSearch::fromQuery(['period' => 'fortnight'])->createdFrom);
    }

    // -- loanStatus --------------------------------------------------------

    /** @return array{active: int, late: int, none: int, paid_only: int, deleted_active: int} */
    private function loanBook(): array
    {
        $h = $this->harness();
        $active  = $this->customer('2026-11-01 10:00:00', 'Active');
        $late    = $this->customer('2026-11-01 10:00:00', 'Late');
        $none    = $this->customer('2026-11-01 10:00:00', 'None');
        $paid    = $this->customer('2026-11-01 10:00:00', 'Paid Only');
        $deleted = $this->customer('2026-11-01 10:00:00', 'Deleted Loan');

        $h->loan($active, ['status' => 'active']);
        $h->loan($late, ['status' => 'late', 'days_overdue' => 9]);
        $h->loan($paid, ['status' => 'paid', 'loan_balance' => 0, 'paid_so_far' => 120000]);
        $h->loan($deleted, ['status' => 'active', 'deleted_at' => '2026-11-02 10:00:00']);

        return ['active' => $active, 'late' => $late, 'none' => $none, 'paid_only' => $paid, 'deleted_active' => $deleted];
    }

    public function test_loan_status_active_and_late_name_the_open_loan_status(): void
    {
        $book = $this->loanBook();

        self::assertSame([$book['active']], $this->ids(['loanStatus' => 'active']));
        self::assertSame([$book['late']], $this->ids(['loanStatus' => 'late']));
    }

    public function test_loan_status_no_loan_means_no_open_loan_so_a_paid_or_deleted_loan_counts_as_none(): void
    {
        $book = $this->loanBook();

        self::assertEqualsCanonicalizing(
            [$book['none'], $book['paid_only'], $book['deleted_active']],
            $this->ids(['loanStatus' => 'no_loan']),
            'v1 counts only active and late loans as open',
        );
    }

    public function test_loan_status_all_or_an_unknown_value_lists_everyone(): void
    {
        $this->loanBook();

        self::assertCount(5, $this->ids(['loanStatus' => 'all']));
        self::assertCount(5, $this->ids(['loanStatus' => 'closed']), 'an unknown value is dropped');
    }

    // -- district -----------------------------------------------------------

    public function test_district_matches_the_district_column_exactly_and_ignores_case(): void
    {
        $kla  = $this->customer('2026-11-01 10:00:00', 'Kla', ['address' => ['district' => 'Kampala']]);
        $wak  = $this->customer('2026-11-01 10:00:00', 'Wak', ['address' => ['district' => 'Wakiso']]);
        $this->customer('2026-11-01 10:00:00', 'NoAddress');

        self::assertSame([$kla], $this->ids(['district' => 'kampala']));
        self::assertSame([], $this->ids(['district' => 'Kam']), 'exact name, not a substring');
        self::assertSame([$wak], $this->ids(['district' => 'Wakiso']));
    }

    // -- sortBy -------------------------------------------------------------

    public function test_balance_sort_orders_by_the_open_loan_balance_with_no_loan_as_zero(): void
    {
        $h = $this->harness();
        $big   = $this->customer('2026-11-01 10:00:00', 'Big');
        $small = $this->customer('2026-11-01 10:00:00', 'Small');
        $none  = $this->customer('2026-11-01 10:00:00', 'None');
        $h->loan($big, ['status' => 'active', 'loan_balance' => 500000]);
        $h->loan($small, ['status' => 'late', 'loan_balance' => 100000]);

        // A customer with no open loan is 0 in both directions, which is the
        // v1 rule and keeps PostgreSQL's NULLS-FIRST from moving it.
        self::assertSame([$big, $small, $none], $this->ids(['sortBy' => 'balance_desc']));
        self::assertSame([$none, $small, $big], $this->ids(['sortBy' => 'balance_asc']));
    }

    public function test_name_and_registration_sorts_follow_v1(): void
    {
        $b = $this->customer('2026-11-01 10:00:00', 'Bina');
        $a = $this->customer('2026-11-02 10:00:00', 'Aisha');
        $c = $this->customer('2026-11-03 10:00:00', 'Cora');

        self::assertSame([$a, $b, $c], $this->ids(['sortBy' => 'name_asc']));
        self::assertSame([$c, $b, $a], $this->ids(['sortBy' => 'name_desc']));
        self::assertSame([$c, $a, $b], $this->ids(['sortBy' => 'newest']));
        self::assertSame([$b, $a, $c], $this->ids(['sortBy' => 'oldest']));
    }

    public function test_no_sort_is_the_name_order_the_list_always_had(): void
    {
        $b = $this->customer('2026-11-01 10:00:00', 'Bina');
        $a = $this->customer('2026-11-02 10:00:00', 'Aisha');

        self::assertSame([$a, $b], $this->ids([]));
    }

    public function test_a_hostile_sort_value_never_reaches_the_sql_and_falls_back_to_the_default(): void
    {
        $h = $this->harness();
        $b = $this->customer('2026-11-01 10:00:00', 'Bina');
        $a = $this->customer('2026-11-02 10:00:00', 'Aisha');

        $hostile = "full_name; DROP TABLE customers; --";
        $query   = ['sortBy' => $hostile];

        self::assertSame(CustomerSort::NameAsc, CustomerSearch::fromQuery($query)->sort);
        self::assertSame([$a, $b], $this->ids($query), 'the default order, not an error');

        // The table is still there and still holds both customers.
        self::assertCount(2, $h->customers->list(new CustomerSearch())['items']);
    }

    public function test_the_sort_values_are_exactly_v1s_six_and_each_has_one_fixed_order_by(): void
    {
        $balance = "COALESCE((SELECT MAX(lb.loan_balance) FROM loans lb WHERE lb.customer_id = customers.id"
            . " AND lb.status IN ('active', 'late') AND lb.deleted_at IS NULL), 0)";

        self::assertSame(
            [
                'name_asc'     => 'full_name ASC, id ASC',
                'name_desc'    => 'full_name DESC, id DESC',
                'newest'       => 'created_at DESC, id DESC',
                'oldest'       => 'created_at ASC, id ASC',
                'balance_desc' => $balance . ' DESC, full_name ASC, id ASC',
                'balance_asc'  => $balance . ' ASC, full_name ASC, id ASC',
            ],
            array_column(
                array_map(static fn(CustomerSort $c): array => ['v' => $c->value, 'o' => $c->orderBy()], CustomerSort::cases()),
                'o',
                'v',
            ),
        );
    }

    // -- search as an alias of q --------------------------------------------

    public function test_search_finds_what_q_finds(): void
    {
        $aminah = $this->customer('2026-11-01 10:00:00', 'Aminah');
        $this->customer('2026-11-01 10:00:00', 'Juma');

        self::assertSame([$aminah], $this->ids(['search' => 'mina']));
    }

    public function test_when_q_and_search_both_arrive_a_non_blank_q_wins(): void
    {
        $aminah = $this->customer('2026-11-01 10:00:00', 'Aminah');
        $this->customer('2026-11-01 10:00:00', 'Juma');

        self::assertSame([$aminah], $this->ids(['q' => 'amin', 'search' => 'juma']));
    }

    public function test_a_blank_q_hands_over_to_search(): void
    {
        $this->customer('2026-11-01 10:00:00', 'Aminah');
        $juma = $this->customer('2026-11-01 10:00:00', 'Juma');

        self::assertSame([$juma], $this->ids(['q' => '', 'search' => 'juma']));
    }
}
