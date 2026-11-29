<?php

namespace PTSite\App\Support;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * Bytes in a binary column, the same on MySQL and PostgreSQL. MySQL takes and gives them as a string. PostgreSQL's
 * bytea gives a stream, and refuses bytes that are not valid text unless they come in its hex form ("\x…").
 */
final class BinaryCast implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return is_resource($value) ? stream_get_contents($value) : $value;
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return self::forDriver($model->getConnection()->getDriverName(), $value);
    }

    /** The value to send to a database of the given driver. */
    public static function forDriver(string $driver, mixed $value): ?string
    {
        if (is_resource($value)) {
            $value = stream_get_contents($value);
        }
        if ($value === null || $driver !== 'pgsql') {
            return $value;
        }

        return '\\x'.bin2hex($value);
    }
}
