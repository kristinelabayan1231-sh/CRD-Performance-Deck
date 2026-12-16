<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;

/**
 * Leaves out of an upsert the rows that are already saved exactly as they are, so a sync that sees the same order again
 * doesn't rewrite it (and move its updated_at). Rewriting unchanged rows was most of the database's writes on Railway
 * (millions of updates on a few hundred thousand orders), and kept updated_at from meaning "this changed".
 *
 * Values are compared as saved: numbers by value (899 = "899.00"), true = 1, JSON by content (key order and spacing
 * aside), everything else as text. Any doubt counts as changed, so at worst a row is written as before.
 */
class ChangedRows
{
    /**
     * The rows of $rows that are new or differ from the saved row in any of $columns.
     *
     * @param  class-string<Model>  $model
     * @param  list<array<string, mixed>>  $rows
     * @param  list<string>  $columns
     * @return list<array<string, mixed>>
     */
    public static function only(string $model, array $rows, string $key, array $columns): array
    {
        if ($rows === []) {
            return [];
        }

        $saved = $model::query()->toBase()
            ->whereIn($key, array_map(fn (array $row) => $row[$key], $rows))
            ->get([$key, ...$columns])
            ->keyBy(fn (object $row) => (string) $row->{$key});

        return array_values(array_filter($rows, function (array $row) use ($saved, $key, $columns) {
            $before = $saved->get((string) $row[$key]);
            if ($before === null) {
                return true;
            }

            foreach ($columns as $column) {
                if (! array_key_exists($column, $row) || ! self::same($row[$column], $before->{$column})) {
                    return true;
                }
            }

            return false;
        }));
    }

    /**
     * Whether a value to save equals the saved one.
     */
    public static function same(mixed $new, mixed $saved): bool
    {
        $new = is_bool($new) ? (int) $new : $new;
        $saved = is_bool($saved) ? (int) $saved : $saved;

        if ($new === null || $saved === null) {
            return $new === $saved;
        }

        if (is_array($new) || self::looksLikeJson($new)) {
            $newData = is_array($new) ? $new : json_decode($new, true);
            $savedData = is_array($saved) ? $saved : (is_string($saved) ? json_decode($saved, true) : null);

            return $newData !== null && $savedData !== null && self::sorted($newData) === self::sorted($savedData);
        }

        // Numbers by value when either side isn't plain text or carries decimals (899 vs "899.00"); text such as
        // phone numbers stays text, so "0917…" and "917…" stay different.
        if (is_numeric($new) && is_numeric($saved)
            && (! is_string($new) || ! is_string($saved) || str_contains($new, '.') || str_contains($saved, '.'))) {
            return round((float) $new, 6) === round((float) $saved, 6);
        }

        return (string) $new === (string) $saved;
    }

    private static function looksLikeJson(mixed $value): bool
    {
        return is_string($value) && $value !== '' && in_array($value[0], ['[', '{'], true);
    }

    /**
     * JSON data with object keys in order, at every level (lists keep their order).
     */
    private static function sorted(mixed $data): mixed
    {
        if (! is_array($data)) {
            return $data;
        }

        $data = array_map(self::sorted(...), $data);
        if (! array_is_list($data)) {
            ksort($data);
        }

        return $data;
    }
}
