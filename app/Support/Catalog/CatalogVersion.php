<?php

namespace App\Support\Catalog;

use Illuminate\Support\Facades\DB;

/** The catalog version stamp (docs/03 §3.2, docs/04 §9.9): bumped in every catalog-changing transaction. */
final class CatalogVersion
{
    public static function current(): int
    {
        return (int) DB::table('system_counters')->where('name', 'catalog')->value('value');
    }

    /** Call inside the transaction that changes the catalog; the row lock orders concurrent writers. */
    public static function bump(): int
    {
        return (int) DB::selectOne("UPDATE system_counters SET value = value + 1 WHERE name = 'catalog' RETURNING value")->value;
    }
}
