<?php

declare(strict_types=1);

namespace Plugins\LoanCustomers\API\Contracts;

use Plugins\LoanCustomers\API\DTO\CustomerInput;
use Plugins\LoanCustomers\API\DTO\CustomerSearch;

/**
 * The published face of the Customers module: what other modules and the HTTP
 * controller may ask of a borrower.
 *
 * Every write takes a new sync rev in the same transaction as the row it stamps.
 * A delete is a tombstone: the row stays, `deleted_at` is set, and it is pulled
 * by handsets like any other change.
 *
 * Reads return JSON-ready arrays. Tombstoned rows are never returned by any
 * method on this contract.
 */
interface CustomerServiceContract
{
    /**
     * @return array{items: list<array<string, mixed>>, total: int, page: int, per_page: int}
     */
    public function list(CustomerSearch $search): array;

    /**
     * The live book's headline figures.
     *
     * @return array{total: int, new_this_month: int, registered_today: int}
     */
    public function stats(): array;

    /**
     * @return array<string, mixed>
     * @throws \Plugins\LoanCustomers\API\Exceptions\CustomerNotFoundException
     */
    public function find(int $id): array;

    /** @return array<string, mixed> */
    public function create(CustomerInput $input): array;

    /**
     * @return array<string, mixed>
     * @throws \Plugins\LoanCustomers\API\Exceptions\CustomerNotFoundException
     */
    public function update(int $id, CustomerInput $input): array;

    /**
     * Tombstone the customer. Deleting one that is already deleted succeeds and
     * takes no new rev.
     *
     * @return array<string, mixed>
     * @throws \Plugins\LoanCustomers\API\Exceptions\CustomerNotFoundException
     */
    public function delete(int $id): array;

    /**
     * Take the customer out of the live book, keeping the record.
     *
     * ARCHIVE is not DELETE. An archived customer stays readable by id, keeps
     * every loan and repayment untouched, and is hidden from the default list
     * (`archived=only|include` brings them back into view for a console). It is
     * refused with a 409 and a plain sentence while any loan of theirs is
     * `active` or `late`: a borrower who owes money must not vanish from the
     * round that is chasing them. There is no restore, as in v1.
     *
     * `archived_by` is taken from the authenticated identity, never from the
     * request. Archiving an already-archived customer succeeds and takes no
     * new rev.
     *
     * NOT GATED: v1 lets only the owner do this, but no role reaches the server
     * for a business user, so the gate must be supplied by the project.
     *
     * @return array<string, mixed>
     * @throws \Plugins\LoanCustomers\API\Exceptions\CustomerNotFoundException
     * @throws \Plugins\LoanCustomers\API\Exceptions\CustomerConflictException when a loan is still running
     */
    public function archive(int $id): array;

    /**
     * What the customer detail and history screens show, for one customer.
     *
     * Every figure is DERIVED at read time from the `loans` and `loan_payments`
     * tables of the tenant database (read directly - this module does not call
     * Loans, which would be a dependency cycle). Tombstoned rows are ignored and
     * voided payments are excluded. Money is integer UGX. "Open" means a loan
     * whose status is `active` or `late`, as in v1.
     *
     * - loans_taken       loans on record (open + finished)
     * - open_loans        loans still being repaid
     * - late_loans        of those, how many are `late`
     * - finished_loans    every other loan (paid / closed)
     * - total_lent        sum of `loans.loan_amount`, all loans    (v1 "Total Lent")
     * - total_paid        sum of non-voided `loan_payments.amount`  (v1 "Total Paid")
     * - outstanding       sum of `loan_balance` on open loans
     * - penalty_owed      charged minus paid penalty on open loans; sits OUTSIDE `outstanding`
     * - max_days_overdue  worst `days_overdue` among open loans, 0 if none
     * - payments_count    non-voided payments made
     * - last_payment_on   latest `payment_date` (Y-m-d) or null
     *
     * Works for an archived customer. Unlike v1's screen, which computed these
     * on the handset from its store, these come from the server's ledger.
     *
     * @return array<string, int|string|null>
     * @throws \Plugins\LoanCustomers\API\Exceptions\CustomerNotFoundException
     */
    public function figures(int $id): array;

    /**
     * The districts the live book has customers in, A-Z. This is v1's
     * `districts()` - the FILTER list, derived from existing customers
     * (archived ones excluded). For the address FORM use {@see locations()}.
     *
     * @return list<string>
     */
    public function districts(): array;

    /**
     * Uganda's administrative tree, one level at a time: no arguments lists the
     * 136 districts, a district lists its subcounties, a district and
     * subcounty its parishes, all three its villages. Static data shipped with
     * the plugin; an unknown parent yields an empty list.
     *
     * @return list<string>
     */
    public function locations(?string $district = null, ?string $subcounty = null, ?string $parish = null): array;
}
