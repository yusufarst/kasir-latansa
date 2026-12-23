<?php

use App\Models\Category;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\Unit;
use App\Support\Catalog\CatalogVersion;
use App\Support\Catalog\Import\ImportReader;
use App\Support\Catalog\ReferenceData;
use App\Support\IssuanceRegister;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\SimpleExcel\SimpleExcelReader;
use Spatie\SimpleExcel\SimpleExcelWriter;

/*
 * FT-IMPORT-01 (CAP-12, D-07, docs/06 §4): the XLSX template; XLSX and CSV (comma or semicolon, BOM) accepted;
 * the preview flags row errors without writing anything; the commit is idempotent by the preview token,
 * creates categories and posts the opening stock as one TB document "Stok awal (impor)" through the stock
 * ledger; size and row limits; BR-19 codes and barcodes; BR-17 cost with costing on; permission.
 */

beforeEach(function () {
    ReferenceData::install();
    $this->ledger = sys_get_temp_dir().'/ledger-'.bin2hex(random_bytes(5));
    config(['backup.ledger_path' => $this->ledger]);
    $this->outlet = Outlet::factory()->create(['code' => 'LTS1']);
    $this->admin = userWithRole('admin', [$this->outlet], ['name' => 'Dimas Operasional']);
    $this->kasir = userWithRole('cashier', [$this->outlet]);
    $this->pcs = Unit::query()->where('code', 'pcs')->value('id');
    $this->actingAs($this->admin);
});

afterEach(function () {
    @unlink($this->ledger.'/'.IssuanceRegister::FILE);
    @rmdir($this->ledger);
});

/** A template-shaped row: name, code, barcode, category, unit, price, min stock, opening stock, cost. */
function prow(string $name, string $code = '', string $barcode = '', string $category = '', string $unit = '', string|int $price = '', string|int $min = '', string|int|float $opening = '', string|int $cost = ''): array
{
    return [$name, $code, $barcode, $category, $unit, $price, $min, $opening, $cost];
}

function importXlsx(array $rows, ?array $header = null, string $name = 'produk.xlsx'): UploadedFile
{
    $path = sys_get_temp_dir().'/imp-'.bin2hex(random_bytes(5)).'.xlsx';
    $writer = SimpleExcelWriter::create($path, 'xlsx');
    $writer->addHeader($header ?? array_values(ImportReader::HEADERS));
    foreach ($rows as $row) {
        $writer->addRow($row);
    }
    $writer->close();

    return new UploadedFile($path, $name, null, null, true);
}

function importCsv(array $rows, string $delimiter = ',', bool $bom = false, ?array $header = null, string $name = 'produk.csv'): UploadedFile
{
    $lines = [];
    foreach ([$header ?? array_values(ImportReader::HEADERS), ...$rows] as $row) {
        $lines[] = implode($delimiter, array_map(fn ($cell) => preg_match('/[",;\n]/', (string) $cell) ? '"'.str_replace('"', '""', (string) $cell).'"' : (string) $cell, $row));
    }

    return UploadedFile::fake()->createWithContent($name, ($bom ? "\xEF\xBB\xBF" : '').implode("\r\n", $lines)."\r\n");
}

function previewImport(UploadedFile $file)
{
    return test()->post('/products/import/preview', ['file' => $file], ['Accept' => 'application/json']);
}

function commitImport(string $token)
{
    return test()->postJson('/products/import', ['client_uuid' => $token]);
}

/** Row counts of everything an import may write, plus the code sequence. */
function importFootprint(): array
{
    return [
        'products' => DB::table('products')->count(), 'barcodes' => DB::table('product_barcodes')->count(),
        'categories' => DB::table('categories')->count(), 'documents' => DB::table('stock_documents')->count(),
        'movements' => DB::table('stock_movements')->count(), 'balances' => DB::table('stock_balances')->count(),
        'keys' => DB::table('idempotency_keys')->count(), 'audit' => DB::table('audit_logs')->count(),
        'sequences' => DB::table('document_sequences')->count(), 'catalog' => CatalogVersion::current(),
        'code_seq' => json_encode(DB::selectOne('SELECT last_value, is_called FROM product_code_seq')),
    ];
}

describe('FT-IMPORT-01 template', function () {
    it('downloads an XLSX with the headers and two synthetic example rows, which the importer itself accepts', function () {
        $response = $this->get('/products/import/template')->assertOk();
        expect($response->headers->get('content-disposition'))->toContain('template-impor-produk.xlsx');
        expect($response->headers->get('content-type'))->toContain('spreadsheetml.sheet');

        $path = sys_get_temp_dir().'/tpl-'.bin2hex(random_bytes(4)).'.xlsx';
        file_put_contents($path, $response->baseResponse->getFile()->getContent());
        $rows = SimpleExcelReader::create($path, 'xlsx')->noHeaderRow()->getRows()->toArray();
        expect($rows)->toHaveCount(3)
            ->and(array_values($rows[0]))->toBe(array_values(ImportReader::HEADERS))
            ->and($rows[1][0])->toBe('Pulpen gel hitam 0,5 mm')->and($rows[1][2])->toBe('8990000000011')
            ->and($rows[2][2])->toBe('8990000000028|8990000000035');

        // The template is a valid import as it is.
        $preview = previewImport(new UploadedFile($path, 'template.xlsx', null, null, true))->assertOk();
        expect($preview->json('totals'))->toBe(['rows' => 2, 'valid' => 2, 'invalid' => 0, 'categories' => 2, 'stock_lines' => 2])
            ->and($preview->json('token'))->toBeString();
        @unlink($path);
    });
});

