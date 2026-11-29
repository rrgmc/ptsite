<?php

namespace PTSite\App\Queries;

use Closure;
use Illuminate\Support\Collection;
use PTSite\Domain\Shared\NameOrder;

/**
 * Sorts a list for display by name, ignoring capitals and accents (NameOrder), optionally with a group first; and
 * searches it the same way.
 */
final class SortByName
{
    /**
     * The items one of whose names holds the search text, ignoring capitals and accents. In PHP, not SQL, so every
     * database finds the same (MySQL's collation ignores accents, PostgreSQL heeds them).
     *
     * @template T
     *
     * @param  Collection<int, T>  $items
     * @param  Closure(T): list<?string>  $names
     * @return Collection<int, T>
     */
    public static function search(Collection $items, Closure $names, string $search): Collection
    {
        return $items->filter(fn ($item) => collect($names($item))->contains(fn (?string $name) => NameOrder::contains((string) $name, $search)));
    }

    /**
     * @template T
     *
     * @param  Collection<int, T>  $items
     * @param  Closure(T): string  $name
     * @param  (Closure(T): bool)|null  $first  items for which this is true come first, for example active players
     * @return Collection<int, T>
     */
    public static function sort(Collection $items, Closure $name, ?Closure $first = null): Collection
    {
        return $items
            ->sort(fn ($a, $b) => ($first ? ! $first($a) <=> ! $first($b) : 0) ?: NameOrder::compare($name($a), $name($b)))
            ->values();
    }
}
