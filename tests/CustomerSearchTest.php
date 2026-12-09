<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\LoanCustomers;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Plugins\LoanCustomers\API\DTO\CustomerSearch;
use Plugins\LoanCustomers\Application\Services\CustomerService;
use Tests\Unit\Plugins\LoanCustomers\Support\CustomerHarness;
use Tests\Unit\Plugins\LoanCustomers\Support\FixedClock;

/**
 * The registration-date range, the wildcard rule for the free-text term, and
 * GET /customers/stats (v1's CustomerStats: total, new this month, registered
 * today). Days are Kampala days, the business's clock, not UTC days.
 */
#[CoversClass(CustomerService::class)]
#[CoversClass(CustomerSearch::class)]
final class CustomerSearchTest extends TestCase
{
    private ?CustomerHarness $harness = null;

    protected function tearDown(): void
    {
        // Positively identified: the one file this test created.
        $this->harness?->destroy();
        $this->harness = null;
    }

    private function harness(): CustomerHarness
    {
        return $this->harness ??= new CustomerHarness(new FixedClock(new \DateTimeImmutable('2026-11-15 09:00:00', new \DateTimeZone('UTC'))));
    }

    /** Register a customer as if it were created at $utc (a UTC wall-clock string). */
    private function registeredAt(CustomerHarness $h, string $utc, string $phone, string $first = 'Aminah'): int
    {
        $h->clock->set($utc);

        return (int) $h->customers->create(CustomerHarness::create([
            'phone'      => $phone,
            'first_name' => $first,
        ]))['id'];
    }

    // -- the stats endpoint ------------------------------------------------

    public function test_stats_of_an_empty_book_are_all_zero(): void
    {
        self::assertSame(
            ['total' => 0, 'new_this_month' => 0, 'registered_today' => 0],
            $this->harness()->customers->stats(),
        );
    }

    public function test_stats_count_live_customers_by_kampala_month_and_kampala_day(): void
    {
        $h = $this->harness();

        // Kampala is UTC+3 with no daylight saving. The clock is 12:00 on 15 Nov there.
        $this->registeredAt($h, '2026-10-20 10:00:00', '0772000010', 'Old');     // October
        $this->registeredAt($h, '2026-10-31 22:00:00', '0772000011', 'Edge');    // 1 Nov, 01:00 Kampala
        $this->registeredAt($h, '2026-11-02 08:00:00', '0772000012', 'Early');   // 2 Nov
        $this->registeredAt($h, '2026-11-14 20:00:00', '0772000013', 'Late');    // 14 Nov, 23:00 Kampala
        $this->registeredAt($h, '2026-11-14 22:30:00', '0772000014', 'Today');   // 15 Nov, 01:30 Kampala

        self::assertSame(
            ['total' => 5, 'new_this_month' => 4, 'registered_today' => 1],
            $h->customers->stats(),
            'a UTC day would count the 14th at 22:30 as today and the 31st at 22:00 as October',
        );
    }

    public function test_stats_leave_out_archived_and_removed_customers(): void
    {
        $h = $this->harness();

        $keep     = $this->registeredAt($h, '2026-11-14 22:30:00', '0772000020', 'Keep');
        $archived = $this->registeredAt($h, '2026-11-14 22:30:00', '0772000021', 'Gone');
        $h->customers->archive($archived);

        self::assertSame(
            ['total' => 1, 'new_this_month' => 1, 'registered_today' => 1],
            $h->customers->stats(),
            'an archived customer is out of the live book, as v1 removed it from its store',
        );
        self::assertSame($keep, (int) $h->customers->list(new CustomerSearch())['items'][0]['id']);
    }

    public function test_the_stats_route_is_declared_on_the_customers_prefix(): void
    {
        $path   = dirname(__DIR__) . '/module.json';
        $module = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

        $routes = array_values(array_filter(
            $module['routes'],
            static fn(array $r): bool => $r['method'] === 'GET' && $r['path'] === '/stats',
        ));

        self::assertCount(1, $routes, 'GET /stats must be declared exactly once');
        self::assertSame('Plugins\\LoanCustomers\\Infrastructure\\Http\\Controllers\\CustomerController@stats', $routes[0]['handler']);
        self::assertSame('customers.stats', $routes[0]['name']);
    }

    // -- the registration-date range ---------------------------------------

    public function test_the_registration_range_is_read_in_kampala_days(): void
    {
        $h = $this->harness();
        $this->registeredAt($h, '2026-11-14 22:30:00', '0772000030', 'Edge');   // 15 Nov in Kampala

        self::assertCount(1, $h->customers->list(CustomerSearch::fromQuery(['from' => '2026-11-15']))['items'],
            'registered on the 15th in Kampala, so it is in a from-15th range');
        self::assertCount(0, $h->customers->list(CustomerSearch::fromQuery(['to' => '2026-11-14']))['items'],
            'and so it is not in a to-14th range, though it is still the 14th in UTC');
        self::assertCount(1, $h->customers->list(CustomerSearch::fromQuery(['from' => '2026-11-15', 'to' => '2026-11-15']))['items']);
    }

    public function test_a_malformed_registration_date_is_dropped_as_the_customers_list_always_does(): void
    {
        $search = CustomerSearch::fromQuery(['from' => '15/11/2026', 'to' => '2026-11-16']);

        self::assertNull($search->createdFrom);
        self::assertSame('2026-11-16', $search->createdTo);
    }

    // -- the free-text term ------------------------------------------------

    public function test_an_underscore_in_the_term_is_literal_not_a_one_character_wildcard(): void
    {
        $h = $this->harness();
        $this->registeredAt($h, '2026-11-14 10:00:00', '0772000040', 'Aminah');

        self::assertCount(0, $h->customers->list(new CustomerSearch(term: '_'))['items']);
        self::assertCount(0, $h->customers->list(new CustomerSearch(term: 'Ami_ah'))['items'], 'a wildcard would match Aminah');
        self::assertCount(1, $h->customers->list(new CustomerSearch(term: 'mina'))['items']);
    }
}