describe('FT-IMPORT-01 preview', function () {
    it('reads an XLSX (first sheet only) with numeric cells and writes nothing', function () {
        $before = importFootprint();
        $file = importXlsx([
            prow('Pulpen gel hitam', 'ATK-001', 8990000000011, 'Alat tulis', 'pcs', 4500, 12, 48, 3000),   // numbers as numbers
            prow('Pita ukur', '', '', 'Alat tulis', 'm', 'Rp 12.500', '1,5', 7.5, 9000),                  // text and a decimal quantity
            prow('Penghapus', '', '', '', '', '', '', '', ''),                                              // only a name
        ]);
        $response = previewImport($file)->assertOk();

        expect($response->json('totals'))->toBe(['rows' => 3, 'valid' => 3, 'invalid' => 0, 'categories' => 1, 'stock_lines' => 2])
            ->and($response->json('rows.0'))->toMatchArray(['row' => 2, 'name' => 'Pulpen gel hitam', 'code' => 'ATK-001', 'category' => 'Alat tulis', 'unit' => 'pcs', 'price' => 4500, 'stock_milli' => 48000, 'errors' => []])
            ->and($response->json('rows.1'))->toMatchArray(['row' => 3, 'code' => null, 'unit' => 'm', 'price' => 12500, 'stock_milli' => 7500])
            ->and($response->json('rows.2'))->toMatchArray(['unit' => 'pcs', 'price' => 0, 'stock_milli' => 0])
            ->and($response->json('token'))->toMatch('/^[0-9a-f-]{36}$/');
        // Nothing is saved: no product, category, document, number, key, audit entry or code drawn.
        expect(importFootprint())->toBe($before);
        expect(Cache::has('product-import:'.$response->json('token')))->toBeTrue();
    });

    it('reads CSV with commas, with semicolons, with a BOM, and with quoted cells', function () {
        $rows = [prow('Buku "tulis", 38 lembar', 'BK-38', '', 'Buku', 'pcs', 3500, '', 10, 2000), prow('Map; plastik', '', '', 'Map', 'pcs', 1500)];
        foreach ([[',', false], [';', false], [',', true], [';', true]] as [$delimiter, $bom]) {
            $response = previewImport(importCsv($rows, $delimiter, $bom))->assertOk();
            expect($response->json('totals.valid'))->toBe(2, "delimiter $delimiter bom ".var_export($bom, true))
                ->and($response->json('rows.0.name'))->toBe('Buku "tulis", 38 lembar')
                ->and($response->json('rows.1.name'))->toBe('Map; plastik')
                ->and($response->json('rows.0.price'))->toBe(3500)
                ->and($response->json('ignored'))->toBe([]);
        }
        expect(ImportReader::delimiter("\xEF\xBB\xBFa;b;c\n1,5;2,5;3"))->toBe(';')
            ->and(ImportReader::delimiter("a,b,c\n"))->toBe(',')
            ->and(ImportReader::delimiter('single'))->toBe(',')
            ->and(ImportReader::delimiter("\"a;b\",c,d\n"))->toBe(',');
    });

    it('accepts other spellings of the headers and reports the columns it ignores', function () {
        $header = ['nama', 'SKU', 'Barkode', 'Kategori', 'Satuan', 'Harga', 'Warna', 'Stok', 'Harga beli'];
        $response = previewImport(importCsv([['Spidol', 'SPD-1', '', 'ATK', 'pcs', '6000', 'merah', '5', '4000']], ',', false, $header))->assertOk();
        expect($response->json('rows.0'))->toMatchArray(['name' => 'Spidol', 'code' => 'SPD-1', 'price' => 6000, 'stock_milli' => 5000])
            ->and($response->json('ignored'))->toBe(['Warna']);
    });

    it('flags every row error with its row number and keeps the other rows checked', function () {
        Product::factory()->create(['code' => 'ADA-1', 'name' => 'Sudah ada', 'unit_id' => $this->pcs]);
        $taken = Product::factory()->create(['code' => 'ADA-2', 'name' => 'Pemilik barcode', 'unit_id' => $this->pcs]);
        ProductBarcode::query()->create(['product_id' => $taken->id, 'code' => '8991234500055', 'created_by' => $this->admin->id]);
        Category::query()->create(['name' => 'Mati', 'is_active' => false]);

        $file = importCsv([
            prow('Baik', 'OK-1', 'BC-1', '', 'pcs', 1000, '', 5, 500),                         // 2: fine
            prow('', '', '', '', 'pcs', 1000),                                                  // 3: no name
            prow('Kode kembar di file', 'ok-1', '', '', 'pcs', 1000),                           // 4: code of row 2, case-insensitive
            prow('Kode sudah dipakai', 'ada-1', '', '', 'pcs', 1000),                           // 5: code in the catalog
            prow('Barcode sudah dipakai', '', '8991234500055', '', 'pcs', 1000),               // 6: barcode in the catalog
            prow('Barcode kembar di file', '', 'BC-1', '', 'pcs', 1000),                        // 7: barcode of row 2
            prow('Barcode seperti kode', '', 'ADA-1', '', 'pcs', 1000),                         // 8: barcode equals a product code
            prow('Satuan asing', '', '', '', 'kardus', 1000),                                   // 9
            prow('Harga rusak', '', '', '', 'pcs', '12,5'),                                     // 10
            prow('Desimal di pcs', '', '', '', 'pcs', 1000, '', '1,5'),                         // 11
            prow('Stok negatif', '', '', '', 'pcs', 1000, '', '-3'),                            // 12
            prow('Pemisah ribuan', '', '', '', 'pcs', 1000, '', '1.000'),                       // 13: could mean 1 or 1000
            prow('Kategori nonaktif', '', '', 'mati', 'pcs', 1000),                             // 14
            prow('Stok tanpa harga beli', '', '', '', 'pcs', 1000, '', 5, ''),                  // 15: BR-17, costing is on
            prow('Barcode ganda di baris', '', 'XX-1|XX-1', '', 'pcs', 1000),                  // 16
            prow('Barcode terlalu panjang', '', str_repeat('9', 65), '', 'pcs', 1000),         // 17
            prow(str_repeat('n', 121), '', '', '', 'pcs', 1000),                               // 18
            prow('Stok terlalu besar', '', '', '', 'pcs', 1000, '', 100000, 10),              // 19
        ]);
        $before = importFootprint();
        $response = previewImport($file)->assertOk();
        $errors = collect($response->json('rows'))->keyBy('row')->map(fn ($r) => $r['errors']);

        expect($response->json('token'))->toBeNull()
            ->and($response->json('totals.rows'))->toBe(18)->and($response->json('totals.valid'))->toBe(1)->and($response->json('totals.invalid'))->toBe(17)
            ->and($errors[3])->toBe(['Nama produk wajib diisi.'])
            ->and($errors[4])->toBe(['Kode ok-1 sama dengan kode di baris 2.'])
            ->and($errors[5])->toBe(['Kode ada-1 sudah dipakai oleh Sudah ada.'])
            ->and($errors[6])->toBe(['Barcode 8991234500055 sudah dipakai oleh Pemilik barcode.'])
            ->and($errors[7])->toBe(['Barcode BC-1 sama dengan barcode di baris 2.'])
            ->and($errors[8])->toBe(['Barcode ADA-1 sama dengan kode produk Sudah ada.'])
            ->and($errors[9])->toBe(['Satuan kardus tidak dikenal.'])
            ->and($errors[10])->toBe(['Harga jual harus angka rupiah tanpa desimal, mis. 12500.'])
            ->and($errors[11])->toBe(['Satuan pcs tidak memakai desimal. Stok awal harus bilangan bulat.'])
            ->and($errors[12])->toBe(['Stok awal tidak boleh negatif.'])
            ->and($errors[13])->toBe(['Tulis Stok awal tanpa pemisah ribuan, mis. 1000.'])
            ->and($errors[14])->toBe(['Kategori Mati nonaktif. Aktifkan dulu di Kategori atau pilih kategori lain.'])
            ->and($errors[15])->toBe(['Harga beli wajib diisi untuk stok awal.'])
            ->and($errors[16])->toBe(['Barcode XX-1 ditulis dua kali di baris ini.'])
            ->and($errors[17])->toHaveCount(1)->and($errors[17][0])->toStartWith('Barcode 9999')
            ->and($errors[18])->toBe(['Nama produk maksimal 120 karakter.'])
            ->and($errors[19])->toBe(['Stok awal terlalu besar (maksimal 99.999).'])
            ->and($response->json('rows.0.row'))->toBe(3); // rows with errors are listed first
        expect(importFootprint())->toBe($before);   // nothing written, no token to commit
    });

    it('refuses a file that cannot be used, with the message beside the picker', function () {
        $field = fn ($response) => $response->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION')->json('error.fields.file.0');

        $this->post('/products/import/preview', [], ['Accept' => 'application/json'])->assertStatus(422);
        expect($field($this->post('/products/import/preview', [], ['Accept' => 'application/json'])))->toBe('Pilih file .xlsx atau .csv dulu.');
        expect($field(previewImport(UploadedFile::fake()->createWithContent('produk.pdf', '%PDF'))))->toBe('Format file harus .xlsx atau .csv.');
        expect($field(previewImport(UploadedFile::fake()->createWithContent('produk.csv', ''))))->toBe('File kosong.');
        expect($field(previewImport(UploadedFile::fake()->createWithContent('produk.csv', "Nama produk,Harga jual\n"))))->toBe('File tidak berisi produk.');
        // Required columns.
        expect($field(previewImport(importCsv([['A']], ',', false, ['Nama produk']))))->toBe('Kolom wajib belum ada: Harga jual. Pakai template.');
        expect($field(previewImport(importCsv([['A']], ',', false, ['Kode', 'Barcode']))))->toBe('Kolom wajib belum ada: Nama produk, Harga jual. Pakai template.');
        expect($field(previewImport(importCsv([['A', 1, 2]], ',', false, ['Nama produk', 'Harga jual', 'harga']))))->toBe('Kolom "Harga jual" muncul lebih dari satu kali.');
        // Not UTF-8 (a Windows-1252 export), binary, and an .xlsx that is not a workbook.
        expect($field(previewImport(UploadedFile::fake()->createWithContent('produk.csv', "Nama produk,Harga jual\nKopi \xE9,100\n"))))->toContain('UTF-8');
        expect($field(previewImport(UploadedFile::fake()->createWithContent('produk.csv', "Nama produk\0Harga"))))->toContain('UTF-8');
        expect($field(previewImport(UploadedFile::fake()->createWithContent('produk.xlsx', 'Nama produk,Harga jual'))))->toBe('File ini bukan Excel (.xlsx) yang valid.');
        $zip = sys_get_temp_dir().'/notexcel-'.bin2hex(random_bytes(4)).'.zip';
        $archive = new ZipArchive;
        $archive->open($zip, ZipArchive::CREATE);
        $archive->addFromString('readme.txt', 'x');
        $archive->close();
        expect($field(previewImport(new UploadedFile($zip, 'produk.xlsx', null, null, true))))->toBe('File ini bukan Excel (.xlsx) yang valid.');
        @unlink($zip);
        // A failed upload (the PHP limit) says too large, not "failed".
        $tooBigByPhp = new UploadedFile(__FILE__, 'produk.csv', null, UPLOAD_ERR_INI_SIZE, true);
        expect($field(previewImport($tooBigByPhp)))->toBe('File terlalu besar. Maksimal 2 MB.');
    });

    it('enforces 2 MB and 5,000 rows', function () {
        $header = "Nama produk,Harga jual\n";
        $big = UploadedFile::fake()->createWithContent('produk.csv', $header."Kopi,100\n".str_repeat(' ', ImportReader::MAX_BYTES));
        previewImport($big)->assertStatus(422)->assertJsonPath('error.fields.file.0', 'File terlalu besar. Maksimal 2 MB.');

        $rows = fn (int $n) => implode('', array_map(fn ($i) => "Produk $i,".(1000 + $i)."\n", range(1, $n)));
        $ok = previewImport(UploadedFile::fake()->createWithContent('produk.csv', $header.$rows(5000)))->assertOk();
        expect($ok->json('totals.rows'))->toBe(5000)->and($ok->json('totals.valid'))->toBe(5000)->and($ok->json('hidden'))->toBe(5000 - 200)->and($ok->json('rows'))->toHaveCount(200);
        previewImport(UploadedFile::fake()->createWithContent('produk.csv', $header.$rows(5001)))
            ->assertStatus(422)->assertJsonPath('error.fields.file.0', 'File terlalu besar. Maksimal 5.000 baris.');
        // Blank rows between products do not count and keep the row numbers of the sheet.
        $blank = previewImport(UploadedFile::fake()->createWithContent('produk.csv', $header."A,1\n,\n\nB,2\n"))->assertOk();
        expect($blank->json('totals.rows'))->toBe(2)->and($blank->json('rows.1.row'))->toBe(5);
        // The same limit holds for a workbook.
        $xlsx = importXlsx(array_map(fn ($i) => prow("P $i", '', '', '', '', 100), range(1, 5001)));
        previewImport($xlsx)->assertStatus(422)->assertJsonPath('error.fields.file.0', 'File terlalu besar. Maksimal 5.000 baris.');
    });

    it('keeps the memory of a read to the columns a sheet can have, whatever width its rows state (KSR-20)', function () {
        $file = importXlsx([prow('Kopi', '', '', '', '', 1500)]);
        $zip = new ZipArchive;
        $zip->open($file->getPathname());
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        // Without the optional <dimension> the reader takes the width from each row.
        $sheet = preg_replace(['/<dimension [^>]*>/', '/ spans="1:\d+"/'], ['', ' spans="1:20000000"'], $sheet, -1, $changed);
        $zip->addFromString('xl/worksheets/sheet1.xml', $sheet);
        $zip->close();
        expect($changed)->toBe(3);

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $read = ImportReader::read($file->getPathname(), 'xlsx');

        expect($read['rows'])->toHaveCount(1)->and($read['rows'][0]['cells'])->toMatchArray(['name' => 'Kopi', 'price' => '1500'])
            ->and(memory_get_peak_usage() - $before)->toBeLessThan(32 * 1024 * 1024);
    });

    it('shows rows with errors first and caps the table at 200 rows', function () {
        $rows = array_map(fn ($i) => prow("Produk $i", '', '', '', '', 100), range(1, 250));
        $rows[] = prow('', '', '', '', '', 100); // row 252 has an error and still comes first
        $response = previewImport(importCsv($rows))->assertOk();
        expect($response->json('rows.0.row'))->toBe(252)->and($response->json('rows'))->toHaveCount(200)->and($response->json('hidden'))->toBe(51);
    });

    it('needs products.import and an outlet', function () {
        $file = importCsv([prow('A', '', '', '', '', 100)]);
        $this->actingAs($this->kasir)->get('/products/import')->assertForbidden();
        $this->actingAs($this->kasir)->get('/products/import/template')->assertForbidden();
        $this->actingAs($this->kasir)->post('/products/import/preview', ['file' => $file], ['Accept' => 'application/json'])->assertForbidden();
        $this->actingAs($this->kasir)->postJson('/products/import', ['client_uuid' => (string) Str::uuid()])->assertForbidden();
        auth()->logout();
        $this->get('/products/import')->assertRedirect('/login');
        // The page itself, for a holder of the permission.
        $this->withoutVite()->actingAs($this->admin)->get('/products/import')->assertOk()
            ->assertInertia(fn ($page) => $page->component('products/import')->where('costing', true)->where('canPrice', true)->where('limits.rows', 5000));
    });
});

