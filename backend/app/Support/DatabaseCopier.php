<?php

namespace PTSite\App\Support;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Artisan;
use RuntimeException;

/**
 * Copies a site's whole database from MySQL to an empty PostgreSQL database (docs/architecture/postgresql.md).
 *
 * The target gets its tables from the same migrations as the source, so both have the same schema; then every row
 * is copied, table by table, parents before the tables that point to them. Booleans and binary columns are turned
 * into what PostgreSQL takes, the id sequences continue after the copied ids, and the row counts are compared.
 * Only the tables of the source's prefix are copied, so two sites sharing one MySQL database can move one at a time.
 */
final class DatabaseCopier
{
    private const ROWS_PER_INSERT = 200;

    /** @param  Closure(string, int): void  $report  Called after each table, with its name and its rows. */
    public function __construct(
        private readonly Connection $source,
        private readonly Connection $target,
        private readonly Closure $report,
    ) {}

    /** @return array<string, int> The rows copied, by table. */
    public function copy(): array
    {
        $this->checkSource();
        $this->checkTargetIsEmpty();

        $copied = [];
        // One transaction on each side: the source is read as it was at the start (InnoDB keeps the snapshot of a
        // transaction's first read). PostgreSQL makes tables inside a transaction too, so a failure leaves the
        // target as empty as it was, and the copy can simply run again.
        $this->source->beginTransaction();
        $this->target->beginTransaction();
        try {
            Artisan::call('migrate', ['--database' => $this->target->getName(), '--force' => true]);
            $tables = $this->tablesInOrder();
            // Some migrations add rows (the holiday table), and the migrations table lists the migrations with
            // new batches. The source has all of these rows as they are now, so they are copied instead.
            $prefix = $this->target->getTablePrefix();
            $this->target->statement('truncate table '.implode(', ', array_map(fn ($t) => '"'.$prefix.$t.'"', $tables)).' restart identity');

            foreach ($tables as $table) {
                $copied[$table] = $this->copyTable($table);
                ($this->report)($table, $copied[$table]);
            }
            $this->continueSequences(array_keys($copied));
            $this->checkCounts($copied);
            $this->target->commit();
        } catch (\Throwable $e) {
            $this->target->rollBack();
            throw $e;
        } finally {
            $this->source->rollBack();
        }

        return $copied;
    }

    private function checkSource(): void
    {
        if (! in_array($this->source->getDriverName(), ['mysql', 'mariadb'], true)) {
            throw new RuntimeException("The source database must be MySQL, not {$this->source->getDriverName()}.");
        }
        if ($this->target->getDriverName() !== 'pgsql') {
            throw new RuntimeException("The target database must be PostgreSQL, not {$this->target->getDriverName()}.");
        }
        $migrations = config('database.migrations.table');
        if (! $this->source->getSchemaBuilder()->hasTable($migrations)) {
            throw new RuntimeException('The source database has no tables of this site. Check DB_DATABASE and DB_TABLE_PREFIX.');
        }
        // The target is made from the migrations on disk, so the source must have run every one of them.
        $migrator = app('migrator');
        $files = array_keys($migrator->getMigrationFiles(array_merge($migrator->paths(), [database_path('migrations')])));
        $ran = $this->source->table($migrations)->pluck('migration')->all();
        $pending = array_diff($files, $ran);
        if ($pending !== []) {
            throw new RuntimeException('The source database has migrations to run first (php artisan migrate): '.implode(', ', $pending));
        }
    }

    private function checkTargetIsEmpty(): void
    {
        if ($this->target->getSchemaBuilder()->hasTable(config('database.migrations.table'))) {
            throw new RuntimeException("The target database already has this site's tables. Copy only into an empty database.");
        }
    }

    /**
     * The target's tables of this site, each after the tables its foreign keys point to.
     *
     * @return list<string> Names without the prefix.
     */
    private function tablesInOrder(): array
    {
        $prefix = $this->target->getTablePrefix();
        $schema = $this->target->getSchemaBuilder();
        $tables = [];
        foreach ($schema->getTableListing(schemaQualified: false) as $name) {
            if (str_starts_with($name, $prefix)) {
                $tables[] = substr($name, strlen($prefix));
            }
        }
        sort($tables);

        $parents = [];
        foreach ($tables as $table) {
            $parents[$table] = [];
            foreach ($schema->getForeignKeys($table) as $key) {
                $parent = substr($key['foreign_table'], strlen($prefix));
                if ($parent !== $table) {
                    $parents[$table][] = $parent;
                }
            }
        }

        $ordered = [];
        while ($parents !== []) {
            $ready = array_keys(array_filter($parents, fn (array $p) => array_diff($p, $ordered) === []));
            if ($ready === []) {
                throw new RuntimeException('These tables point to each other, so no order can copy them: '.implode(', ', array_keys($parents)));
            }
            foreach ($ready as $table) {
                $ordered[] = $table;
                unset($parents[$table]);
            }
        }

        return $ordered;
    }

    private function copyTable(string $table): int
    {
        $columns = $this->target->getSchemaBuilder()->getColumns($table);
        $names = array_column($columns, 'name');
        $types = array_column($columns, 'type_name', 'name');
        // A table with a self-reference (a parent row in the same table) must keep its rows in id order.
        $order = in_array('id', $names, true) ? 'id' : $names[0];

        $count = 0;
        $this->source->table($table)->select($names)->orderBy($order)->chunk(self::ROWS_PER_INSERT, function ($rows) use ($table, $types, &$count) {
            $insert = [];
            foreach ($rows as $row) {
                $values = [];
                foreach ((array) $row as $column => $value) {
                    $values[$column] = $this->convert($types[$column], $value);
                }
                $insert[] = $values;
            }
            $this->target->table($table)->insert($insert);
            $count += count($insert);
        });

        return $count;
    }

    /** A value read from MySQL, as PostgreSQL takes it for a column of the given type. */
    private function convert(string $type, mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }

        return match ($type) {
            // MySQL keeps booleans as 0 and 1.
            'bool' => (bool) $value ? 'true' : 'false',
            'bytea' => BinaryCast::forDriver('pgsql', $value),
            default => $value,
        };
    }

    /**
     * The copied rows keep their ids, which leaves each id sequence at its start. Set it after the highest id, so
     * the next new row does not collide with a copied one.
     *
     * @param  list<string>  $tables
     */
    private function continueSequences(array $tables): void
    {
        $prefix = $this->target->getTablePrefix();
        foreach ($tables as $table) {
            foreach ($this->target->getSchemaBuilder()->getColumns($table) as $column) {
                if (! $column['auto_increment']) {
                    continue;
                }
                $quotedTable = '"'.$prefix.$table.'"';
                $quotedColumn = '"'.$column['name'].'"';
                $this->target->select(
                    "select setval(pg_get_serial_sequence(?, ?), coalesce(max({$quotedColumn}), 0) + 1, false) from {$quotedTable}",
                    [$quotedTable, $column['name']]
                );
            }
        }
    }

    /** @param  array<string, int>  $copied */
    private function checkCounts(array $copied): void
    {
        foreach ($copied as $table => $count) {
            $source = $this->source->table($table)->count();
            $target = $this->target->table($table)->count();
            if ($source !== $count || $target !== $count) {
                throw new RuntimeException("Table {$table}: {$source} rows in MySQL, {$target} copied. Nothing was kept.");
            }
        }
    }
}
