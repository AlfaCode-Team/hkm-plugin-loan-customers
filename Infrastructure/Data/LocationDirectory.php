<?php

declare(strict_types=1);

namespace Plugins\LoanCustomers\Infrastructure\Data;

/**
 * Uganda's administrative tree, read from the data file the plugin ships.
 *
 * District -> subcounty/division -> parish/ward -> village/cell. It is v1's own
 * `lib/uganda-locations.json` (136 / 2,115 / 10,359 / 71,232) copied verbatim;
 * the handset bundles the same file, so what a picker offers offline and what
 * the server serves agree.
 *
 * It is DATA, not a table, on purpose: nobody edits it, a migration of 83,000
 * rows would be re-run on every tenant for no gain, and a tenant cannot have a
 * different Uganda. Updating it means replacing the file in a release.
 *
 * Every level comes back pre-sorted (the file is sorted by its generator). An
 * unknown parent yields an empty list, never an error - v1's behaviour, because
 * records older than the tree carry districts that are not in it.
 *
 * The file is decoded on first use only, so a request that never asks for a
 * location does not pay for ~1 MB of JSON.
 */
final class LocationDirectory
{
    /** @var array<string, array<string, array<string, list<string>>>>|null */
    private ?array $tree = null;

    public function __construct(
        private readonly string $file,
    ) {
    }

    /** @return list<string> */
    public function districts(): array
    {
        return array_map('strval', array_keys($this->tree()));
    }

    /** @return list<string> */
    public function subcounties(string $district): array
    {
        return array_map('strval', array_keys($this->tree()[$district] ?? []));
    }

    /** @return list<string> */
    public function parishes(string $district, string $subcounty): array
    {
        return array_map('strval', array_keys($this->tree()[$district][$subcounty] ?? []));
    }

    /** @return list<string> */
    public function villages(string $district, string $subcounty, string $parish): array
    {
        return $this->tree()[$district][$subcounty][$parish] ?? [];
    }

    /**
     * The names one level down from a path, where each missing argument means
     * "stop here": no district lists districts, a district lists its
     * subcounties, and so on. A gap in the path (a parish without a subcounty)
     * yields nothing rather than guessing.
     *
     * @return list<string>
     */
    public function children(?string $district = null, ?string $subcounty = null, ?string $parish = null): array
    {
        if ($district === null || $district === '') {
            return $this->districts();
        }

        if ($subcounty === null || $subcounty === '') {
            return $parish === null || $parish === '' ? $this->subcounties($district) : [];
        }

        if ($parish === null || $parish === '') {
            return $this->parishes($district, $subcounty);
        }

        return $this->villages($district, $subcounty, $parish);
    }

    /** @return array<string, array<string, array<string, list<string>>>> */
    private function tree(): array
    {
        if ($this->tree !== null) {
            return $this->tree;
        }

        $raw = @file_get_contents($this->file);

        if ($raw === false) {
            throw new \RuntimeException('The Uganda locations data file is missing from the Customers plugin.');
        }

        $decoded = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);

        return $this->tree = is_array($decoded) ? $decoded : [];
    }
}