describe('FT-IMPORT-01 commit', function () {
    it('creates categories, products, barcodes and the opening stock as one TB document, and replays on a repeat', function () {
        $existing = Category::query()->create(['name' => 'Alat Tulis']);
        $version = CatalogVersion::current();
        $file = importXlsx([
            prow('Pulpen gel hitam', 'ATK-001', '8990000000011|8990000000028', 'alat tulis', 'pcs', 4500, 12, 48, 3000),
            prow('Kertas A4', '', '', 'Kertas', 'rim', 52000, 5, 20, 45000),
            prow('Pita ukur', '', '', 'KERTAS', 'm', 12500, '', '7,5', 9000),
            prow('Penghapus', '', '', '', '', '', '', '', ''),
        ]);
        $token = previewImport($file)->assertOk()->json('token');
        $before = importFootprint();
        DB::statement('ALTER SEQUENCE product_code_seq RESTART WITH 1');

        $response = commitImport($token)->assertOk();
        expect($response->json())->toMatchArray(['products' => 4, 'categories' => 1, 'stock_lines' => 3, 'replayed' => false]);
        $number = $response->json('document');
        expect($number)->toMatch('/^TB-LTS1-\d{6}-0001$/');

        // Products: typed code kept, the others get P000001.. from the sequence; categories matched case-insensitively.
        $products = Product::query()->orderBy('id')->get()->keyBy('name');
        expect($products->pluck('code', 'name')->all())->toBe(['Pulpen gel hitam' => 'ATK-001', 'Kertas A4' => 'P000001', 'Pita ukur' => 'P000002', 'Penghapus' => 'P000003']);
        expect($products['Pulpen gel hitam'])->price->toBe(4500)->min_stock_milli->toBe(12000)->category_id->toBe($existing->id)
            ->is_active->toBeTrue()->track_stock->toBeTrue()->is_sellable->toBeTrue()->created_by->toBe($this->admin->id);
        expect($products['Penghapus'])->price->toBe(0)->unit_id->toBe($this->pcs)->category_id->toBeNull()
            ->and($products['Pita ukur'])->unit_id->toBe(Unit::query()->where('code', 'm')->value('id'));
        $paper = Category::query()->where('name', 'Kertas')->sole();
        expect($products['Kertas A4']->category_id)->toBe($paper->id)->and($products['Pita ukur']->category_id)->toBe($paper->id)
            ->and(Category::query()->count())->toBe(2);
        expect(ProductBarcode::query()->where('product_id', $products['Pulpen gel hitam']->id)->orderBy('id')->pluck('code')->all())->toBe(['8990000000011', '8990000000028']);

        // Opening stock: one POSTED TB document of source import, the RECEIVE movements and the balances.
        $document = DB::table('stock_documents')->where('number', $number)->sole();
        expect($document)->type->toBe('TB')->status->toBe('POSTED')->source->toBe('import')->note->toBe('Stok awal (impor)')
            ->supplier_name->toBeNull()->created_by->toBe($this->admin->id)->outlet_id->toBe($this->outlet->id);
        $lines = DB::table('stock_document_lines')->where('stock_document_id', $document->id)->orderBy('line_no')->get();
        expect($lines)->toHaveCount(3)->and($lines->pluck('qty_milli')->map(fn ($q) => (int) $q)->all())->toBe([48000, 20000, 7500])
            ->and($lines->pluck('value')->map(fn ($v) => (int) $v)->all())->toBe([144000, 900000, 67500]);
        foreach (['Pulpen gel hitam' => [48000, 144000], 'Kertas A4' => [20000, 900000], 'Pita ukur' => [7500, 67500]] as $name => [$qty, $value]) {
            $balance = DB::table('stock_balances')->where('outlet_id', $this->outlet->id)->where('product_id', $products[$name]->id)->sole();
            $move = DB::table('stock_movements')->where('product_id', $products[$name]->id)->sole();
            expect([(int) $balance->qty_milli, (int) $balance->value])->toBe([$qty, $value])
                ->and($move)->type->toBe('RECEIVE')->document_number->toBe($number)
                ->and([(int) $move->qty_milli, (int) $move->qty_after_milli, (int) $move->value_after])->toBe([$qty, $qty, $value]);
        }
        expect(DB::table('stock_movements')->count())->toBe(3)->and(DB::table('stock_balances')->count())->toBe(3);

        // Audit: one import.completed (counts, document), the new category, one catalog bump, one key with the token.
        expect(auditEvents('import.completed'))->toHaveCount(1)
            ->and(auditEvents('import.completed')->first()->data)->toMatchArray(['products' => 4, 'categories' => 1, 'stock_lines' => 3, 'document' => $number])
            ->and(auditEvents('category.created')->pluck('subject_label')->all())->toBe(['Kertas'])
            ->and(auditEvents('stock.received'))->toHaveCount(1)
            ->and(CatalogVersion::current())->toBe($version + 1)
            ->and(DB::table('idempotency_keys')->where('key', $token)->sole())->action->toBe('products.import.store')->user_id->toBe($this->admin->id);
        // The numbers drawn are in the issuance register (docs/09 §8): the TB number and the highest product code.
        expect(IssuanceRegister::highWaterMarks())->toMatchArray(['PRODUCT_CODE' => 3]);

        // Repeating the commit (a lost response, a double tap) replays the stored answer and writes nothing more.
        $after = importFootprint();
        $again = commitImport($token)->assertOk();
        expect($again->json())->toEqual(array_merge($response->json(), ['replayed' => true]));
        expect(importFootprint())->toBe($after);
        // Even when the cache entry is gone, because the stored answer is all a replay needs.
        Cache::forget('product-import:'.$token);
        commitImport($token)->assertOk()->assertJsonPath('replayed', true)->assertJsonPath('document', $number);
        expect(importFootprint())->toBe($after)->and(Product::query()->count())->toBe(4)->and($before['products'])->toBe(0);
    });

    it('imports without stock lines when no quantity is given and posts no document', function () {
        $token = previewImport(importCsv([prow('Penggaris', 'PG-1', '', '', 'pcs', 3000, 5), prow('Lem', '', '', '', 'pcs', 2500, '', 0)]))->json('token');
        $response = commitImport($token)->assertOk();
        expect($response->json())->toMatchArray(['products' => 2, 'stock_lines' => 0, 'document' => null])
            ->and(DB::table('stock_documents')->count())->toBe(0)->and(DB::table('stock_movements')->count())->toBe(0)
            ->and(DB::table('document_sequences')->count())->toBe(0);
    });

    it('uses the cost per unit of the opening stock, and treats the cost as optional with costing off', function () {
        config(['kasir.flags.KASIR_COSTING' => 'off']);
        $token = previewImport(importCsv([prow('Tanpa harga beli', '', '', '', 'pcs', 1000, '', 10), prow('Dengan harga beli', '', '', '', 'pcs', 1000, '', 4, 250)]))->assertOk()->json('token');
        expect($token)->toBeString();
        commitImport($token)->assertOk();
        $lines = DB::table('stock_document_lines as l')->join('products as p', 'p.id', '=', 'l.product_id')->orderBy('l.line_no')->get(['p.name', 'l.unit_cost', 'l.value', 'l.cost_missing']);
        expect($lines[0])->unit_cost->toBeNull()->cost_missing->toBeTrue()
            ->and($lines[1])->unit_cost->toBe(250)->value->toBe(1000)->cost_missing->toBeFalse();
    });

    it('does nothing for a token that was never previewed, expired, belongs to someone else or came from a file with errors', function () {
        $before = importFootprint();
        commitImport((string) Str::uuid())->assertStatus(422)->assertJsonPath('error.fields.file.0', 'Pratinjau sudah kedaluwarsa. Periksa file lagi.');
        $this->postJson('/products/import', [])->assertStatus(422);
        $this->postJson('/products/import', ['client_uuid' => 'bukan-uuid'])->assertStatus(422);

        $token = previewImport(importCsv([prow('A', '', '', '', 'pcs', 100, '', 1, 50)]))->json('token');
        Cache::forget('product-import:'.$token);
        commitImport($token)->assertStatus(422);

        // Another user cannot use this user's preview, and a rejection stores nothing, so the owner can still commit.
        $token = previewImport(importCsv([prow('B', '', '', '', 'pcs', 100, '', 1, 50)]))->json('token');
        $other = userWithRole('admin', [$this->outlet]);
        $this->actingAs($other)->postJson('/products/import', ['client_uuid' => $token])->assertStatus(422)->assertJsonPath('error.fields.file.0', 'Pratinjau sudah kedaluwarsa. Periksa file lagi.');
        expect(DB::table('idempotency_keys')->count())->toBe(0);
        expect(importFootprint())->toBe(array_merge($before, ['catalog' => $before['catalog'], 'code_seq' => importFootprint()['code_seq']]));
        $this->actingAs($this->admin);
        commitImport($token)->assertOk()->assertJsonPath('products', 1);

        // A token already used for a commit by this user cannot be reused by another user (IDEMPOTENCY_CONFLICT).
        $this->actingAs($other)->postJson('/products/import', ['client_uuid' => $token])->assertStatus(409)->assertJsonPath('error.code', 'IDEMPOTENCY_CONFLICT');
        expect(Product::query()->count())->toBe(1);
    });

    it('checks every row again at commit time and writes nothing when the catalog changed after the preview', function () {
        $token = previewImport(importCsv([
            prow('Baru satu', 'BARU-1', 'BC-BARU', 'Kategori Baru', 'pcs', 1000, '', 5, 100),
            prow('Baru dua', 'BARU-2', '', '', 'pcs', 1000),
        ]))->assertOk()->json('token');

        // Someone saves a product with the same barcode, and another with the same code, in between.
        $rival = Product::factory()->create(['code' => 'baru-2', 'name' => 'Saingan', 'unit_id' => $this->pcs]);
        ProductBarcode::query()->create(['product_id' => $rival->id, 'code' => 'BC-BARU', 'created_by' => $this->admin->id]);
        $before = importFootprint();

        commitImport($token)->assertStatus(422)->assertJsonPath('error.fields.file.0', '2 baris tidak lolos pemeriksaan ulang karena data berubah sejak pratinjau. Periksa file lagi.');
        expect(importFootprint())->toBe($before)->and(Category::query()->where('name', 'Kategori Baru')->exists())->toBeFalse();
        // The rejection stored no key, so a fresh preview of the same file shows the conflicts row by row.
        $again = previewImport(importCsv([prow('Baru satu', 'BARU-1', 'BC-BARU', '', 'pcs', 1000)]))->assertOk();
        expect($again->json('rows.0.errors.0'))->toBe('Barcode BC-BARU sudah dipakai oleh Saingan.')->and($again->json('token'))->toBeNull();
    });

    it('rolls everything back when a unique violation slips past the check (a code taken at the last moment)', function () {
        $token = previewImport(importCsv([prow('Satu', 'RACE-1', '', '', 'pcs', 1000, '', 5, 100), prow('Dua', 'RACE-2', '', '', 'pcs', 1000)]))->assertOk()->json('token');
        // The second product row hits a unique index after the first was inserted: simulate with a deferred conflict.
        DB::unprepared("CREATE OR REPLACE FUNCTION w3_clash() RETURNS trigger AS \$\$ BEGIN IF NEW.code = 'RACE-2' THEN RAISE unique_violation USING MESSAGE = 'duplicate key value violates unique constraint \"products_code_uq\"'; END IF; RETURN NEW; END; \$\$ LANGUAGE plpgsql");
        DB::unprepared('CREATE TRIGGER w3_clash BEFORE INSERT ON products FOR EACH ROW EXECUTE FUNCTION w3_clash()');
        $before = importFootprint();

        commitImport($token)->assertStatus(422)->assertJsonPath('error.fields.file.0', 'Ada kode atau barcode yang baru saja dipakai produk lain. Periksa file lagi.');
        expect(importFootprint())->toBe($before)->and(DB::table('idempotency_keys')->where('key', $token)->exists())->toBeFalse();
    });

    it('is refused as a whole while numbering is blocked after a restore, and a file without generated codes or stock still imports', function () {
        $stock = previewImport(importCsv([prow('Dengan stok', 'S-1', '', '', 'pcs', 1000, '', 5, 100)]))->json('token');
        $codes = previewImport(importCsv([prow('Tanpa kode', '', '', '', 'pcs', 1000)]))->json('token');
        $plain = previewImport(importCsv([prow('Polos', 'POLOS-1', '', '', 'pcs', 1000)]))->json('token');
        DB::table('system_identity')->insert(['app' => 'kasir-latansa', 'instance_id' => (string) Str::uuid(), 'environment' => 'disposable']);
        DB::table('system_identity')->update(['numbering_blocked' => true]);
        $before = importFootprint();

        commitImport($stock)->assertStatus(409)->assertJsonPath('error.code', 'NUMBERING_BLOCKED');
        commitImport($codes)->assertStatus(409)->assertJsonPath('error.code', 'NUMBERING_BLOCKED');
        expect(importFootprint())->toBe($before);
        commitImport($plain)->assertOk()->assertJsonPath('products', 1);
    });

    it('imports 5,000 rows with opening stock in one commit', function () {
        $rows = implode('', array_map(fn ($i) => "Produk $i,P-$i,899".str_pad((string) $i, 9, '0', STR_PAD_LEFT).',Kategori '.($i % 7).',pcs,'.(1000 + $i).",,$i,".(500 + $i)."\n", range(1, 5000)));
        $file = UploadedFile::fake()->createWithContent('produk.csv', "Nama produk,Kode produk,Barcode,Kategori,Satuan,Harga jual,Stok minimum,Stok awal,Harga beli\n".$rows);
        $token = previewImport($file)->assertOk()->json('token');
        $started = microtime(true);
        $response = commitImport($token)->assertOk();
        expect($response->json())->toMatchArray(['products' => 5000, 'categories' => 7, 'stock_lines' => 5000]);
        expect(microtime(true) - $started)->toBeLessThan(25.0);
        expect(Product::query()->count())->toBe(5000)->and(ProductBarcode::query()->count())->toBe(5000)
            ->and(DB::table('stock_movements')->count())->toBe(5000)->and(DB::table('stock_document_lines')->count())->toBe(5000);
        // INV-01/02 for the whole ledger: balances equal the sum of movements, value included.
        $mismatch = DB::selectOne('SELECT count(*) AS n FROM stock_balances b WHERE b.qty_milli <> (SELECT coalesce(sum(qty_milli), 0) FROM stock_movements m WHERE m.product_id = b.product_id AND m.outlet_id = b.outlet_id)
            OR b.value <> (SELECT coalesce(sum(value), 0) FROM stock_movements m WHERE m.product_id = b.product_id AND m.outlet_id = b.outlet_id)');
        expect((int) $mismatch->n)->toBe(0);
    });

    it('generates codes in the P000123 sequence, skipping codes in use as a product code, a barcode, or in the same file', function () {
        DB::statement('ALTER SEQUENCE product_code_seq RESTART WITH 1');
        Product::factory()->create(['code' => 'p000002', 'unit_id' => $this->pcs]);
        $holder = Product::factory()->create(['code' => 'HOLD', 'unit_id' => $this->pcs]);
        ProductBarcode::query()->create(['product_id' => $holder->id, 'code' => 'P000003', 'created_by' => $this->admin->id]);
        $token = previewImport(importCsv([
            prow('A', '', '', '', 'pcs', 1000), prow('B', 'P000004', '', '', 'pcs', 1000), prow('C', '', '', '', 'pcs', 1000), prow('D', '', '', '', 'pcs', 1000),
        ]))->assertOk()->json('token');
        commitImport($token)->assertOk();

        expect(Product::query()->whereIn('name', ['A', 'B', 'C', 'D'])->orderBy('name')->pluck('code', 'name')->all())
            ->toBe(['A' => 'P000001', 'B' => 'P000004', 'C' => 'P000005', 'D' => 'P000006']);
    });
});

/*
 * FT-IMPORT-DUP (D1, owner decision 2026-12-10): before VS15 the same file imported twice added every product
 * without a code or barcode a second time, with a new generated code and its opening stock again; two preview
 * tokens of one file could both be committed. A repeat of content already imported is refused as a whole, a
 * row with neither a code nor a barcode is refused when its name is a product's or is in another row, and
 * products of the same name told apart by a code or a barcode stay allowed (BR-19 has no name uniqueness).
 */

/** One row with a code, one with a barcode only, one with neither. */
function dupRows(): array
{
    return [
        prow('Sabun Mandi Sereh', 'SB-1', '', 'Perawatan', 'pcs', 5000, '', 10, 3000),
        prow('Sampo Lidah Buaya', '', '8990000111222', 'Perawatan', 'pcs', 12000, '', 4, 9000),
        prow('Sikat Gigi Lembut', '', '', '', 'pcs', 7000, '', 6, 4000),
    ];
}

describe('FT-IMPORT-DUP repeated and ambiguous imports', function () {
    it('refuses a file whose content was imported already, whatever its row order, spacing, case or format, and writes nothing', function () {
        $first = commitImport(previewImport(importCsv(dupRows()))->assertOk()->json('token'))->assertOk();
        $document = $first->json('document');
        expect($document)->toStartWith('TB-')->and(DB::table('product_imports')->count())->toBe(1);
        $before = importFootprint();
        $stock = DB::table('stock_balances')->sum('qty_milli');

        // The same content: other row order, extra spaces, other case, as XLSX instead of CSV.
        $rows = dupRows();
        $again = previewImport(importXlsx([
            prow('  sikat   gigi lembut ', '', '', '', 'PCS', 7000, '', 6, 4000),
            $rows[1],
            prow('SABUN MANDI SEREH', 'sb-1', '', 'perawatan', 'pcs', 5000, '', 10, 3000),
        ]))->assertStatus(422);
        $message = $again->json('error.fields.file.0');
        expect($message)->toStartWith('Isi file ini sama dengan impor yang sudah berhasil pada ')
            ->and($message)->toContain("(stok awal {$document}), jadi tidak diimpor lagi")
            ->and($message)->toEndWith('Bila ingin menambah produk, buat file yang hanya berisi produk baru.');
        expect(importFootprint())->toBe($before)
            ->and((int) DB::table('stock_balances')->sum('qty_milli'))->toBe((int) $stock)
            ->and(Product::query()->where('name', 'Sikat Gigi Lembut')->count())->toBe(1);

        // Other content is not a repeat: a changed price is checked row by row, and the name is a product's now.
        $changed = previewImport(importCsv([prow('Sikat Gigi Lembut', '', '', '', 'pcs', 7500, '', 6, 4000)]))->assertOk();
        expect($changed->json('token'))->toBeNull()
            ->and($changed->json('rows.0.errors.0'))->toStartWith('Nama Sikat Gigi Lembut sudah dipakai produk Sikat Gigi Lembut');
    });

    it('commits only the first of two preview tokens of one file and refuses the second with the reason', function () {
        $first = previewImport(importCsv(dupRows()))->assertOk()->json('token');
        $second = previewImport(importCsv(array_reverse(dupRows())))->assertOk()->json('token');
        expect($first)->not->toBe($second);

        commitImport($first)->assertOk()->assertJsonPath('products', 3);
        $before = importFootprint();
        $refused = commitImport($second)->assertStatus(422);
        expect($refused->json('error.fields.file.0'))->toStartWith('Isi file ini sama dengan impor yang sudah berhasil pada ');
        expect(importFootprint())->toBe($before)
            ->and(DB::table('idempotency_keys')->where('key', $second)->exists())->toBeFalse()
            ->and(DB::table('product_imports')->count())->toBe(1)
            ->and(Product::query()->count())->toBe(3)
            ->and(DB::table('stock_movements')->count())->toBe(3);
        // The first token still replays its own result.
        commitImport($first)->assertOk()->assertJsonPath('replayed', true)->assertJsonPath('products', 3);
    });

    it('refuses rows without a code or barcode whose name is already a product or is in another row, with row numbers and what to do', function () {
        Product::factory()->create(['code' => 'LB-1', 'name' => 'Lip Balm Stroberi', 'unit_id' => $this->pcs]);
        Product::factory()->create(['code' => 'BD-1', 'name' => 'Bedak Lama', 'unit_id' => $this->pcs, 'is_active' => false]);
        $before = importFootprint();

        $response = previewImport(importCsv([
            prow('lip balm  stroberi', '', '', '', 'pcs', 1000),            // 2: a product of that name exists
            prow('BEDAK LAMA', '', '', '', 'pcs', 1000),                    // 3: also an inactive one
            prow('Masker Wajah', '', '', '', 'pcs', 1000),                  // 4: same name in rows 5 and 6
            prow('masker wajah', '', '', '', 'pcs', 1000),                  // 5
            prow('Masker Wajah', 'MW-2', '', '', 'pcs', 1000),              // 6: has a code, so it is told apart
            prow('Lip Balm Stroberi', '', '8990000333444', '', 'pcs', 1000), // 7: has a barcode, so it is told apart
            prow('Toner Mawar', '', '', '', 'pcs', 1000),                   // 8: a new name
        ]))->assertOk();
        $errors = collect($response->json('rows'))->keyBy('row')->map(fn ($r) => $r['errors']);

        expect($response->json('token'))->toBeNull()
            ->and($response->json('totals.invalid'))->toBe(4)->and($response->json('totals.valid'))->toBe(3)
            ->and($errors[2])->toBe(['Nama lip balm stroberi sudah dipakai produk Lip Balm Stroberi, dan baris ini tidak punya kode atau barcode, jadi tidak jelas apakah ini produk yang sama. Bila produknya sudah ada, hapus baris ini; bila produk lain, isi Kode produk atau Barcode yang membedakannya.'])
            ->and($errors[3])->toBe(['Nama BEDAK LAMA sudah dipakai produk Bedak Lama, dan baris ini tidak punya kode atau barcode, jadi tidak jelas apakah ini produk yang sama. Bila produknya sudah ada, hapus baris ini; bila produk lain, isi Kode produk atau Barcode yang membedakannya.'])
            ->and($errors[4])->toBe(['Nama Masker Wajah juga ada di baris 5 dan 6, dan baris ini tidak punya kode atau barcode. Gabungkan menjadi satu baris, atau isi Kode produk atau Barcode yang membedakannya.'])
            ->and($errors[5])->toBe(['Nama masker wajah juga ada di baris 4 dan 6, dan baris ini tidak punya kode atau barcode. Gabungkan menjadi satu baris, atau isi Kode produk atau Barcode yang membedakannya.'])
            ->and($errors[6])->toBe([])->and($errors[7])->toBe([])->and($errors[8])->toBe([]);
        expect(importFootprint())->toBe($before);
    });

    it('still imports products of one name that a code or a barcode tells apart (BR-19)', function () {
        Product::factory()->create(['code' => 'PN-1', 'name' => 'Pensil 2B', 'unit_id' => $this->pcs]);
        $token = previewImport(importCsv([
            prow('Pensil 2B', 'PN-2', '', '', 'pcs', 3000, '', 5, 1500),
            prow('Pensil 2B', '', '8990000555666', '', 'pcs', 3000, '', 5, 1500),
        ]))->assertOk()->json('token');
        commitImport($token)->assertOk()->assertJsonPath('products', 2)->assertJsonPath('stock_lines', 2);

        expect(Product::query()->where('name', 'Pensil 2B')->count())->toBe(3)
            ->and((int) DB::table('stock_movements')->sum('qty_milli'))->toBe(10_000);
    });

    it('checks the names again at commit time', function () {
        $token = previewImport(importCsv([prow('Kapas Wajah', '', '', '', 'pcs', 2000, '', 3, 1000)]))->assertOk()->json('token');
        Product::factory()->create(['code' => 'KP-1', 'name' => 'kapas wajah', 'unit_id' => $this->pcs]);
        $before = importFootprint();

        commitImport($token)->assertStatus(422)->assertJsonPath('error.fields.file.0', '1 baris tidak lolos pemeriksaan ulang karena data berubah sejak pratinjau. Periksa file lagi.');
        expect(importFootprint())->toBe($before)->and(DB::table('product_imports')->count())->toBe(0);
    });

    it('keeps one import per fingerprint in the database, also past the application checks', function () {
        commitImport(previewImport(importCsv(dupRows()))->assertOk()->json('token'))->assertOk();
        $row = (array) DB::table('product_imports')->first();
        unset($row['id']);

        // Each insert in its own savepoint, so the failure of one does not abort the test's transaction.
        expect(fn () => DB::transaction(fn () => DB::table('product_imports')->insert($row)))->toThrow(UniqueConstraintViolationException::class);
        expect(fn () => DB::transaction(fn () => DB::table('product_imports')->insert(array_merge($row, ['fingerprint' => str_repeat('Z', 64)]))))
            ->toThrow(QueryException::class, 'product_imports_fingerprint_ck');
        expect(DB::table('product_imports')->count())->toBe(1);
    });
});
