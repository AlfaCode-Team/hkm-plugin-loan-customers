<?php

declare(strict_types=1);

namespace Tests\Unit\Plugins\LoanCustomers\Support;

use AlfacodeTeam\PhpServicePlatform\Kernel\Database\TransactionManager;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Security\Identity;
use Plugins\LoanCustomers\API\DTO\CustomerInput;
use Plugins\LoanCustomers\Application\Services\CustomerService;
use Plugins\LoanCustomers\Infrastructure\Data\LocationDirectory;
use Plugins\LoanCustomers\Infrastructure\Persistence\CustomerFiguresRepository;
use Plugins\LoanCustomers\Infrastructure\Persistence\CustomerRepository;
use Plugins\LoanSync\Application\Services\SyncService;
use Plugins\LoanSync\Infrastructure\Persistence\DeviceRepository;
use Plugins\LoanSync\Infrastructure\Persistence\EntityRepository;
use Plugins\LoanSync\Infrastructure\Persistence\OperationLog;
use Plugins\LoanSync\Infrastructure\Persistence\RevisionRepository;
use Plugins\LoanSync\Infrastructure\Persistence\ShardRepository;
use Tests\Unit\Plugins\LoanCustomers\Support\TestDatabase;

/**
 * A real tenant database on disk, migrated by the real migration runner, with
 * the real adapter, the real Customers service and the real Sync revision
 * counter in front of it. Nothing here is a fake DatabasePort.
 */
final class CustomerHarness
{
    public readonly DatabasePort $db;
    public readonly CustomerService $customers;
    public readonly SyncService $sync;
    public readonly TestDatabase $database;
    /** Null unless the test asks for a fixed clock; the service then uses the system clock. */
    public readonly ?FixedClock $clock;

    public function __construct(?FixedClock $clock = null)
    {
        $this->clock = $clock;

        // SQLite unless HKM_TEST_DB says otherwise. The same tests then run
        // against MySQL, PostgreSQL or SQL Server without a second suite.
        //
        // The schema is assembled from the PLUGINS that own each table, so
        // this suite tests against the same migrations a deployment runs.
        $this->database = TestDatabase::provision('loan_customers', array_merge([
            \Plugins\LoanSync\Provider::class,
            \Plugins\LoanCustomers\Provider::class,
        ], self::loanTablesAvailable() ? [
            // The figures and the archive rule read these tables, so they are
            // migrated by the plugins that own them, not re-declared here.
            \Plugins\LoanLoans\Provider::class,
            \Plugins\LoanRepayments\Provider::class,
        ] : []));
        $this->db = $this->database->port;

        $identity = new Identity(
            userId:      'officer-1',
            tenantId:    'tenant-test',
            roles:       ['admin'],
            permissions: [],
            tokenType:   'jwt',
            username:    'owner.one',
            fullName:    'Owner One',
        );

        $revisions = new RevisionRepository($this->db);

        $this->customers = new CustomerService(
            customers:   new CustomerRepository($this->db),
            revisions:   $revisions,
            transaction: new TransactionManager($this->db),
            figures:     new CustomerFiguresRepository($this->db),
            locations:   new LocationDirectory(dirname(__DIR__, 2) . '/resources/data/uganda-locations.json'),
            identity:    $identity,
            clock:       $this->clock,
        );

        $this->sync = new SyncService(
            entities:    new EntityRepository($this->db),
            revisions:   $revisions,
            operations:  new OperationLog($this->db),
            shards:      new ShardRepository($this->db),
            devices:     new DeviceRepository($this->db),
            transaction: new TransactionManager($this->db),
            identity:    $identity,
        );
    }

    /** Whether the Loans and Repayments plugins are on the autoloader. */
    public static function loanTablesAvailable(): bool
    {
        return class_exists(\Plugins\LoanLoans\Provider::class) && class_exists(\Plugins\LoanRepayments\Provider::class);
    }

    /**
     * Insert a loan row directly. The Loans service is not used: this suite
     * tests what Customers READS, and Loans' own rules are its own suite's.
     * Overrides are keyed by COLUMN name.
     *
     * @param array<string, mixed> $over
     */
    public function loan(int $customerId, array $over = []): int
    {
        static $next = 0;
        $id  = 7000 + (++$next);
        $now = '2026-11-14 10:00:00';

        $this->insert('loans', array_merge([
            'id' => $id, 'loan_number' => 'LN-T-' . $id, 'customer_id' => $customerId, 'customer_name' => 'Test',
            'loan_amount' => 100000, 'total_to_be_paid' => 120000, 'paid_so_far' => 0, 'loan_balance' => 120000,
            'payment_type' => 'weekly', 'number_of_payments' => 4, 'status' => 'active',
            'given_date' => '2026-11-01', 'due_date' => '2026-12-01',
            'penalty_charged' => 0, 'penalty_paid' => 0, 'days_overdue' => null,
            'created_at' => $now, 'updated_at' => $now, 'deleted_at' => null,
        ], $over));

        return $id;
    }

    /** @param array<string, mixed> $over keyed by column name */
    public function payment(int $customerId, int $loanId, int $amount, array $over = []): void
    {
        static $next = 0;
        $id  = 8000 + (++$next);
        $now = '2026-11-14 10:00:00';

        $this->insert('loan_payments', array_merge([
            'id' => $id, 'receipt_number' => 'RCP-T-' . $id, 'loan_id' => $loanId, 'customer_id' => $customerId,
            'customer_name' => 'Test', 'amount' => $amount, 'payment_date' => '2026-11-10', 'recorded_at' => $now,
            'recorded_by' => 1, 'voided' => false, 'created_at' => $now, 'updated_at' => $now, 'deleted_at' => null,
        ], $over));
    }

    /** @param array<string, mixed> $row */
    private function insert(string $table, array $row): void
    {
        $cols = array_keys($row);

        $this->db->execute(
            sprintf('INSERT INTO %s (%s) VALUES (%s)', $table, implode(', ', $cols), implode(', ', array_map(static fn(string $c): string => ':' . $c, $cols))),
            $row,
        );
    }

    /**
     * A valid create request. Overrides are merged over it.
     *
     * @param array<string, mixed> $overrides
     */
    public static function create(array $overrides = []): CustomerInput
    {
        return CustomerInput::fromArray(array_merge([
            'first_name'     => 'Aminah',
            'last_name'      => 'Nakato',
            'phone'          => '0772000001',
            'branch_id'      => 1,
            'status'         => 'active',
            'registered_on'  => '2026-11-13',
        ], $overrides), creating: true);
    }

    /** @param array<string, mixed> $changes */
    public static function update(array $changes): CustomerInput
    {
        return CustomerInput::fromArray($changes, creating: false);
    }

    public function destroy(): void
    {
        $this->database->destroy();
    }
}
