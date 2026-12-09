<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\LoanCustomers;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Plugins\LoanCustomers\API\DTO\CustomerSearch;
use Plugins\LoanCustomers\API\Exceptions\CustomerConflictException;
use Plugins\LoanCustomers\API\Exceptions\CustomerNotFoundException;
use Plugins\LoanCustomers\Application\Services\CustomerService;
use Plugins\LoanCustomers\Infrastructure\Data\LocationDirectory;
use Tests\Unit\Plugins\LoanCustomers\Support\CustomerHarness;

/**
 * Archive vs delete, the per-customer figures, the districts and the location
 * tree. Runs against the real Loans and Repayments tables, migrated by those
 * plugins.
 */
#[CoversClass(CustomerService::class)]
#[CoversClass(LocationDirectory::class)]
final class CustomerArchiveTest extends TestCase
{
    private ?CustomerHarness $harness = null;

    protected function tearDown(): void
    {
        $this->harness?->destroy();
        $this->harness = null;
    }

    private function harness(): CustomerHarness
    {
        if (!CustomerHarness::loanTablesAvailable()) {
            self::markTestSkipped('LoanLoans / LoanRepayments are not checked out beside this plugin.');
        }

        return $this->harness ??= new CustomerHarness();
    }

    private function customer(CustomerHarness $h, array $over = []): int
    {
        return $h->customers->create(CustomerHarness::create($over))['id'];
    }

    private function row(CustomerHarness $h, int $id): array
    {
        return $h->db->queryOne('SELECT * FROM customers WHERE id = :id', ['id' => $id]) ?? [];
    }

    // ---- archive ------------------------------------------------------

    public function test_archive_hides_the_customer_keeps_the_record_and_names_who_did_it(): void
    {
        $h  = $this->harness();
        $id = $this->customer($h);
        $before = $h->customers->find($id);

        $archived = $h->customers->archive($id);

        self::assertNotNull($archived['archived_at']);
        self::assertSame('Owner One', $archived['archived_by'], 'derived from the identity');
        self::assertGreaterThan($before['rev'], $archived['rev'], 'handsets must pull the change');
        self::assertNull($archived['deleted_at'], 'archiving is not a tombstone');

        $default = $h->customers->list(new CustomerSearch());
        self::assertSame(0, $default['total'], 'gone from the live list');

        self::assertSame(1, $h->customers->list(CustomerSearch::fromQuery(['archived' => 'only']))['total']);
        self::assertSame(1, $h->customers->list(CustomerSearch::fromQuery(['archived' => 'include']))['total']);
        self::assertSame($id, $h->customers->find($id)['id'], 'still readable by id');
    }

    public function test_archive_is_refused_while_a_loan_is_active_and_says_which(): void
    {
        $h  = $this->harness();
        $id = $this->customer($h);
        $h->loan($id, ['status' => 'active', 'loan_number' => 'LN-99-000007']);
        $rev = $h->customers->find($id)['rev'];

        try {
            $h->customers->archive($id);
            self::fail('A customer who owes money must not be archived.');
        } catch (CustomerConflictException $e) {
            self::assertStringContainsString('LN-99-000007', $e->getMessage());
            self::assertSame(409, $e->httpStatus());
        }

        self::assertNull($this->row($h, $id)['archived_at'], 'nothing was written');
        self::assertSame($rev, (int) $this->row($h, $id)['rev']);
        self::assertSame(1, $h->customers->list(new CustomerSearch())['total'], 'still in the live list');
    }

    public function test_archive_is_refused_for_a_late_loan_too(): void
    {
        $h  = $this->harness();
        $id = $this->customer($h);
        $h->loan($id, ['status' => 'late', 'days_overdue' => 9]);

        $this->expectException(CustomerConflictException::class);
        $h->customers->archive($id);
    }

