<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\ProductPack;
use App\Models\User;
use App\Support\Catalog\ReferenceData;
use App\Support\Ops\DestructiveGuard;
use App\Support\Ops\SystemIdentity;
use App\Support\Stock\Receiving;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Synthetic demo data for CI and the preview Codespace (docs/06 §2, COMMON-STANDARD §12.6).
 * Fictional people only; refuses production (FT-OPS-01) and any database that says production or holds
 * a sale (FT-DB-02), and marks its database `disposable`. The password and PIN come from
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
        // docs/09 §4: a database that says production, or holds any sale, is refused whatever APP_ENV says.
        if (($refusal = app(DestructiveGuard::class)->seedRefusal('DemoSeeder')) !== null) {
            throw new RuntimeException($refusal);
        }
        app(SystemIdentity::class)->ensure(SystemIdentity::DISPOSABLE);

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

        ReferenceData::install();
        $admin = User::query()->where('username', 'admin1')->firstOrFail();
        $this->seedCatalog($admin->id);
        $this->seedStock($admin, $lts1);

        $this->command?->info("Akun demo: owner1, admin1, admin_nopin, kasir1, kasir2, kasir_lts2. Kata sandi: $plain. PIN owner1/admin1: $pin");
    }

    /**
     * Opening stock through one posted receiving document, so the ledger is consistent (docs/06 §2):
     * P000005 has only 2 pcs (the "stok tidak cukup" path), P000009 none, P000006 is untracked.
     */
    private function seedStock(User $admin, Outlet $outlet): void
    {
        if (DB::table('stock_documents')->exists()) {
            return;
        }
        $ids = Product::query()->pluck('id', 'code');
        $lines = [];
        foreach ([
            'P000001' => [40, 48000], 'P000002' => [30, 51000], 'P000003' => [200, 3000], 'P000004' => [150, 1800],
            'P000005' => [2, 7000], 'P000007' => [100, 2800], 'P000008' => [80, 2200], 'P000010' => [50, 1500],
        ] as $code => [$qty, $cost]) {
            $lines[] = ['product_id' => $ids[$code], 'entered_qty_milli' => $qty * 1000, 'unit_cost' => $cost];
        }
        DB::transaction(fn () => Receiving::post($admin, $outlet, $lines, ['supplier_name' => 'CV Contoh Grosir', 'note' => 'Stok awal demo']));
    }

    /** Synthetic stationery catalog (docs/06 §2): no stock here, stock arrives through stock documents. */
    private function seedCatalog(int $userId): void
    {
        $units = DB::table('units')->pluck('id', 'code');
        $categories = [];
        foreach (['Kertas', 'Alat Tulis', 'Map & Arsip', 'Perlengkapan Toko'] as $name) {
            $categories[$name] = Category::query()->firstOrCreate(['name' => $name])->id;
        }

        foreach ([
            ['P000001', 'Kertas HVS A4 70 gsm', 'Kertas', 'rim', 52000, ['8991234500017']],
            ['P000002', 'Kertas HVS F4 70 gsm', 'Kertas', 'rim', 56000, ['8991234500024']],
            ['P000003', 'Pulpen gel hitam 0,5 mm', 'Alat Tulis', 'pcs', 4500, ['8991234500031', '0012345678905']],
            ['P000004', 'Pensil 2B', 'Alat Tulis', 'pcs', 3000, ['8991234500048']],
            ['P000005', 'Spidol permanen hitam', 'Alat Tulis', 'pcs', 9500, ['8991234500055']],
            ['P000006', 'Penghapus putih kecil', 'Alat Tulis', 'pcs', 2000, []],
            ['P000007', 'Buku tulis 38 lembar', 'Kertas', 'pcs', 4000, ['8991234500062']],
            ['P000008', 'Map plastik kancing', 'Map & Arsip', 'pcs', 3500, ['8991234500079']],
            ['P000009', 'Ordner folio', 'Map & Arsip', 'pcs', 28000, []],
            ['P000010', 'Plastik sampul buku', 'Kertas', 'm', 2500, []],
            ['P000011', 'Lakban bening 2 inci', 'Alat Tulis', 'rol', 0, ['8991234500086']],
            ['P000012', 'Kantong plastik toko', 'Perlengkapan Toko', 'pak', 0, []],
        ] as [$code, $name, $category, $unit, $price, $barcodes]) {
            $product = Product::query()->firstOrCreate(['code' => $code], [
                'name' => $name, 'category_id' => $categories[$category], 'unit_id' => $units[$unit], 'price' => $price,
                'is_sellable' => $code !== 'P000012', 'track_stock' => $code !== 'P000006', 'created_by' => $userId, 'min_stock_milli' => 5000,
            ]);
            foreach ($barcodes as $barcode) {
                ProductBarcode::query()->firstOrCreate(['code' => $barcode], ['product_id' => $product->id, 'created_by' => $userId]);
            }
        }
        // One pack for the receiving demo (E2E-INV-01): a Dus of 12 pulpen with its own barcode.
        $pen = Product::query()->where('code', 'P000003')->firstOrFail();
        $dus = ProductPack::query()->firstOrCreate(['product_id' => $pen->id, 'name' => 'Dus'], ['factor_milli' => 12_000]);
        ProductBarcode::query()->firstOrCreate(['code' => '8991234500093'], ['product_id' => $pen->id, 'pack_id' => $dus->id, 'created_by' => $userId]);
        // Generated codes continue after the seeded ones (BR-19).
        DB::statement("SELECT setval('product_code_seq', GREATEST((SELECT last_value FROM product_code_seq), 12))");
    }
}
