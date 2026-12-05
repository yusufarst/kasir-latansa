<?php

namespace App\Support\Catalog;

use Illuminate\Support\Facades\DB;

/** Reference data of docs/03 §10, inserted once and never overwritten (kasir:install, DemoSeeder). */
final class ReferenceData
{
    /** @var list<array{0: string, 1: string, 2: bool}> */
    public const UNITS = [
        ['pcs', 'Pcs', false], ['rim', 'Rim', false], ['pak', 'Pak', false], ['ktk', 'Kotak', false],
        ['lsn', 'Lusin', false], ['btl', 'Botol', false], ['rol', 'Rol', false], ['lbr', 'Lembar', false],
        ['m', 'Meter', true],
    ];

    /** @var list<array{0: string, 1: string}> */
    public const PAYMENT_METHODS = [
        ['Tunai', 'cash'], ['QRIS', 'noncash'], ['Transfer', 'noncash'], ['Debit', 'noncash'], ['Kartu kredit', 'noncash'],
    ];

    public static function install(): void
    {
        $now = now();
        foreach (self::UNITS as [$code, $name, $decimal]) {
            DB::table('units')->insertOrIgnore(['code' => $code, 'name' => $name, 'allows_decimal' => $decimal, 'created_at' => $now, 'updated_at' => $now]);
        }
        foreach (self::PAYMENT_METHODS as $i => [$name, $kind]) {
            DB::table('payment_methods')->insertOrIgnore(['name' => $name, 'kind' => $kind, 'sort_order' => $i, 'created_at' => $now, 'updated_at' => $now]);
        }
        DB::table('system_counters')->insertOrIgnore(['name' => 'catalog', 'value' => 1]);
    }
}
