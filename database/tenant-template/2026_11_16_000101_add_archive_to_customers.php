<?php

declare(strict_types=1);

use AlfaCode\LetMigrate\Contract\MigrationInterface;
use AlfaCode\LetMigrate\Contract\SchemaBuilderInterface;

/**
 * Customers — `archived_at` / `archived_by`: a client taken out of the live book
 * WITHOUT being deleted. (TENANT)
 *
 * v1 distinguishes the two. Archiving ("Remove client" on the handset) hides the
 * customer from every list, round and search while keeping the record, their
 * loans and every repayment exactly as they were; it is refused while any loan
 * of theirs is still running. A delete (`deleted_at`, the sync tombstone) is a
 * different thing and stays as it was.
 *
 * `archived_by` is the display name of whoever did it, derived on the server
 * from the authenticated identity rather than taken from the request.
 *
 * NO INDEX, deliberately: the list filters on `archived_at IS NULL`, which is
 * almost every row, so an index on it narrows nothing and costs memory on every
 * customer write. The reads that matter are already narrowed by branch, officer
 * or name.
 *
 * Added as its OWN migration: 2026_11_13_000003_create_customers.php has
 * already run against live tenant databases and an applied migration is
 * immutable.
 */
return new class implements MigrationInterface {
    public function up(SchemaBuilderInterface $schema): void
    {
        if (!$schema->hasTable('customers')) {
            return;
        }

        $schema->table('customers', static function ($t) use ($schema) {
            if (!$schema->hasColumn('customers', 'archived_at')) {
                $t->dateTime('archived_at')->nullable();
            }

            if (!$schema->hasColumn('customers', 'archived_by')) {
                $t->string('archived_by', 240)->nullable();
            }
        });
    }

    public function down(SchemaBuilderInterface $schema): void
    {
        if (!$schema->hasTable('customers')) {
            return;
        }

        $schema->table('customers', static function ($t) use ($schema) {
            if ($schema->hasColumn('customers', 'archived_by')) {
                $t->dropColumn('archived_by');
            }

            if ($schema->hasColumn('customers', 'archived_at')) {
                $t->dropColumn('archived_at');
            }
        });
    }
};