    public function test_archive_is_allowed_when_every_loan_is_finished_and_leaves_loans_and_payments_alone(): void
    {
        $h  = $this->harness();
        $id = $this->customer($h);
        $loan = $h->loan($id, ['status' => 'paid', 'loan_balance' => 0, 'paid_so_far' => 120000]);
        $h->payment($id, $loan, 120000);

        $h->customers->archive($id);

        self::assertSame('paid', $h->db->queryOne('SELECT status FROM loans WHERE id = :id', ['id' => $loan])['status']);
        self::assertSame(1, (int) $h->db->queryOne('SELECT COUNT(*) AS n FROM loan_payments WHERE loan_id = :id', ['id' => $loan])['n']);
        self::assertSame(120000, $h->customers->figures($id)['total_paid'], 'history survives archiving');
    }

    public function test_a_tombstoned_loan_does_not_block_archiving(): void
    {
        $h  = $this->harness();
        $id = $this->customer($h);
        $h->loan($id, ['status' => 'active', 'deleted_at' => '2026-11-14 11:00:00']);

        $h->customers->archive($id);

        self::assertNotNull($this->row($h, $id)['archived_at']);
    }

    public function test_another_customers_open_loan_does_not_block(): void
    {
        $h     = $this->harness();
        $mine  = $this->customer($h);
        $other = $this->customer($h, ['phone' => '0772000002']);
        $h->loan($other, ['status' => 'active']);

        $h->customers->archive($mine);

        self::assertNotNull($this->row($h, $mine)['archived_at']);
    }

    public function test_archiving_twice_takes_no_new_rev(): void
    {
        $h  = $this->harness();
        $id = $this->customer($h);

        $first  = $h->customers->archive($id);
        $second = $h->customers->archive($id);

        self::assertSame($first['rev'], $second['rev']);
        self::assertSame($first['archived_at'], $second['archived_at']);
    }

    public function test_an_archived_customer_cannot_be_edited(): void
    {
        $h  = $this->harness();
        $id = $this->customer($h);
        $h->customers->archive($id);

        $this->expectException(CustomerConflictException::class);
        $h->customers->update($id, CustomerHarness::update(['phone' => '0701234567']));
    }

    public function test_archiving_an_unknown_customer_is_not_found(): void
    {
        $this->expectException(CustomerNotFoundException::class);
        $this->harness()->customers->archive(424242);
    }

    // ---- delete -------------------------------------------------------

    public function test_delete_is_refused_while_a_loan_is_open(): void
    {
        $h  = $this->harness();
        $id = $this->customer($h);
        $h->loan($id, ['status' => 'active', 'loan_number' => 'LN-55-000001']);

        try {
            $h->customers->delete($id);
            self::fail('A customer who owes money must not be deletable.');
        } catch (CustomerConflictException $e) {
            self::assertStringContainsString('LN-55-000001', $e->getMessage());
        }

        self::assertNull($this->row($h, $id)['deleted_at']);
    }

    public function test_delete_is_refused_for_loan_history_and_points_at_archiving(): void
    {
        $h  = $this->harness();
        $id = $this->customer($h);
        $h->loan($id, ['status' => 'paid', 'loan_balance' => 0]);

        try {
            $h->customers->delete($id);
            self::fail('A customer with loan history must be archived, not deleted.');
        } catch (CustomerConflictException $e) {
            self::assertStringContainsString('Archive', $e->getMessage());
        }

        self::assertNull($this->row($h, $id)['deleted_at']);
    }

    public function test_delete_still_works_for_a_customer_with_no_loans(): void
    {
        $h  = $this->harness();
        $id = $this->customer($h);

        $deleted = $h->customers->delete($id);

        self::assertNotNull($deleted['deleted_at']);
        self::assertNull($deleted['archived_at'], 'a delete is not an archive');
    }

    // ---- figures ------------------------------------------------------

