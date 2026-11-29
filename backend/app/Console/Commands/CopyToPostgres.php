<?php

namespace PTSite\App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use PTSite\App\Support\DatabaseCopier;
use PTSite\App\Support\TablePrefix;
use RuntimeException;

/**
 * Moves a site from MySQL to PostgreSQL: run it with the site's MySQL settings in .env, then switch .env to the
 * PostgreSQL database. The steps are in docs/architecture/postgresql.md.
 */
class CopyToPostgres extends Command
{
    /** The name of the connection made for the target database. */
    public const CONNECTION = 'ptsite_copy_target';

    protected $signature = 'ptsite:copy-to-pgsql
        {--target= : The empty PostgreSQL database, as a URL: pgsql://user:password@host:5432/name. Default: PTSITE_COPY_TARGET_URL}
        {--target-prefix= : The table prefix in PostgreSQL. Default: the same as in MySQL (DB_TABLE_PREFIX)}';

    protected $description = 'Copy this site\'s MySQL database into an empty PostgreSQL database';

    public function handle(): int
    {
        // The URL may hold a password, so it can come from the environment and stay out of the shell's history.
        $url = $this->option('target') ?: env('PTSITE_COPY_TARGET_URL');
        if (! $url) {
            $this->error('Give the PostgreSQL database with --target=pgsql://user:password@host:5432/name, or in PTSITE_COPY_TARGET_URL.');

            return self::FAILURE;
        }
        $prefix = $this->option('target-prefix') ?? config('ptsite.database.table_prefix');
        TablePrefix::assertValid($prefix);

        config(['database.connections.'.self::CONNECTION => [
            ...config('database.connections.pgsql'),
            'url' => $url,
            'prefix' => $prefix,
        ]]);
        DB::purge(self::CONNECTION);

        $source = DB::connection();
        $target = DB::connection(self::CONNECTION);
        $this->info("Copying {$source->getDatabaseName()} (MySQL) to {$target->getDatabaseName()} (PostgreSQL).");

        $copier = new DatabaseCopier($source, $target, fn (string $table, int $rows) => $this->line(sprintf('  %-40s %8d rows', $table, $rows)));
        try {
            $copied = $copier->copy();
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf('Copied %d rows in %d tables. Now point DB_CONNECTION and the DB_* settings at PostgreSQL.', array_sum($copied), count($copied)));

        return self::SUCCESS;
    }
}
