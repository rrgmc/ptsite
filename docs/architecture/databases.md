# Databases

A site uses PostgreSQL unless it sets `DB_CONNECTION=mysql`. Both are tested in CI. The reasons are in
[0025](../decisions/0025-postgresql-by-default.md); the MySQL version in [0024](../decisions/0024-mysql-8.4.md).

## Settings

In the site's backend `.env`, for PostgreSQL (PHP needs `pdo_pgsql`):

```dotenv
DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=ptsite
DB_USERNAME=ptsite
DB_PASSWORD=…
DB_TABLE_PREFIX=
```

For MySQL (PHP needs `pdo_mysql`): `DB_CONNECTION=mysql` and `DB_PORT=3306`, with the server's user. A site on a
shared host uses MySQL, from cPanel ([deployment.md](deployment.md)).

`DB_DATABASE`, its suffix and `DB_TABLE_PREFIX` work the same on both. A PostgreSQL database must use the `UTF8`
encoding, a MySQL one `utf8mb4`. On a development machine, `php artisan ptsite:prepare-database` makes it.

## Development and tests

`compose.yaml` runs PostgreSQL 18 on `127.0.0.1:5432` (`PTSITE_PGSQL_PORT`), user `postgres`, password
`postgres`. MySQL 8.4 is in the profile `mysql`, on `127.0.0.1:3306` (`PTSITE_DB_PORT`), user `root`, password
`root`. Both keep their data in memory ([overview.md](overview.md), "Development database").

- `task db:start` starts PostgreSQL, and MySQL too when `backend/.env` says `DB_CONNECTION=mysql`.
- `task test:backend` runs the Pest suite on the database of `backend/.env`.
- `task test:backend:mysql` runs it on MySQL, with the tests of `ptsite:copy-to-pgsql`. Those need both servers,
  so they run only when the tests are on MySQL and `PTSITE_TEST_PGSQL_URL` names a PostgreSQL server, such as
  `pgsql://postgres:postgres@127.0.0.1:5432`. The task and CI set it.

Code that must behave the same on both:

- Compare text that ignores capitals and accents in PHP with `NameOrder` (`contains`, `compare`), not in SQL:
  MySQL's collation ignores both, PostgreSQL heeds both.
- Give a binary column the cast `BinaryCast`.
- In a migration, ask `Schema::getConnection()->getDriverName()` where the two need different column types.
- Do not count on column positions: `->after()` does nothing on PostgreSQL.
- Keep key names within 63 characters, PostgreSQL's limit (`TablePrefix`).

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
