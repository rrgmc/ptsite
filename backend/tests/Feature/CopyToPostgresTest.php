<?php

/*
 * ptsite:copy-to-pgsql, which moves a site from MySQL to PostgreSQL (docs/architecture/postgresql.md).
 *
 * It needs both databases: MySQL is the tests' own, and PTSITE_TEST_PGSQL_URL names a PostgreSQL server
 * (pgsql://user:password@host:5432). CI sets it in the MySQL run of the backend tests. Without it, these are skipped.
 */

use Illuminate\Support\Facades\DB;
use PTSite\App\Console\Commands\CopyToPostgres;
use PTSite\App\Models\Night;
use PTSite\App\Models\Player;
use PTSite\App\Models\PlayerImage;
use PTSite\Database\Seeders\DemoLeagueSeeder;

beforeEach(function () {
    $server = env('PTSITE_TEST_PGSQL_URL');
    if (! $server || DB::connection()->getDriverName() !== 'mysql') {
        $this->markTestSkipped('Needs the MySQL tests and PTSITE_TEST_PGSQL_URL.');
    }

    // A fresh database for each test, named after the MySQL one, so two checkouts do not share it.
    $name = DB::connection()->getDatabaseName().'_copy';
    config(['database.connections.pgsql_server' => [...config('database.connections.pgsql'), 'url' => rtrim($server, '/').'/postgres', 'prefix' => '']]);
    $admin = DB::connection('pgsql_server');
    $admin->statement("drop database if exists \"{$name}\" with (force)");
    $admin->statement("create database \"{$name}\" encoding 'UTF8' template template0");
    DB::purge('pgsql_server');

    $this->target = rtrim($server, '/')."/{$name}";
});

afterEach(function () {
    DB::purge(CopyToPostgres::CONNECTION);
});

it('copies every table of the site, rows, booleans and binary images alike, and continues the ids', function () {
    $this->seed(DemoLeagueSeeder::class);
    $player = Player::factory()->create(['nickname' => 'Bytes']);
    // Bytes that are not text: PostgreSQL refuses them unless they are sent as bytea.
    $bytes = "\x00\xff\xd8\x00binary\x00".random_bytes(64);
    PlayerImage::query()->create(['player_id' => $player->id, 'kind' => 'photo', 'mime_type' => 'image/jpeg', 'image' => $bytes]);
    Night::query()->firstOrFail()->forceFill(['is_extra' => true])->save();

    $this->artisan('ptsite:copy-to-pgsql', ['--target' => $this->target])->assertSuccessful();

    $target = DB::connection(CopyToPostgres::CONNECTION);
    expect($target->getTablePrefix())->toBe(config('ptsite.database.table_prefix'));
    foreach (['players', 'nights', 'night_results', 'seasons', 'holidays', 'users', 'player_images', 'migrations'] as $table) {
        expect($target->table($table)->count())->toBe(DB::table($table)->count(), $table);
    }
    $copied = $target->table('player_images')->where('player_id', $player->id)->value('image');
    expect(is_resource($copied) ? stream_get_contents($copied) : $copied)->toBe($bytes);
    expect($target->table('nights')->where('is_extra', true)->count())->toBe(DB::table('nights')->where('is_extra', true)->count())
        ->and(DB::table('nights')->where('is_extra', true)->count())->toBeGreaterThan(0);
    expect($target->table('migrations')->orderBy('id')->pluck('batch', 'migration')->all())
        ->toBe(DB::table('migrations')->orderBy('id')->pluck('batch', 'migration')->all());

    // A new row takes the id after the highest copied one.
    $id = $target->table('places')->insertGetId(['name' => 'Nova', 'created_at' => now(), 'updated_at' => now()]);
    expect($id)->toBe(DB::table('places')->max('id') + 1);
});

it('copies only into an empty database', function () {
    $this->seed(DemoLeagueSeeder::class);
    $this->artisan('ptsite:copy-to-pgsql', ['--target' => $this->target])->assertSuccessful();

    $this->artisan('ptsite:copy-to-pgsql', ['--target' => $this->target])
        ->expectsOutputToContain('already has this site\'s tables')
        ->assertFailed();
});

it('refuses a source with migrations it has not run', function () {
    DB::table('migrations')->where('migration', 'like', '2026_10_16_110000%')->delete();

    $this->artisan('ptsite:copy-to-pgsql', ['--target' => $this->target])
        ->expectsOutputToContain('migrations to run first')
        ->assertFailed();

    // Nothing was made in the target.
    $empty = DB::connection(CopyToPostgres::CONNECTION)->getSchemaBuilder()->getTableListing();
    expect($empty)->toBe([]);
});

it('asks for the PostgreSQL database when none is given', function () {
    $this->artisan('ptsite:copy-to-pgsql')->expectsOutputToContain('--target=')->assertFailed();
});
