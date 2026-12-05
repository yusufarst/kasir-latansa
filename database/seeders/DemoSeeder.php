<?php

namespace Database\Seeders;

use App\Models\Outlet;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Synthetic demo data for CI and the preview Codespace (docs/06 §2, COMMON-STANDARD §12.6).
 * Fictional people only; refuses production (FT-OPS-01). The password and PIN come from
 * DEMO_PASSWORD / DEMO_PIN, otherwise they are generated for this run and printed. Later slices add
 * their own demo records here.
 */
class DemoSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('DemoSeeder tidak boleh dijalankan di production.');
        }

        $plain = (string) (config('kasir.demo_password') ?: Str::password(14, symbols: false));
        $pin = (string) (config('kasir.demo_pin') ?: str_pad((string) random_int(100000, 999999), 6, '0'));
        $password = Hash::make($plain);
        $pinHash = Hash::make($pin);

        $lts1 = Outlet::query()->firstOrCreate(['code' => 'LTS1'], ['name' => 'Latansa Toko Utama', 'allow_negative_stock' => false]);
        $lts2 = Outlet::query()->firstOrCreate(['code' => 'LTS2'], ['name' => 'Latansa Cabang Demo', 'allow_negative_stock' => false]);

        foreach ([
            ['owner1', 'Rina Pemilik', 'owner', [], true],
            ['admin1', 'Dimas Operasional', 'admin', [$lts1->id], true],
            ['admin_nopin', 'Tari Operasional', 'admin', [$lts1->id], false],
            ['kasir1', 'Sari Kasir', 'cashier', [$lts1->id], false],
            ['kasir2', 'Bayu Kasir', 'cashier', [$lts1->id], false],
            ['kasir_lts2', 'Wulan Kasir', 'cashier', [$lts2->id], false],
        ] as [$username, $name, $role, $outlets, $withPin]) {
            $user = User::query()->updateOrCreate(['username' => $username], [
                'name' => $name, 'role' => $role, 'password' => $password, 'is_active' => true, 'must_change_password' => false,
            ]);
            $user->forceFill(['pin_hash' => $withPin ? $pinHash : null])->saveQuietly();
            $user->outlets()->sync($outlets);
        }

        $this->command?->info("Akun demo: owner1, admin1, admin_nopin, kasir1, kasir2, kasir_lts2. Kata sandi: $plain. PIN owner1/admin1: $pin");
    }
}
