<?php

declare(strict_types=1);

namespace Plugins\LoanCustomers\Application\Services;

use AlfacodeTeam\PhpServicePlatform\Kernel\Database\TransactionManager;
use AlfacodeTeam\PhpServicePlatform\Kernel\Events\EventBus;
use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ServiceException;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\ClockPort;
use Plugins\LoanCustomers\API\Contracts\CustomerServiceContract;
use Plugins\LoanCustomers\API\DTO\CustomerInput;
use Plugins\LoanCustomers\API\DTO\CustomerSearch;
use AlfacodeTeam\PhpServicePlatform\Kernel\Security\Identity;
use Plugins\LoanCustomers\API\Exceptions\CustomerConflictException;
use Plugins\LoanCustomers\API\Exceptions\CustomerNotFoundException;
use Plugins\LoanCustomers\API\IntegrationEvents\CustomerChangedIntegrationEvent;
use Plugins\LoanCustomers\Domain\Customer;
use Plugins\LoanCustomers\Domain\CustomerProfile;
use Plugins\LoanCustomers\Infrastructure\Data\LocationDirectory;
use Plugins\LoanCustomers\Infrastructure\Persistence\CustomerFiguresRepository;
use Plugins\LoanCustomers\Infrastructure\Persistence\CustomerRepository;
use Plugins\LoanSync\API\Contracts\SyncRevisionContract;

/**
 * Borrower writes and reads.
 *
 * Every write follows the same shape, and the shape is the point:
 *
 *   begin
 *     rev  = revisions->next()       — FIRST, so the rev lock orders the write
 *     row  = read / mint id          — inside the lock, so ids cannot collide
 *     save(row stamped with rev)
 *   commit                           — the rev and the row land together or not at all
 *   dispatch the integration event   — only now, after commit
 *
 * Taking the rev before reading the row means a concurrent writer cannot slip a
 * change between the read and the stamp. A rollback also returns the counter, so
 * a "not found" update does not burn a rev no handset will ever see.
 */
final class CustomerService implements CustomerServiceContract
{
    public function __construct(
        private readonly CustomerRepository $customers,
        private readonly SyncRevisionContract $revisions,
        private readonly TransactionManager $transaction,
        private readonly ?EventBus $events = null,
        private readonly ?CustomerFiguresRepository $figures = null,
        private readonly ?LocationDirectory $locations = null,
        private readonly ?Identity $identity = null,
        private readonly ?ClockPort $clock = null,
    ) {
    }

    public function list(CustomerSearch $search): array
    {
        $page = $this->customers->search($search->onWindow($this->businessToday()));

        return [
            'items'    => array_map(fn(Customer $c): array => $this->present($c), $page['items']),
            'total'    => $page['total'],
            'page'     => $search->page,
            'per_page' => $search->perPage,
        ];
    }

    /**
     * The book at a glance: the figures v1 showed above the customers list.
     *
     * "Live" means not archived and not removed, the same set the default list
     * shows. Months and days are Kampala's, the business's clock, not UTC's.
     */
    public function stats(): array
    {
        return $this->customers->stats($this->now());
    }

    public function find(int $id): array
    {
        $customer = $this->customers->find($id);

        if ($customer === null) {
            throw $this->notFound($id);
        }

        return $this->present($customer);
    }

    public function create(CustomerInput $input): array
    {
        $profile = $input->toProfile();
        $now     = $this->now();

        $this->transaction->begin();

        try {
            $rev      = $this->revisions->next();
            $customer = Customer::create($this->customers->nextId(), $profile, $now);

            $customer->stampRev($rev);
            $this->customers->insert($customer);

            $this->transaction->commit();
        } catch (\Throwable $e) {
            $this->transaction->rollback();

            throw new ServiceException('customer.create.failed', layer: 'service.customers', previous: $e);
        }

        $this->publish('created', $customer);

        return $this->present($customer);
    }

    public function update(int $id, CustomerInput $input): array
    {
        $now = $this->now();

        $this->transaction->begin();

        try {
            $rev      = $this->revisions->next();
            $customer = $this->customers->find($id);

            if ($customer === null) {
                throw $this->notFound($id);
            }

            if ($customer->isArchived()) {
                throw $this->archivedRefusal($customer);
            }

            $customer->revise($input->applyTo($customer->profile()), $input->touched(), $now);
            $customer->stampRev($rev);
            $this->customers->save($customer);

            $this->transaction->commit();
        } catch (CustomerNotFoundException | CustomerConflictException $e) {
            $this->transaction->rollback();

            throw $e;
        } catch (\Throwable $e) {
            $this->transaction->rollback();

            throw new ServiceException('customer.update.failed', layer: 'service.customers', previous: $e);
        }

        $this->publish('updated', $customer);

        return $this->present($customer);
    }

