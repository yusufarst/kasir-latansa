<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Synthetic demo data for the preview Codespace (docs/06 §2). Fictional people only; it refuses to
 * run in production (FT-OPS-01). Each slice adds its own demo records here.
 */
class DemoSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('DemoSeeder tidak boleh dijalankan di production.');
        }

        $plain = (string) (config('kasir.demo_password') ?: Str::password(14, symbols: false));
        $password = Hash::make($plain);
        foreach ([
            ['owner1', 'Rina Pemilik', 'owner'],
            ['admin1', 'Dimas Operasional', 'admin'],
            ['kasir1', 'Sari Kasir', 'cashier'],
            ['kasir2', 'Bayu Kasir', 'cashier'],
        ] as [$username, $name, $role]) {
            User::query()->updateOrCreate(
                ['username' => $username],
                ['name' => $name, 'role' => $role, 'password' => $password, 'is_active' => true, 'must_change_password' => false],
            );
        }

        $this->command?->info("Akun demo: owner1, admin1, kasir1, kasir2. Kata sandi: $plain");
    }
}
