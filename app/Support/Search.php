<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;

/**
 * The one place user-typed search text is turned into a SQL LIKE condition.
 *
 * SQL injection: the term is always sent to the database as a *bound parameter*
 * (`LIKE ?`), never concatenated into the SQL text, so `'; DROP TABLE products; --`
 * is just an odd-looking string to look for.
 *
 * Wildcard abuse: `%` and `_` are special inside LIKE. A bound parameter does not stop
 * a user typing `%%%%%%` or `_______` to force slow full scans or to match more than
 * they should, so they are escaped and matched literally (ESCAPE '!').
 *
 * Column names cannot be bound parameters. They must only ever come from code
 * (string literals in scopes), never from request input.
 */
final class Search
{
    /** Longest search term we will use; anything beyond is cut off. */
    public const MAX_LENGTH = 100;

    /**
     * Normalise anything a request can contain (string, array, null) into a trimmed string.
     * `?search[]=x` arrives as an array and must not cause a TypeError (HTTP 500).
     */
    public static function clean(mixed $term): string
    {
        if (!is_scalar($term)) {
            return '';
        }

        return mb_substr(trim((string) $term), 0, self::MAX_LENGTH);
    }

    /** `100%_off!` -> `100!%!_off!!` so %, _ and the escape character itself are literal. */
    public static function escapeLike(string $term): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term);
    }

    /** The bound value for a "contains" search: `%term%` with wildcards neutralised. */
    public static function contains(mixed $term): string
    {
        return '%' . self::escapeLike(self::clean($term)) . '%';
    }

    /**
     * Add `AND/OR <column> LIKE ? ESCAPE '!'` to the query. The search text travels only
     * in the bindings array. Works on MySQL and SQLite (the test database).
     *
     * @param string $column A column name written in code, e.g. 'name' (never request input).
     */
    public static function whereLike(Builder $query, string $column, mixed $term, string $boolean = 'and'): Builder
    {
        $wrapped = $query->getQuery()->getGrammar()->wrap($column);

        return $query->whereRaw("{$wrapped} LIKE ? ESCAPE '!'", [self::contains($term)], $boolean);
    }

    public static function orWhereLike(Builder $query, string $column, mixed $term): Builder
    {
        return self::whereLike($query, $column, $term, 'or');
    }
}