    public function delete(int $id): array
    {
        $now = $this->now();

        $this->transaction->begin();

        try {
            $rev      = $this->revisions->next();
            $customer = $this->customers->find($id, includeDeleted: true);

            if ($customer === null) {
                throw $this->notFound($id);
            }

            if ($customer->isDeleted()) {
                // Already a tombstone. Keep the counter as it was: a second rev
                // would wake the row on every handset for no change at all.
                $this->transaction->rollback();

                return $this->present($customer);
            }

            $this->refuseDeleteWhileInUse($customer);

            $customer->tombstone($now);
            $customer->stampRev($rev);
            $this->customers->save($customer);

            $this->transaction->commit();
        } catch (CustomerNotFoundException | CustomerConflictException $e) {
            $this->transaction->rollback();

            throw $e;
        } catch (\Throwable $e) {
            $this->transaction->rollback();

            throw new ServiceException('customer.delete.failed', layer: 'service.customers', previous: $e);
        }

        $this->publish('deleted', $customer);

        return $this->present($customer);
    }

    public function archive(int $id): array
    {
        $now = $this->now();
        $by  = $this->actorName();

        $this->transaction->begin();

        try {
            $rev      = $this->revisions->next();
            $customer = $this->customers->find($id);

            if ($customer === null) {
                throw $this->notFound($id);
            }

            if ($customer->isArchived()) {
                // Already out of the book. A second rev would wake the row on
                // every handset for no change.
                $this->transaction->rollback();

                return $this->present($customer);
            }

            // The rule, read INSIDE the transaction: a loan cannot start between
            // this check and the write that hides the borrower.
            $open = $this->figuresRepo()->openLoan($id);

            if ($open !== null) {
                throw new CustomerConflictException(
                    sprintf(
                        '%s is still paying loan %s. Finish or settle that loan first, then you can remove them.',
                        $customer->profile()->fullName(),
                        $open['loan_number'],
                    ),
                    layer: 'service.customers',
                    context: ['id' => $id, 'loan_id' => $open['id']],
                );
            }

            $customer->archive($by, $now);
            $customer->stampRev($rev);
            $this->customers->save($customer);

            $this->transaction->commit();
        } catch (CustomerNotFoundException | CustomerConflictException $e) {
            $this->transaction->rollback();

            throw $e;
        } catch (\Throwable $e) {
            $this->transaction->rollback();

            throw new ServiceException('customer.archive.failed', layer: 'service.customers', previous: $e);
        }

        $this->publish('updated', $customer);

        return $this->present($customer);
    }

    public function figures(int $id): array
    {
        if ($this->customers->find($id) === null) {
            throw $this->notFound($id);
        }

        $open = 0;
        $late = 0;
        $finished = 0;
        $lent = 0;
        $outstanding = 0;
        $penalty = 0;
        $overdue = 0;

        foreach ($this->figuresRepo()->loanTotalsByStatus($id) as $row) {
            $lent += $row['lent'];

            if (in_array($row['status'], CustomerFiguresRepository::OPEN_STATUSES, true)) {
                $open        += $row['count'];
                $late        += $row['status'] === 'late' ? $row['count'] : 0;
                $outstanding += $row['balance'];
                $penalty     += $row['penalty_owed'];
                $overdue      = max($overdue, $row['max_days_overdue']);
            } else {
                $finished += $row['count'];
            }
        }

        $payments = $this->figuresRepo()->paymentTotals($id);

        return [
            'customer_id'      => $id,
            'loans_taken'      => $open + $finished,
            'open_loans'       => $open,
            'late_loans'       => $late,
            'finished_loans'   => $finished,
            'total_lent'       => $lent,
            'total_paid'       => $payments['total'],
            'outstanding'      => $outstanding,
            'penalty_owed'     => $penalty,
            'max_days_overdue' => $overdue,
            'payments_count'   => $payments['count'],
            'last_payment_on'  => $payments['last_on'],
        ];
    }

    public function districts(): array
    {
        return $this->customers->districtsInUse();
    }

    public function locations(?string $district = null, ?string $subcounty = null, ?string $parish = null): array
    {
        if ($this->locations === null) {
            throw new ServiceException('customer.locations.unavailable', layer: 'service.customers');
        }

        return $this->locations->children($district, $subcounty, $parish);
    }

