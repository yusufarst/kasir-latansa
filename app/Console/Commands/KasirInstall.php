<?php

namespace App\Console\Commands;

use App\Models\Outlet;
use App\Models\User;
use App\Support\Audit;
use App\Support\Catalog\ReferenceData;
use App\Support\Ops\SystemIdentity;
use App\Support\TemporaryPassword;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * docs/03 §10: idempotent first-run installation. Creates the outlet when none exists and the first
 * owner with a temporary password printed once (must_change_password). It never prints or
 * overwrites an existing owner. Reference data (units, payment methods, catalog counter) is added
 * here by the slices that create those tables. It also writes the database identity row
 * (system_identity, docs/09 §4): production when APP_ENV is production, otherwise disposable.
 */
class KasirInstall extends Command
{
    protected $signature = 'kasir:install
        {--outlet-code= : Outlet code, 2–6 capital letters or digits}
        {--outlet-name= : Outlet name}
        {--owner-username= : Username of the first owner}
        {--owner-name= : Display name of the first owner}';

    protected $description = 'Install Kasir Latansa: first outlet, reference data and first owner (idempotent)';

    public function handle(SystemIdentity $identity): int
    {
        $created = [];
        $password = null;

        DB::transaction(function () use (&$created, &$password, $identity): void {
            DB::statement('LOCK TABLE outlets IN EXCLUSIVE MODE');

            if (! Outlet::query()->exists()) {
                $code = Str::upper((string) ($this->option('outlet-code') ?: $this->ask('Kode outlet (2–6 huruf besar/angka)', 'LTS1')));
                $name = (string) ($this->option('outlet-name') ?: $this->ask('Nama outlet', 'Latansa'));
                if (! preg_match('/^[A-Z0-9]{2,6}$/', $code) || $name === '' || mb_strlen($name) > 80) {
                    throw new \InvalidArgumentException('Kode outlet atau nama outlet tidak valid.');
                }
                $outlet = Outlet::query()->create(['code' => $code, 'name' => $name]);
                $created[] = "outlet {$outlet->code}";
            }

            $this->installReferenceData($created);

            // docs/09 §4: the database says what it is, once and for good. A database that already holds
            // sales is never marked disposable, whatever APP_ENV says.
            $environment = app()->isProduction() || $identity->hasSales() ? SystemIdentity::PRODUCTION : SystemIdentity::DISPOSABLE;
            if ($identity->ensure($environment)) {
                $created[] = "identitas sistem ({$environment})";
            }

            if (! User::query()->where('role', 'owner')->exists()) {
                $username = Str::lower((string) ($this->option('owner-username') ?: $this->ask('Username Owner', 'owner')));
                $name = (string) ($this->option('owner-name') ?: $this->ask('Nama Owner', 'Owner'));
                if (! preg_match('/^[a-z0-9._-]{3,30}$/', $username) || $name === '' || mb_strlen($name) > 80) {
                    throw new \InvalidArgumentException('Username atau nama Owner tidak valid.');
                }
                $password = TemporaryPassword::generate(12);
                $owner = User::query()->create([
                    'name' => $name,
                    'username' => $username,
                    'role' => 'owner',
                    'password' => $password,
                    'is_active' => true,
                    'must_change_password' => true,
                ]);
                Audit::record('user.created', $owner, ['role' => 'owner', 'source' => 'kasir:install'], $owner->username, user: $owner);
                $created[] = "owner {$owner->username}";
            }
        });

        if ($created === []) {
            $this->info('Sudah terpasang. Tidak ada yang dibuat; Owner yang ada tidak diubah.');

            return self::SUCCESS;
        }

        $this->info('Dibuat: '.implode(', ', $created).'.');
        if ($password !== null) {
            $this->warn("Kata sandi sementara Owner (tampil sekali, wajib diganti saat masuk): {$password}");
        }

        return self::SUCCESS;
    }

    /** @param  list<string>  $created */
    private function installReferenceData(array &$created): void
    {
        $before = DB::table('units')->count() + DB::table('payment_methods')->count();
        ReferenceData::install();
        if (DB::table('units')->count() + DB::table('payment_methods')->count() > $before) {
            $created[] = 'satuan dan metode bayar';
        }
    }
}
