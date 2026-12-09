# Changelog

## 1.1.0 — 2026-12-09
### Added — v1's list parameters: `period`, `loanStatus`, `district`, `sortBy`, `search`

- `GET /api/customers` takes `period` (`today`, `week`, `month`) on the registration
  day in Kampala. A from/to range wins over it, as in v1. An unknown value is dropped.
- `loanStatus`: `active` or `late` lists customers whose open loan is in that state;
  `no_loan` lists customers with no open loan (a paid, closed or deleted loan counts
  as none). `all`, or an unknown value, is no filter.
- `district`: an exact district name, matched case-insensitively against the
  `district` column. v1 matched the free-text location; the column is the field the
  address is filed under.
- `sortBy`: a closed set, mapped to fixed ORDER BY clauses in PHP. `name_asc` (the
  default), `name_desc`, `newest`, `oldest`, `balance_desc`, `balance_asc`. Balance
  is the open loan's balance, zero when there is none. Any other value is no sort.
- `search` is v1's name for `q`. When both arrive, a non-blank `q` wins.

### Added — registration-date range and the stats endpoint

- `GET /api/customers` takes `from` and `to`, an inclusive registration-date range in
  Kampala days (`YYYY-MM-DD`). A malformed date is dropped, as every filter on this
  list is.
- `GET /api/customers/stats` (`customers.stats`) returns `{total, new_this_month,
  registered_today}` for the live book: not archived and not removed, counted by
  Kampala month and day. v1's `CustomerStats` used camelCase keys (`newThisMonth`,
  `registeredToday`); v2 responses are snake_case throughout, so the keys here are
  `new_this_month` and `registered_today`. The app's HTTP client must map them.

### Added

- **Archive, distinct from delete.** `POST /api/customers/{id}/archive` hides a
  customer from the default list (`archived=only|include` shows them) while
  keeping the record, their loans and every payment. Refused with a 409 and a
  plain sentence naming the loan while any loan is `active` or `late`. Not
  restorable, as in v1. `archived_by` comes from the authenticated identity.
  New migration `2026_11_16_000101` adds `archived_at` / `archived_by`.
- **`DELETE` is stricter.** It now also refuses (409) a customer who has any
  loan on record, pointing at archiving; deleting one with none works as before.
  An archived customer cannot be edited.
- **`GET /api/customers/{id}/figures`**: loans taken / open / late / finished,
  total lent, total paid, outstanding, penalty owed, worst days overdue, payment
  count and last payment date, derived from the `loans` and `loan_payments`
  tables (read directly; no dependency on the Loans module).
- **`GET /api/customers/districts`**: the districts the live book has customers
  in, for the list filter (v1 derives it the same way).
- **`GET /api/customers/locations`**: Uganda's administrative tree one level at
  a time, from the data file shipped in `resources/data/` (v1's own).

### Tests

- Pin what `SqlDialect` compiles for all four drivers the kernel supports.
  MySQL, PostgreSQL and SQLite are reachable from a developer machine and the
  rest of this suite runs real SQL against them; SQL Server has no native macOS
  build, so its branch previously shipped written but never executed. Asserting
  the text is not the same as proving a server accepts it and is not offered as
  that — but it does catch a swapped argument, a dropped keyword or a lock hint
  that silently became an empty string. The paging case is the sharp one:
  `LIMIT` takes the count first and `OFFSET … FETCH NEXT` takes the offset
  first, so copying the argument order across compiles to valid SQL that
  returns the wrong page.
- The test harness no longer leaks a database when a migration fails. Between
  `CREATE DATABASE` and the end of `provision()` a throw meant the method never
  returned, so no test ever held the handle `destroy()` is called on and the
  database stayed on the server. Thirty-nine had accumulated across two servers
  this way. The created name is now dropped on the way out and the original
  error re-thrown untouched; the cleanup identifies the database positively,
  from the name this scope minted, rather than matching a pattern.

## 1.0.1 — 2026-11-14

- Remove `.git-msg`, a commit-message scratch file that was staged into the
  first commit and so shipped inside v1.0.0. No code change.

## 1.0.0 — 2026-11-14

First release. Extracted from the akasente project, where it was developed as a
local plugin, into a repository of its own so it can be versioned and installed
like any other HKM plugin.

- Solves `customers.management`, owning 1 table
  (`customers`) and shipping their migrations.
- Portable across all four databases the kernel supports: MySQL, PostgreSQL,
  SQLite and SQL Server. Paging and row locking go through `SqlDialect` rather
  than being written once in whichever dialect the author had to hand; booleans
  are bound rather than written as integer literals; no statement repeats a
  named placeholder.
- Verified green on SQLite, MariaDB 13.0.2 and PostgreSQL 18.7. **SQL Server is
  written for but untested** — the development machine has no `pdo_sqlsrv` and
  no server to reach.
