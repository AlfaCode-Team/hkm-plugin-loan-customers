<?php

declare(strict_types=1);

namespace Plugins\LoanCustomers\Infrastructure\Http\Controllers;

use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Request;
use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Response;
use Plugins\LoanCustomers\API\Contracts\CustomerServiceContract;
use Plugins\LoanCustomers\API\DTO\CustomerInput;
use Plugins\LoanCustomers\API\DTO\CustomerSearch;

/**
 * Translation only: parse the request, call the service, render the result.
 */
final class CustomerController
{
    public function __construct(
        private readonly CustomerServiceContract $customers,
    ) {
    }

    public function index(Request $request): Response
    {
        return Response::json($this->customers->list(CustomerSearch::fromQuery($request->queryAll())));
    }

    public function stats(Request $request): Response
    {
        return Response::json($this->customers->stats());
    }

    public function show(Request $request, string $id): Response
    {
        return Response::json($this->customers->find((int) $id));
    }

    public function store(Request $request): Response
    {
        return Response::json($this->customers->create(CustomerInput::fromArray($request->all(), creating: true)), 201);
    }

    public function update(Request $request, string $id): Response
    {
        return Response::json($this->customers->update((int) $id, CustomerInput::fromArray($request->all(), creating: false)));
    }

    public function destroy(Request $request, string $id): Response
    {
        $this->customers->delete((int) $id);

        return Response::empty(204);
    }

    public function archive(Request $request, string $id): Response
    {
        return Response::json($this->customers->archive((int) $id));
    }

    public function figures(Request $request, string $id): Response
    {
        return Response::json($this->customers->figures((int) $id));
    }

    public function districts(Request $request): Response
    {
        return Response::json($this->customers->districts());
    }

    public function locations(Request $request): Response
    {
        return Response::json($this->customers->locations($this->text($request, 'district'), $this->text($request, 'subcounty'), $this->text($request, 'parish')));
    }

    /** A query value as text; an array (`district[]=x`) or absent key is null. */
    private function text(Request $request, string $key): ?string
    {
        $v = $request->query($key);

        return is_string($v) ? $v : null;
    }
}
