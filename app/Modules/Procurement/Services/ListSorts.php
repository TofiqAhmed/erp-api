<?php

namespace App\Modules\Procurement\Services;

use Illuminate\Database\Eloquent\Builder;
use Spatie\QueryBuilder\AllowedSort;

/** What the lists' own sorts share. */
class ListSorts
{
    /**
     * Sorts by SQL expressions, the next one deciding between equals. A row
     * with nothing in the column (null) comes last either way.
     */
    public static function blanksLast(string $name, string ...$expressions): AllowedSort
    {
        return AllowedSort::callback($name, function (Builder $query, bool $descending) use ($expressions) {
            foreach ($expressions as $expression) {
                self::orderBlanksLast($query, $expression, $descending);
            }
        });
    }

    public static function orderBlanksLast(Builder $query, string $expression, bool $descending): void
    {
        $query->orderByRaw("{$expression} is null")
            ->orderByRaw($expression.' '.self::direction($descending));
    }

    /**
     * Sorts by a column of set values in the order given, not by their names.
     *
     * @param  list<string>  $values
     */
    public static function inOrder(string $name, string $column, array $values): AllowedSort
    {
        return AllowedSort::callback($name, fn (Builder $query, bool $descending) => $query->orderByRaw(
            "case {$column} "
                .implode(' ', array_map(fn (int $place) => "when ? then {$place}", array_keys($values)))
                .' end '.self::direction($descending),
            $values,
        ));
    }

    /**
     * SQL that puts rows in the order of figures worked out in PHP: the place
     * of each id's figure among them all, null without one.
     *
     * @param  array<int, int|float>  $figures  by id
     */
    public static function lookup(string $column, array $figures): string
    {
        asort($figures);

        $places = [];
        $previous = null;
        foreach ($figures as $id => $figure) {
            if ($previous === null || $figure !== $previous) {
                $places[] = [];
            }
            $places[array_key_last($places)][] = (int) $id;
            $previous = $figure;
        }

        // The "when null" keeps this valid SQL where there are no figures.
        $cases = 'when null then 0';
        foreach ($places as $place => $ids) {
            $cases .= " when {$column} in (".implode(',', $ids).") then {$place}";
        }

        return "(case {$cases} end)";
    }

    public static function direction(bool $descending): string
    {
        return $descending ? 'desc' : 'asc';
    }
}
