<?php

/*
 * Model ids in API paths are numbers. Text in their place matches no route, on PostgreSQL as on MySQL, instead of
 * reaching the database and failing there. A GET answers 404; another method answers 405, because the site's
 * fallback route takes every unknown GET path.
 */

use Laravel\Sanctum\Sanctum;
use PTSite\App\Models\User;

it('refuses an API path with text where a model id goes', function (string $method, string $path, int $status) {
    Sanctum::actingAs(User::factory()->admin()->create());

    $this->json($method, "/api/v1/{$path}")->assertStatus($status);
})->with([
    ['GET', 'seasons/standings', 404],
    ['GET', 'seasons/abc/nights', 404],
    ['GET', 'nights/abc', 404],
    ['GET', 'players/abc/photo', 404],
    ['PATCH', 'places/abc', 405],
    ['PATCH', 'holidays/abc', 405],
    ['DELETE', 'holiday-exceptions/abc', 405],
    ['PATCH', 'recaps/abc', 405],
    ['DELETE', 'nights/1/dashboard/rebuys/abc', 405],
]);