    public function test_figures_are_derived_from_the_loans_and_payments(): void
    {
        $h  = $this->harness();
        $id = $this->customer($h);
        $other = $this->customer($h, ['phone' => '0772000002']);

        $finished = $h->loan($id, ['status' => 'paid', 'loan_amount' => 50000, 'loan_balance' => 0]);
        $late     = $h->loan($id, ['status' => 'late', 'loan_amount' => 200000, 'loan_balance' => 150000,
                                    'days_overdue' => 12, 'penalty_charged' => 5000, 'penalty_paid' => 2000]);
        $active   = $h->loan($id, ['status' => 'active', 'loan_amount' => 100000, 'loan_balance' => 40000, 'days_overdue' => 3]);
        $h->loan($other, ['status' => 'active', 'loan_amount' => 999999, 'loan_balance' => 999999]);

        $h->payment($id, $finished, 50000, ['payment_date' => '2026-10-01']);
        $h->payment($id, $active, 60000, ['payment_date' => '2026-11-10']);
        $h->payment($id, $active, 7777, ['voided' => true, 'payment_date' => '2026-11-12']);
        $h->payment($id, $active, 8888, ['deleted_at' => '2026-11-13 00:00:00', 'payment_date' => '2026-11-13']);

        $f = $h->customers->figures($id);

        self::assertSame(3, $f['loans_taken']);
        self::assertSame(2, $f['open_loans']);
        self::assertSame(1, $f['late_loans']);
        self::assertSame(1, $f['finished_loans']);
        self::assertSame(350000, $f['total_lent']);
        self::assertSame(190000, $f['outstanding'], 'open loans only');
        self::assertSame(3000, $f['penalty_owed']);
        self::assertSame(12, $f['max_days_overdue']);
        self::assertSame(110000, $f['total_paid'], 'voided and deleted payments are excluded');
        self::assertSame(2, $f['payments_count']);
        self::assertSame('2026-11-10', $f['last_payment_on']);
        self::assertIsInt($f['total_paid']);
    }

    public function test_figures_for_a_customer_with_no_loans_are_zero_not_null(): void
    {
        $h  = $this->harness();
        $id = $this->customer($h);

        $f = $h->customers->figures($id);

        self::assertSame(0, $f['loans_taken']);
        self::assertSame(0, $f['outstanding']);
        self::assertSame(0, $f['total_paid']);
        self::assertNull($f['last_payment_on']);
    }

    public function test_figures_of_an_unknown_customer_are_not_found(): void
    {
        $this->expectException(CustomerNotFoundException::class);
        $this->harness()->customers->figures(424242);
    }

    // ---- districts + locations ---------------------------------------

    public function test_districts_are_the_distinct_districts_of_the_live_book_sorted(): void
    {
        $h = $this->harness();
        $addr = static fn(string $d): array => ['address' => ['district' => $d]];

        $this->customer($h, $addr('Mbarara'));
        $this->customer($h, $addr('Kampala') + ['phone' => '0772000002']);
        $this->customer($h, $addr('Kampala') + ['phone' => '0772000003']);
        $gone = $this->customer($h, $addr('Gulu') + ['phone' => '0772000004']);
        $arch = $this->customer($h, $addr('Arua') + ['phone' => '0772000005']);
        $this->customer($h, ['phone' => '0772000006']);               // no district at all
        $h->customers->delete($gone);
        $h->customers->archive($arch);

        self::assertSame(['Kampala', 'Mbarara'], $h->customers->districts());
    }

    public function test_the_location_tree_is_v1s(): void
    {
        $h = $this->harness();

        $districts = $h->customers->locations();
        self::assertCount(136, $districts);
        self::assertContains('Kampala', $districts);

        $subs = $h->customers->locations('Kampala');
        self::assertNotSame([], $subs);

        $parishes = $h->customers->locations('Kampala', $subs[0]);
        self::assertNotSame([], $parishes);
        self::assertIsString($parishes[0]);

        self::assertSame([], $h->customers->locations('Atlantis'));
        self::assertSame([], $h->customers->locations('Kampala', 'Nowhere'));
        self::assertSame([], $h->customers->locations('Kampala', null, $parishes[0]), 'a gap in the path yields nothing');
    }
}
