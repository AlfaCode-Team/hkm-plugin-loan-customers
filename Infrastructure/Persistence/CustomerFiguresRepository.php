<?php

declare(strict_types=1);

namespace Plugins\LoanCustomers\Infrastructure\Persistence;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\RepositoryException;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort;

/**
 * Read-only figures about ONE customer, taken from the `loans` and
 * `loan_payments` tables of the same tenant database.
 *
 * This is deliberately a repository over the tables and not a call to the Loans
 * module's contract: Loans already needs a customer to exist, and a dependency
 * the other way round is a cycle that stops the application booting. Reading a
 * table over DatabasePort declares no dependency at all.
 *
 * The cost is that this class knows two columns' names and one rule — which
 * statuses are "open" — that Loans owns. The rule is v1's (`active` and `late`)
 * and the suite runs these queries against the real Loans and Repayments
 * migrations, so a renamed column fails a test rather than a customer screen.
 *
 * Every query is scoped to one customer id and ignores tombstoned rows.
 */
final class CustomerFiguresRepository
{
    /** The statuses of a loan that is still being repaid. */
    public const array OPEN_STATUSES = ['active', 'late'];

    public function __construct(
        private readonly DatabasePort $db,
    ) {
    }

    /**
     * Loans of this customer, summed per status.
     *
     * @return list<array{status: string, count: int, lent: int, balance: int, penalty_owed: int, max_days_overdue: int}>
     */
    public function loanTotalsByStatus(int $customerId): array
    {
        try {
            $rows = $this->db->query(
                'SELECT status, COUNT(*) AS n, SUM(loan_amount) AS lent, SUM(loan_balance) AS balance, '
                . 'SUM(penalty_charged) AS charged, SUM(penalty_paid) AS paid, MAX(days_overdue) AS overdue '
                . 'FROM loans WHERE customer_id = :customer_id AND deleted_at IS NULL GROUP BY status',
                ['customer_id' => $customerId],
            );
        } catch (\Throwable $e) {
            throw $this->failed('read the loans of', $e);
        }

        return array_map(static fn(array $r): array => [
            'status'           => (string) $r['status'],
            'count'            => (int) $r['n'],
            'lent'             => (int) ($r['lent'] ?? 0),
            'balance'          => (int) ($r['balance'] ?? 0),
            'penalty_owed'     => max(0, (int) ($r['charged'] ?? 0) - (int) ($r['paid'] ?? 0)),
            'max_days_overdue' => (int) ($r['overdue'] ?? 0),
        ], $rows);
    }

    /**
     * The payments this customer has made, voided ones excluded.
     *
     * @return array{count: int, total: int, last_on: ?string}
     */
    public function paymentTotals(int $customerId): array
    {
        try {
            $row = $this->db->queryOne(
                'SELECT COUNT(*) AS n, SUM(amount) AS total, MAX(payment_date) AS last_on '
                . 'FROM loan_payments WHERE customer_id = :customer_id AND deleted_at IS NULL AND voided = :voided',
                // Bound, not written as `voided = 0`: PostgreSQL refuses boolean = integer.
                ['customer_id' => $customerId, 'voided' => false],
            );
        } catch (\Throwable $e) {
            throw $this->failed('read the payments of', $e);
        }

        $last = $row['last_on'] ?? null;

        return [
            'count'   => (int) ($row['n'] ?? 0),
            'total'   => (int) ($row['total'] ?? 0),
            'last_on' => $last === null ? null : substr((string) $last, 0, 10),
        ];
    }

    /**
     * The first loan of this customer that is still running, or null.
     *
     * @return array{id: int, loan_number: string, status: string}|null
     */
    public function openLoan(int $customerId): ?array
    {
        try {
            $row = $this->db->queryOne(
                "SELECT id, loan_number, status FROM loans WHERE customer_id = :customer_id "
                . "AND deleted_at IS NULL AND status IN ('active', 'late') ORDER BY id ASC",
                ['customer_id' => $customerId],
            );
        } catch (\Throwable $e) {
            throw $this->failed('look for an open loan of', $e);
        }

        return $row === null ? null : [
            'id'          => (int) $row['id'],
            'loan_number' => (string) $row['loan_number'],
            'status'      => (string) $row['status'],
        ];
    }

    /** Any loan at all on file for this customer, open or finished. */
    public function loanCount(int $customerId): int
    {
        try {
            $row = $this->db->queryOne(
                'SELECT COUNT(*) AS n FROM loans WHERE customer_id = :customer_id AND deleted_at IS NULL',
                ['customer_id' => $customerId],
            );
        } catch (\Throwable $e) {
            throw $this->failed('count the loans of', $e);
        }

        return (int) ($row['n'] ?? 0);
    }

    private function failed(string $verb, \Throwable $e): RepositoryException
    {
        return new RepositoryException(
            sprintf('Failed to %s a customer.', $verb),
            layer: 'repository.customer_figures',
            previous: $e,
        );
    }
}
