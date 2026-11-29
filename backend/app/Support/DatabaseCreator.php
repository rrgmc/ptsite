<?php

namespace PTSite\App\Support;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Creates the configured database on the development server when it is missing, on MySQL or PostgreSQL. That
 * server keeps its data in memory (compose.yaml), so every database is gone after a restart; the tests also use
 * databases of their own.
 */
final class DatabaseCreator
{
    public static function createIfMissing(): void
    {
        $connection = config('database.default');
        $settings = config("database.connections.{$connection}");
        if (! in_array($settings['driver'], ['mysql', 'pgsql'], true)) {
            return;
        }
        $database = $settings['database'];
        if (! preg_match('/^\w+$/', $database)) {
            throw new InvalidArgumentException("Not a database name: {$database}");
        }

        // Connect without the database: selecting a missing one fails. PostgreSQL always needs one, so it
        // connects to "postgres", which every server has.
        config(["database.connections.{$connection}.database" => $settings['driver'] === 'pgsql' ? 'postgres' : null]);
        DB::purge($connection);
        try {
            $db = DB::connection($connection);
            if ($settings['driver'] === 'mysql') {
                $db->statement(
                    "create database if not exists `{$database}` character set {$settings['charset']} collate {$settings['collation']}"
                );
            } elseif ($db->selectOne('select 1 from pg_database where datname = ?', [$database]) === null) {
                // PostgreSQL has no "if not exists" here. UTF8 from template0, whatever the server's default is.
                $db->statement("create database \"{$database}\" encoding 'UTF8' template template0");
            }
        } finally {
            config(["database.connections.{$connection}.database" => $database]);
            DB::purge($connection);
        }
    }
}