    /**
     * A delete is for a record made in error, and it has two refusals.
     *
     * A customer who still owes money must not be removable: that is how a debt
     * quietly stops being collected. And a customer with ANY loan on file has a
     * history that must keep a name beside it, so the sentence points at
     * archiving, which hides them without losing it. v1 has no delete at all -
     * its "Remove client" is the archive - so the second refusal is this
     * server's own, stricter than v1 on purpose: a tombstone is pulled by every
     * handset and cannot be undone from one.
     */
    private function refuseDeleteWhileInUse(Customer $customer): void
    {
        $id   = $customer->id();
        $name = $customer->profile()->fullName();
        $open = $this->figuresRepo()->openLoan($id);

        if ($open !== null) {
            throw new CustomerConflictException(
                sprintf('%s is still paying loan %s, so they cannot be deleted. Finish or settle that loan first.', $name, $open['loan_number']),
                layer: 'service.customers',
                context: ['id' => $id, 'loan_id' => $open['id']],
            );
        }

        if ($this->figuresRepo()->loanCount($id) > 0) {
            throw new CustomerConflictException(
                sprintf('%s has loans on record, so they cannot be deleted. Archive them instead: that hides them and keeps every loan and payment.', $name),
                layer: 'service.customers',
                context: ['id' => $id],
            );
        }
    }

    private function archivedRefusal(Customer $customer): CustomerConflictException
    {
        return new CustomerConflictException(
            sprintf('%s has been removed from the book and cannot be edited.', $customer->profile()->fullName()),
            layer: 'service.customers',
            context: ['id' => $customer->id()],
        );
    }

    /** Who is acting, as a display name. Derived from the identity, never from the request. */
    private function actorName(): ?string
    {
        $i = $this->identity;

        if ($i === null) {
            return null;
        }

        foreach ([$i->fullName, $i->username, $i->userId] as $candidate) {
            if (trim($candidate) !== '') {
                return trim($candidate);
            }
        }

        return null;
    }

    private function figuresRepo(): CustomerFiguresRepository
    {
        return $this->figures ?? throw new ServiceException('customer.figures.unavailable', layer: 'service.customers');
    }

    private function publish(string $action, Customer $customer): void
    {
        $this->events?->dispatch(new CustomerChangedIntegrationEvent(
            action:     $action,
            customerId: $customer->id(),
            rev:        $customer->rev(),
            occurredAt: $this->now()->format(\DateTimeInterface::RFC3339),
        ));
    }

    private function notFound(int $id): CustomerNotFoundException
    {
        return new CustomerNotFoundException(
            sprintf('Customer [%d] was not found.', $id),
            layer: 'service.customers',
            context: ['id' => $id],
        );
    }

    private function now(): \DateTimeImmutable
    {
        return $this->clock?->now() ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    /** The business day in Kampala: what v1's "today" and "this month" mean. */
    private function businessToday(): string
    {
        return $this->now()->setTimezone(new \DateTimeZone('Africa/Kampala'))->format('Y-m-d');
    }

    /** @return array<string, mixed> */
    private function present(Customer $customer): array
    {
        $p = $customer->profile();

        return [
            'id'              => $customer->id(),
            'rev'             => $customer->rev(),
            'customer_number' => $p->customerNumber,
            'first_name'      => $p->firstName,
            'last_name'       => $p->lastName,
            'full_name'       => $p->fullName(),
            'phone'           => $p->phone?->value(),
            'alt_phone'       => $p->altPhone?->value(),
            'national_id'     => $p->nationalId?->value(),
            'gender'          => $p->gender,
            'date_of_birth'   => $p->dateOfBirth,
            'occupation'      => $p->occupation,
            'business_type'   => $p->businessType,
            'address'         => $p->address->toArray(),
            'branch_id'       => $p->branchId,
            'field_officer_id' => $p->fieldOfficerId,
            'savings_balance' => $p->savingsBalance,
            'photo_path'      => $p->photoPath,
            'guarantor'       => $p->guarantor?->toArray(),
            'documents'       => $p->documents->toArray(),
            'next_of_kin'     => $this->legacyNextOfKin($customer->nextOfKinRaw()),
            'status'          => $p->status->value,
            'notes'           => $p->notes,
            'registered_on'   => $p->registeredOn,
            'registered_by'   => $p->registeredBy,
            'data_issues'     => $customer->dataIssues(),
            'created_at'      => $customer->createdAt()->format('Y-m-d H:i:s'),
            'updated_at'      => $customer->updatedAt()->format('Y-m-d H:i:s'),
            'deleted_at'      => $customer->deletedAt()?->format('Y-m-d H:i:s'),
            'archived_at'     => $customer->archivedAt()?->format('Y-m-d H:i:s'),
            'archived_by'     => $customer->archivedBy(),
        ];
    }

    /** The legacy shape, read for display only. Anything unreadable shows as null. */
    private function legacyNextOfKin(?string $raw): ?array
    {
        if ($raw === null) {
            return null;
        }

        try {
            $decoded = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return is_array($decoded) ? $decoded : null;
    }
}
