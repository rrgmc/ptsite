# PostgreSQL

A site uses MySQL unless it chooses PostgreSQL. Both are tested in CI. The reasons are in
[0025](../decisions/0025-postgresql-as-a-second-database.md).

## Running a site on PostgreSQL

PHP needs the `pdo_pgsql` extension. In the site's backend `.env`:

```dotenv
DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=ptsite
DB_USERNAME=ptsite
DB_PASSWORD=…
DB_TABLE_PREFIX=
```

`DB_DATABASE`, its suffix and `DB_TABLE_PREFIX` work as on MySQL. The database must exist and use the `UTF8`
encoding. On a development machine, `php artisan ptsite:prepare-database` makes it.

## Development and tests

`compose.yaml` has a PostgreSQL 18 server in the profile `pgsql`, with its data in memory like MySQL's, on
`127.0.0.1:5432` (`PTSITE_PGSQL_PORT`), user `postgres`, password `postgres`.

- `task db:start:pgsql` starts it next to MySQL.
- `task test:backend:pgsql` runs the Pest suite on it.
- The tests of `ptsite:copy-to-pgsql` run in the MySQL suite when `PTSITE_TEST_PGSQL_URL` names a PostgreSQL
  server, such as `pgsql://postgres:postgres@127.0.0.1:5432`. CI sets it.

Code that must behave the same on both:

- Search text with `whereLike` (it ignores case on both), not `where(…, 'like', …)`.
- Give a binary column the cast `BinaryCast`.
- In a migration, ask `Schema::getConnection()->getDriverName()` where the two need different column types.
- Do not count on column positions: `->after()` does nothing on PostgreSQL.
- Sort lists of names in PHP (`NameOrder`), as already done for MySQL.

## Moving a site from MySQL to PostgreSQL

`php artisan ptsite:copy-to-pgsql` copies the site's MySQL database, the one in `.env`, into an empty PostgreSQL
database:

1. It checks that MySQL has run every migration and that the PostgreSQL database has none of the site's tables.
2. It makes the tables in PostgreSQL with the same migrations.
3. It copies every table of the site's prefix, parents first, with the booleans and binary images converted, and
   the migrations table as it is in MySQL.
4. It sets each id sequence after the highest copied id, and compares the row counts of every table.

Everything in PostgreSQL happens in one transaction: if any step fails, the database is left empty and the copy can
run again. MySQL is only read.

Steps:

1. Make the empty PostgreSQL database and its user, with the `UTF8` encoding.
2. Put the site in maintenance mode (`php artisan down`), so nothing changes during the copy.
3. With the MySQL settings still in `.env`, run the copy. The URL can be in the environment, to keep the password
   out of the shell's history:

   ```sh
   PTSITE_COPY_TARGET_URL='pgsql://ptsite:…@127.0.0.1:5432/ptsite' php artisan ptsite:copy-to-pgsql
   ```

   `--target=<url>` gives the URL on the command line instead. `--target-prefix=` gives PostgreSQL another table
   prefix than MySQL's.
4. Point `.env` at PostgreSQL (above), run `php artisan config:clear` if the configuration is cached, then
   `php artisan ptsite:verify`.
5. `php artisan up`. Keep the MySQL database until the site has run well on PostgreSQL for a while.

Two sites that share one MySQL database with different prefixes move one at a time: each copy takes only its own
prefix's tables.
