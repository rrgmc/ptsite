# 25. PostgreSQL by default, MySQL still supported

- Status: Proposed
- Date: 2026-11-29
- Supersedes: MySQL as the only and development database, in [0013](0013-mysql-everywhere.md) and
  [0024](0024-mysql-8.4.md)

## Context

[0013](0013-mysql-everywhere.md) and [0024](0024-mysql-8.4.md) made MySQL the only database, because the usual
shared host offers nothing else. A site that runs on its own server, in Docker for instance, can pick its database.
PostgreSQL is the stronger choice there: stricter types, transactional schema changes (a failed migration leaves
nothing half done), and no collation surprises. Sites already on a shared host still need MySQL, and a site moving
off MySQL needs a way to bring its data.

Laravel's query builder and migrations hide most differences, but not all of them:

- PostgreSQL compares text with regard to case and accents, where MySQL's `utf8mb4_unicode_ci` ignores both.
- It has no `mediumblob`. Its binary type, `bytea`, comes back from PDO as a stream and refuses bytes that are not
  valid text unless they are sent in its hex form.
- Its identifiers hold 63 characters, one fewer than MySQL's.
- It ignores column positions (`->after()`): new columns go last.

## Decision

- **PostgreSQL is the default.** `config/database.php`, `backend/.env.example`, the example site, development and
  the end-to-end tests use it. The server is PostgreSQL 18, from `compose.yaml`.
- **MySQL stays supported.** A site sets `DB_CONNECTION=mysql`. MySQL 8.4 starts with the profile `mysql` of
  `compose.yaml` (`task db:start:mysql`).
- **The Pest suite runs on both in CI**, as two entries of one matrix. The checks that do not depend on the
  database run once, with PostgreSQL.
- **One set of migrations.** Where the databases differ, the migration asks for the driver (the images' column).
  Text that must ignore capitals and accents is compared in PHP (`NameOrder`), not in SQL. Binary columns go
  through `BinaryCast`.
- **`php artisan ptsite:copy-to-pgsql` moves a site's data** from MySQL to an empty PostgreSQL database: it makes
  the tables with the same migrations, copies every row of the site's prefix, sets the id sequences and compares
  the row counts, all in one transaction. The steps are in [databases.md](../architecture/databases.md).

## Consequences

- A new site on its own server gets PostgreSQL without choosing anything. A site on a shared host sets
  `DB_CONNECTION=mysql` in its `.env`; one that relied on the old default must now set it.
- A checkout whose `backend/.env` still says `mysql` keeps working on MySQL: `task db:start` starts MySQL for it.
- Every backend change must pass on both databases. A raw SQL fragment needs a look at both dialects.
- The backend CI job runs twice.
- The end-to-end tests run on PostgreSQL only. A screen that works there is assumed to work on MySQL, because both
  runs of the API tests pass.
- There is no copy back from PostgreSQL to MySQL.

## Alternatives considered

- **PostgreSQL only.** Shared hosts offer MySQL, and the core's deploy scripts target them.
- **MySQL by default, PostgreSQL as an option.** Development would keep testing the database a new site on its own
  server is least likely to want.
- **Separate migrations per database.** Two schemas to keep in step by hand.
- **pgloader, or a dump converted with a script.** No PHP needed, but the schema would come from MySQL's types
  (`tinyint` for booleans, `mediumblob`) instead of the migrations, and Laravel's own schema on PostgreSQL would
  differ from the copy's.
