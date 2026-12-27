<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/** Updates many rows, each with values of its own, in few statements. */
final class BulkUpdate
{
    /** SQLite and PostgreSQL limit the bound values of one statement. */
    private const CHUNK = 100;

    /**
     * @param  array<int, array<string, mixed>>  $values  by id; the same columns for all, as they are in the database
     */
    public static function rows(string $table, array $values): void
    {
        foreach (array_chunk($values, self::CHUNK, true) as $chunk) {
            [$set, $bindings] = [[], []];

            foreach (array_keys($chunk[array_key_first($chunk)]) as $column) {
                $set[] = "{$column} = case id".str_repeat(' when ? then ?', count($chunk))." else {$column} end";

                foreach ($chunk as $id => $row) {
                    array_push($bindings, $id, $row[$column]);
                }
            }

            $ids = array_keys($chunk);
            DB::update("update {$table} set ".implode(', ', $set).' where id in ('.implode(', ', array_fill(0, count($ids), '?')).')', [...$bindings, ...$ids]);
        }
    }
}
