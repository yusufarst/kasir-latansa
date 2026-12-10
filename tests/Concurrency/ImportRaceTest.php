<?php

use App\Models\Outlet;
use App\Support\Catalog\ReferenceData;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\Support\Race;

/*
 * FT-IMPORT-DUP under real contention (D1, docs/06 §2 concurrency harness): one file previewed several times
 * gives several tokens, and the commits of those tokens race each other from separate processes. Before VS15
 * each of them imported the file again (products without a code or barcode, and the opening stock, once per
 * token). Exactly one commit may succeed; the others are refused and write nothing.
 */

beforeEach(function () {
    Race::freshDatabase();
    ReferenceData::install();
    $this->ledger = sys_get_temp_dir().'/kasir-imprace-'.bin2hex(random_bytes(4));
    mkdir($this->ledger, 0700, true);
    config(['backup.ledger_path' => $this->ledger]);
    $this->outlet = Outlet::factory()->create(['code' => 'LTS1']);
    $this->admin = userWithRole('admin', [$this->outlet], ['name' => 'Dimas Operasional']);
});

afterEach(function () {
    foreach (glob($this->ledger.'/*') ?: [] as $file) {
        unlink($file);
    }
    @rmdir($this->ledger);
});

/** The same three products as CSV, rows in the order given. */
function raceImportFile(array $order): UploadedFile
{
    $rows = [
        'Sabun Mandi Sereh,SB-1,,Perawatan,pcs,5000,,10,3000',
        'Sampo Lidah Buaya,,8990000111222,Perawatan,pcs,12000,,4,9000',
        'Sikat Gigi Lembut,,,,pcs,7000,,6,4000',
    ];
    $lines = array_map(fn (int $i) => $rows[$i], $order);

    return UploadedFile::fake()->createWithContent('produk.csv', "Nama produk,Kode produk,Barcode,Kategori,Satuan,Harga jual,Stok minimum,Stok awal,Harga beli\n".implode("\n", $lines)."\n");
}

describe('FT-IMPORT-DUP (concurrency)', function () {
    it('commits one of several preview tokens of one file racing each other and refuses the rest, writing nothing for them', function () {
        $tokens = [];
        foreach ([[0, 1, 2], [2, 1, 0], [1, 0, 2]] as $order) {
            $tokens[] = $this->actingAs($this->admin)->post('/products/import/preview', ['file' => raceImportFile($order)], ['Accept' => 'application/json'])
                ->assertOk()->json('token');
        }
        expect(array_unique($tokens))->toHaveCount(3);

        $results = Race::run(array_map(fn (string $token) => function () use ($token) {
            $r = $this->actingAs($this->admin)->postJson('/products/import', ['client_uuid' => $token]);
            $body = json_decode((string) $r->getContent(), true);

            return ['status' => $r->status(), 'message' => $body['error']['fields']['file'][0] ?? null, 'code' => $body['error']['code'] ?? null];
        }, $tokens));

        expect(collect($results)->every(fn ($r) => $r['ok']))->toBeTrue(json_encode($results));
        $statuses = collect($results)->pluck('value.status')->sort()->values()->all();
        expect($statuses)->toBe([200, 422, 422], json_encode($results));
        foreach (collect($results)->pluck('value')->where('status', 422) as $refused) {
            expect($refused['message'])->toStartWith('Isi file ini sama dengan impor yang sudah berhasil pada ');
        }

        // One import: three products, one TB document with three lines, stock once, one fingerprint, one key.
        expect(DB::table('products')->count())->toBe(3)
            ->and(DB::table('product_barcodes')->count())->toBe(1)
            ->and(DB::table('stock_documents')->count())->toBe(1)
            ->and(DB::table('stock_movements')->count())->toBe(3)
            ->and((int) DB::table('stock_balances')->sum('qty_milli'))->toBe(20_000)
            ->and(DB::table('product_imports')->count())->toBe(1)
            ->and(DB::table('idempotency_keys')->where('action', 'products.import.store')->count())->toBe(1)
            ->and(DB::table('audit_logs')->where('event', 'import.completed')->count())->toBe(1);
    });
});
