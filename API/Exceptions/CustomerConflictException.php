<?php

declare(strict_types=1);

namespace Plugins\LoanCustomers\API\Exceptions;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\HttpStatusAware;
use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ServiceException;

/**
 * The request is well-formed but the customer's state forbids it: archiving or
 * deleting someone who still owes money, deleting someone with loan history,
 * or editing someone already archived. The message is written for the person
 * reading it and is shown as written.
 */
final class CustomerConflictException extends ServiceException implements HttpStatusAware
{
    public function httpStatus(): int
    {
        return 409;
    }
}
