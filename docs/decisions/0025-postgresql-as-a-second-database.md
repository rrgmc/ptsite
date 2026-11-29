# 25. PostgreSQL as a second database

- Status: Proposed
- Date: 2026-11-29

## Context

[0013](0013-mysql-everywhere.md) and [0024](0024-mysql-8.4.md) made MySQL the only database, because the usual
shared host offers nothing else. A site that runs on its own server, in Docker for instance, can pick its database,
and may prefer PostgreSQL. Such a site needs the core to work on PostgreSQL, and a
way to move its data there from MySQL.

Laravel's query builder and migrations hide most differences, but not all of them:

- PostgreSQL compares text with regard to case, so a plain `like` search heeds capitals.
- It has no `mediumblob`. Its binary type, `bytea`, comes back from PDO as a stream and refuses bytes that are not
  valid text unless they are sent in its hex form.
- Its identifiers hold 63 characters, one fewer than MySQL's.
- It ignores column positions (`->after()`): new columns go last.

## Decision

- **A site chooses MySQL or PostgreSQL** with `DB_CONNECTION` (`mysql` or `pgsql`). MySQL stays the default and
  the database of development and the end-to-end tests.
- **The Pest suite runs on both in CI**, as two entries of one matrix. The server is PostgreSQL 18, from the
  profile `pgsql` of `compose.yaml`; it does not start unless asked for (`task db:start:pgsql`).
- **One set of migrations.** Where the databases differ, the migration asks for the driver (the images' column).
  Queries use builder methods that work on both (`whereLike` ignores case everywhere). Binary columns go through
  `BinaryCast`.
- **`php artisan ptsite:copy-to-pgsql` moves a site's data** from MySQL to an empty PostgreSQL database: it makes
  the tables with the same migrations, copies every row of the site's prefix, sets the id sequences and compares
  the row counts, all in one transaction. The steps are in
  [postgresql.md](../architecture/postgresql.md).

## Consequences

- A site on its own server may use PostgreSQL, and move to it with one command and a short downtime.
- Every backend change must pass on both databases. A raw SQL fragment needs a look at both dialects.
- The backend CI job runs twice. The PostgreSQL run skips what does not depend on the database (style, images,
  the API spec).
- The end-to-end tests run on MySQL only. A screen that worked on MySQL is assumed to work on PostgreSQL, because
  both runs of the API tests pass.
- There is no copy back from PostgreSQL to MySQL.

## Alternatives considered

- **PostgreSQL only.** Shared hosts offer MySQL, and the core's deploy scripts target them.
- **Separate migrations per database.** Two schemas to keep in step by hand.
- **pgloader, or a dump converted with a script.** No PHP needed, but the schema would come from MySQL's types
  (`tinyint` for booleans, `mediumblob`) instead of the migrations, and Laravel's own schema on PostgreSQL would
  differ from the copy's.
