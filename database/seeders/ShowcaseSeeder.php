<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\ProductPack;
use App\Models\Sale;
use App\Models\Shift;
use App\Models\User;
use App\Support\ApiError;
use App\Support\Audit;
use App\Support\Barcode\Ean13;
use App\Support\BusinessTime;
use App\Support\Catalog\ProductPhotos;
use App\Support\Catalog\ProductWriter;
use App\Support\Commit;
use App\Support\CommitResult;
use App\Support\Money;
use App\Support\Ops\DestructiveGuard;
use App\Support\Ops\SystemIdentity;
use App\Support\Permissions;
use App\Support\Sales\Checkout;
use App\Support\Sales\SaleReturn;
use App\Support\Sales\SaleVoid;
use App\Support\Shifts\ShiftCash;
use App\Support\Stock\Issue;
use App\Support\Stock\Receiving;
use App\Support\Stock\StockCorrection;
use App\Support\Stock\StockCount;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Seeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon as IlluminateCarbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use stdClass;

/**
 * Rich synthetic preview dataset for a stationery (ATK) shop: about 60 more products with generated
 * illustrations, and up to 14 months of trading for the main outlet (3 months for the second one) with
 * shifts, sales, voids, returns, receivings, issues and stock counts.
 *
 * Runs after DemoSeeder (its outlets, users and P000001..P000012) and creates every record only through
 * the real domain services, one commit at a time with a fresh client_uuid, so numbering, the stock ledger,
 * moving-average costing, sale-line cost snapshots, audits and shift reconciliation are the ones the app
 * itself writes. The only liberty taken is time: each simulated moment sets the test clock (restored in a
 * finally), which every service reads. Approval tokens cannot be backdated (their expiry is checked
 * against the database clock), so voids, returns and discounts are done by the Admin Operasional (the
 * Owner at the second outlet), who holds those permissions and needs no approval.
 *
 * Deterministic: mt_srand(20261211) and mt_rand only; dates are relative to today in Asia/Jakarta.
 * Refuses production and any database that holds a sale (docs/09 §4, FT-DB-02).
 */
class ShowcaseSeeder extends Seeder
{
    private const SEED = 20261211;

    /** A weekly receiving tops up the products that have fallen to this percentage of their par level. */
    private const REORDER_PERCENT = 55;

    /**
     * New catalog rows: name, category, unit code, price (0 = not priced yet), minimum stock in units,
     * popularity 1-10, flags. Flags: ean (EAN-13 barcode), pack:Name:factor, untracked, service
     * (sold in bulk, no stock), retire (deactivated at the end of the history), late (no restock in the last
     * 40% of the history). All names and prices are invented.
     *
     * @var list<array{0: string, 1: string, 2: string, 3: int, 4: int, 5: int, 6: string}>
     */
    private const CATALOG = [
        ['Kertas HVS A3 70 gsm', 'Kertas', 'rim', 98000, 3, 3, ''],
        ['Kertas HVS A4 80 gsm', 'Kertas', 'rim', 61000, 5, 8, 'ean pack:Dus:5'],
        ['Kertas HVS F4 80 gsm', 'Kertas', 'rim', 65000, 5, 5, 'ean'],
        ['Kertas HVS A4 75 gsm lama', 'Kertas', 'rim', 52000, 3, 2, 'retire late'],
        ['Kertas buram A4', 'Kertas', 'rim', 36000, 4, 4, ''],
        ['Kertas warna A4 campur', 'Kertas', 'pak', 34000, 4, 4, ''],
        ['Kertas stiker A4 putih', 'Kertas', 'pak', 27000, 4, 3, ''],
        ['Kertas karton manila', 'Kertas', 'lbr', 2000, 20, 4, ''],
        ['Buku tulis 58 lembar', 'Buku', 'pcs', 6000, 20, 9, 'ean pack:Lusin:12'],
        ['Buku tulis kotak-kotak', 'Buku', 'pcs', 6500, 15, 6, ''],
        ['Buku gambar A4', 'Buku', 'pcs', 9000, 10, 5, 'ean'],
        ['Buku gambar A3', 'Buku', 'pcs', 0, 5, 2, ''],
        ['Buku folio bergaris 100 lembar', 'Buku', 'pcs', 17000, 8, 5, ''],
        ['Buku nota kecil', 'Buku', 'pcs', 8000, 8, 4, ''],
        ['Buku agenda harian', 'Buku', 'pcs', 38000, 3, 2, 'ean'],
        ['Pulpen biru 0,5 mm', 'Alat Tulis', 'pcs', 3500, 24, 10, 'ean pack:Lusin:12'],
        ['Pulpen merah 0,5 mm', 'Alat Tulis', 'pcs', 3500, 12, 5, 'pack:Lusin:12'],
        ['Pulpen tinta cair biru lama', 'Alat Tulis', 'pcs', 5000, 5, 2, 'retire late'],
        ['Pensil mekanik 0,5 mm', 'Alat Tulis', 'pcs', 7500, 10, 5, 'ean'],
        ['Isi pensil mekanik 0,5 mm', 'Alat Tulis', 'ktk', 4500, 10, 4, ''],
        ['Pensil warna 12 warna', 'Alat Tulis', 'ktk', 18000, 6, 5, 'ean'],
        ['Pensil warna 24 warna', 'Alat Tulis', 'ktk', 32000, 4, 3, ''],
        ['Spidol whiteboard hitam', 'Alat Tulis', 'pcs', 9500, 10, 5, 'ean'],
        ['Spidol whiteboard biru', 'Alat Tulis', 'pcs', 9500, 6, 3, ''],
        ['Penanda teks kuning', 'Alat Tulis', 'pcs', 6500, 10, 4, ''],
        ['Penghapus karet hitam', 'Alat Tulis', 'pcs', 2500, 20, 6, ''],
        ['Rautan pensil logam', 'Alat Tulis', 'pcs', 3000, 15, 4, ''],
        ['Pita koreksi', 'Alat Tulis', 'pcs', 8500, 8, 4, 'ean'],
        ['Map snelhecter plastik', 'Map & Arsip', 'pcs', 3000, 20, 6, ''],
        ['Map kertas folio', 'Map & Arsip', 'pcs', 1500, 30, 7, ''],
        ['Ordner A4 punggung lebar', 'Map & Arsip', 'pcs', 32000, 4, 3, ''],
        ['Box file folio', 'Map & Arsip', 'pcs', 26000, 4, 2, ''],
        ['Clear holder 20 lembar', 'Map & Arsip', 'pcs', 14000, 6, 3, ''],
        ['Pembatas map 10 lembar', 'Map & Arsip', 'pak', 7000, 8, 3, ''],
        ['Klip binder kecil isi 12', 'Map & Arsip', 'ktk', 6000, 10, 4, ''],
        ['Map kancing merah lama', 'Map & Arsip', 'pcs', 3500, 10, 2, 'retire late'],
        ['Stapler kecil', 'Perlengkapan Kantor', 'pcs', 16000, 5, 3, 'ean'],
        ['Isi staples no. 10', 'Perlengkapan Kantor', 'ktk', 3000, 15, 5, ''],
        ['Lakban coklat 2 inci', 'Perlengkapan Kantor', 'rol', 9000, 10, 5, ''],
        ['Double tape 1 inci', 'Perlengkapan Kantor', 'rol', 6000, 10, 4, ''],
        ['Gunting 6 inci', 'Perlengkapan Kantor', 'pcs', 12000, 6, 3, ''],
        ['Cutter besar', 'Perlengkapan Kantor', 'pcs', 9000, 6, 3, ''],
        ['Lem stik 8 gram', 'Perlengkapan Kantor', 'pcs', 6000, 12, 5, 'ean'],
        ['Lem cair 50 ml', 'Perlengkapan Kantor', 'btl', 5000, 12, 4, ''],
        ['Kalkulator 12 digit', 'Perlengkapan Kantor', 'pcs', 78000, 2, 2, 'ean'],
        ['Tinta printer hitam 60 ml', 'Tinta & Toner', 'btl', 48000, 4, 4, 'ean'],
        ['Tinta printer warna 60 ml', 'Tinta & Toner', 'btl', 48000, 3, 2, ''],
        ['Toner laser hitam kompatibel', 'Tinta & Toner', 'pcs', 285000, 2, 1, ''],
        ['Pita printer dot matrix', 'Tinta & Toner', 'pcs', 62000, 2, 1, ''],
        ['Penggaris plastik 30 cm', 'Perlengkapan Sekolah', 'pcs', 4000, 15, 6, ''],
        ['Penggaris besi 30 cm', 'Perlengkapan Sekolah', 'pcs', 9000, 8, 3, ''],
        ['Busur derajat 180', 'Perlengkapan Sekolah', 'pcs', 4500, 8, 3, ''],
        ['Tempat pensil kain', 'Perlengkapan Sekolah', 'pcs', 18000, 6, 3, ''],
        ['Label nama buku isi 20', 'Perlengkapan Sekolah', 'pak', 5000, 10, 5, ''],
        ['Kertas origami 100 lembar', 'Perlengkapan Sekolah', 'pak', 9000, 6, 3, ''],
        ['Krayon 12 warna', 'Perlengkapan Sekolah', 'ktk', 12000, 6, 4, ''],
        ['Plastik kresek hitam 35 cm', 'Kemasan', 'pak', 12000, 6, 4, ''],
        ['Kantong plastik bening 20x30', 'Kemasan', 'pak', 9000, 6, 3, ''],
        ['Selotip bening 1 inci', 'Kemasan', 'rol', 4500, 15, 6, ''],
        ['Tali rafia', 'Kemasan', 'rol', 7000, 6, 3, ''],
        ['Bubble wrap', 'Kemasan', 'm', 4000, 20, 2, ''],
        ['Amplop coklat A4 isi 100', 'Kemasan', 'pak', 32000, 4, 3, ''],
        ['Amplop putih panjang isi 100', 'Kemasan', 'pak', 21000, 4, 4, ''],
        ['Jasa fotokopi A4 per lembar', 'Layanan', 'lbr', 300, 0, 10, 'untracked service'],
        ['Jasa fotokopi warna A4', 'Layanan', 'lbr', 1500, 0, 3, 'untracked service'],
        ['Jasa jilid spiral', 'Layanan', 'pcs', 9000, 0, 3, 'untracked service'],
        ['Jasa laminasi A4', 'Layanan', 'lbr', 5000, 0, 3, 'untracked service'],
    ];

    /** Popularity (1-10) of the DemoSeeder products by code; the others are not sold (no price) or not for sale. */
    private const DEMO_POPULARITY = [
        'P000001' => 8, 'P000002' => 5, 'P000003' => 10, 'P000004' => 8, 'P000005' => 4, 'P000006' => 5,
        'P000007' => 9, 'P000008' => 5, 'P000009' => 2, 'P000010' => 3, 'P000011' => 1, 'P000012' => 1,
    ];

    /** Purchase cost as a percentage of the selling price, by category. */
    private const COST_PERCENT = [
        'Kertas' => 78, 'Buku' => 70, 'Alat Tulis' => 62, 'Map & Arsip' => 66, 'Perlengkapan Kantor' => 68,
        'Tinta & Toner' => 74, 'Perlengkapan Sekolah' => 64, 'Kemasan' => 60, 'Perlengkapan Toko' => 65,
    ];

    /** Illustration colour per category (RGB). */
    private const PALETTE = [
        'Kertas' => [66, 133, 214], 'Buku' => [205, 82, 82], 'Alat Tulis' => [60, 160, 120], 'Map & Arsip' => [232, 168, 56],
        'Perlengkapan Kantor' => [120, 100, 180], 'Tinta & Toner' => [40, 150, 190], 'Perlengkapan Sekolah' => [224, 120, 60],
        'Kemasan' => [160, 120, 80], 'Layanan' => [90, 110, 130], 'Perlengkapan Toko' => [100, 100, 120],
    ];

    private const SUPPLIERS = [
        'Kertas' => 'CV Berkah Kertas', 'Buku' => 'CV Berkah Kertas', 'Tinta & Toner' => 'UD Tinta Prima',
        'Kemasan' => 'UD Sinar Plastik',
    ];

    /** @var array<int, array<string, mixed>> product id => planning facts */
    private array $meta = [];

    /** @var array<string, int> payment method name => id */
    private array $methods = [];

    /** @var array<int, list<int>> outlet id => recent completed sale ids a return may pick from */
    private array $pool = [];

    /** @var list<array{0: int, 1: int, 2: Closure}> today's events: minute, sequence, work */
    private array $events = [];

    private int $skipped = 0;

    private string $tickKey = '';

    private int $tickSecond = 0;

    private int $barcodeSeq = 0;

    public function run(): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('ShowcaseSeeder tidak boleh dijalankan di production.');
        }
        // docs/09 §4: a database that says production, or holds any sale, is refused whatever APP_ENV says.
        if (($refusal = app(DestructiveGuard::class)->seedRefusal('ShowcaseSeeder')) !== null) {
            throw new RuntimeException($refusal);
        }
        app(SystemIdentity::class)->ensure(SystemIdentity::DISPOSABLE);

        $users = User::query()->whereIn('username', ['owner1', 'admin1', 'kasir1', 'kasir2', 'kasir_lts2'])->get()->keyBy('username');
        $outlets = Outlet::query()->whereIn('code', ['LTS1', 'LTS2'])->get()->keyBy('code');
        if ($users->count() < 5 || $outlets->count() < 2 || ! Product::query()->where('code', 'P000001')->exists()) {
            throw new RuntimeException('ShowcaseSeeder membutuhkan data DemoSeeder (jalankan DemoSeeder lebih dulu).');
        }

        $days = max(7, (int) config('kasir.showcase_days', 425));
        $zone = BusinessTime::zone();
        $real = CarbonImmutable::now($zone);
        $today = $real->startOfDay();
        $realMinute = (int) $real->format('G') * 60 + (int) $real->format('i');
        $this->methods = DB::table('payment_methods')->where('is_active', true)->pluck('id', 'name')->map(fn ($id) => (int) $id)->all();

        $main = [
            'outlet' => $outlets['LTS1'], 'cashiers' => [$users['kasir1'], $users['kasir2']], 'supervisor' => $users['admin1'],
            'days' => $days, 'all' => true, 'min' => 4, 'max' => 9, 'forced' => true, 'empties' => 3, 'lows' => 5, 'draft' => true,
        ];
        $branch = [
            'outlet' => $outlets['LTS2'], 'cashiers' => [$users['kasir_lts2']], 'supervisor' => $users['owner1'],
            'days' => min($days, 92), 'all' => false, 'min' => 3, 'max' => 6, 'forced' => false, 'empties' => 1, 'lows' => 2, 'draft' => false,
        ];

        // Photos first, on the real clock: they are files, not history.
        $photos = $this->makePhotos();
        $previous = Carbon::getTestNow();
        auth()->setUser($users['admin1']);

        try {
            mt_srand(self::SEED);
            $this->setClock($today->subDays($days)->addMinutes(380));
            $this->seedCatalog($users['admin1'], $photos);
            $this->buildMeta();

            for ($d = $days; $d >= 0; $d--) {
                $day = $today->subDays($d);
                $this->events = [];
                foreach ([$main, $branch] as $outlet) {
                    if ($d <= $outlet['days']) {
                        $this->planDay($outlet, $day, $d, $realMinute);
                    }
                }
                $this->runDay($day);
            }
        } finally {
            $this->setClock($previous);
            $guard = auth()->guard();
            if (method_exists($guard, 'forgetUser')) {
                $guard->forgetUser();
            }
        }

        $this->summary($days);
    }

    // -------------------------------------------------------------------------------------------------
    // The simulated clock
    // -------------------------------------------------------------------------------------------------

    private function setClock(mixed $instant): void
    {
        Carbon::setTestNow($instant);
        CarbonImmutable::setTestNow($instant);
        IlluminateCarbon::setTestNow($instant);
    }

    /** Moves the clock to `$minute` of `$day` (WIB); events in the same minute get increasing seconds. */
    private function tick(CarbonImmutable $day, int $minute): void
    {
        $key = $day->format('Ymd').'-'.$minute;
        $this->tickSecond = $key === $this->tickKey ? min(59, $this->tickSecond + 1) : 0;
        $this->tickKey = $key;
        $this->setClock($day->addMinutes($minute)->addSeconds($this->tickSecond));
    }

    private function event(int $minute, Closure $work): void
    {
        $this->events[] = [$minute, count($this->events), $work];
    }

    private function runDay(CarbonImmutable $day): void
    {
        usort($this->events, fn (array $a, array $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        foreach ($this->events as [$minute, , $work]) {
            $this->tick($day, $minute);
            $work();
        }
        $this->events = [];
    }

    // -------------------------------------------------------------------------------------------------
    // Catalog
    // -------------------------------------------------------------------------------------------------

    /** @return array<string, string> product name => photo hash, for about 70% of the new products */
    private function makePhotos(): array
    {
        $hashes = [];
        mt_srand(self::SEED);
        foreach (self::CATALOG as [$name, $category]) {
            if (mt_rand(1, 100) > 70) {
                continue;
            }
            $path = $this->illustrate($category, $name);
            try {
                $hashes[$name] = ProductPhotos::store(new UploadedFile($path, 'ilustrasi.png', 'image/png', null, true));
            } finally {
                @unlink($path);
            }
        }

        return $hashes;
    }

    /**
     * A flat drawing of the item in the category colour with its short name. Generated by this seeder with
     * GD: original artwork, no third-party source.
     */
    private function illustrate(string $category, string $name): string
    {
        [$r, $g, $b] = self::PALETTE[$category] ?? [90, 120, 160];
        $im = imagecreatetruecolor(800, 800);
        $bg = imagecolorallocate($im, 244, 245, 247);
        $main = imagecolorallocate($im, $r, $g, $b);
        $dark = imagecolorallocate($im, intdiv($r * 6, 10), intdiv($g * 6, 10), intdiv($b * 6, 10));
        $light = imagecolorallocate($im, min(255, $r + 80), min(255, $g + 80), min(255, $b + 80));
        $white = imagecolorallocate($im, 255, 255, 255);
        imagefilledrectangle($im, 0, 0, 799, 799, $bg);

        switch ($category) {
            case 'Kertas':
                foreach ([2, 1, 0] as $i) {
                    imagefilledrectangle($im, 200 + $i * 24, 140 + $i * 24, 560 + $i * 24, 600 + $i * 24, $i === 0 ? $white : $light);
                    imagerectangle($im, 200 + $i * 24, 140 + $i * 24, 560 + $i * 24, 600 + $i * 24, $dark);
                }
                for ($y = 200; $y < 560; $y += 40) {
                    imageline($im, 240, $y, 520, $y, $light);
                }
                break;
            case 'Buku':
                imagefilledrectangle($im, 220, 130, 580, 620, $main);
                imagefilledrectangle($im, 220, 130, 270, 620, $dark);
                imagefilledrectangle($im, 320, 220, 540, 330, $white);
                imagerectangle($im, 320, 220, 540, 330, $dark);
                break;
            case 'Alat Tulis':
                imagesetthickness($im, 64);
                imageline($im, 250, 580, 520, 250, $main);
                imagesetthickness($im, 1);
                imagefilledpolygon($im, [190, 650, 218, 570, 262, 612], $dark);
                imagefilledellipse($im, 560, 210, 90, 90, $light);
                break;
            case 'Map & Arsip':
                imagefilledrectangle($im, 190, 170, 400, 250, $dark);
                imagefilledrectangle($im, 190, 230, 610, 600, $main);
                imagefilledrectangle($im, 190, 300, 610, 600, $light);
                imagerectangle($im, 190, 230, 610, 600, $dark);
                break;
            case 'Perlengkapan Kantor':
                imagefilledrectangle($im, 180, 440, 620, 520, $dark);
                imagefilledrectangle($im, 200, 340, 600, 450, $main);
                imagefilledellipse($im, 520, 395, 60, 60, $light);
                break;
            case 'Tinta & Toner':
                imagefilledrectangle($im, 300, 300, 500, 620, $main);
                imagefilledrectangle($im, 350, 220, 450, 300, $dark);
                imagefilledrectangle($im, 335, 170, 465, 220, $light);
                imagefilledellipse($im, 400, 470, 110, 110, $white);
                break;
            case 'Perlengkapan Sekolah':
                imagefilledrectangle($im, 130, 320, 670, 470, $light);
                imagerectangle($im, 130, 320, 670, 470, $dark);
                for ($x = 160; $x < 660; $x += 30) {
                    imageline($im, $x, 320, $x, intdiv($x, 30) % 2 === 0 ? 380 : 352, $dark);
                }
                break;
            case 'Kemasan':
                imagefilledrectangle($im, 200, 260, 600, 620, $main);
                imagefilledpolygon($im, [200, 260, 600, 260, 540, 190, 260, 190], $dark);
                imagefilledrectangle($im, 370, 190, 430, 620, $light);
                break;
            default:
                imagefilledrectangle($im, 230, 380, 570, 600, $main);
                imagefilledrectangle($im, 270, 180, 530, 400, $white);
                imagerectangle($im, 270, 180, 530, 400, $dark);
                imagefilledellipse($im, 400, 500, 60, 60, $light);
        }

        $label = Str::limit(implode(' ', array_slice(explode(' ', Str::ascii($name)), 0, 3)), 28, '');
        imagestring($im, 5, intdiv(800 - imagefontwidth(5) * strlen($label), 2), 700, $label, $dark);

        $path = (string) tempnam(sys_get_temp_dir(), 'kasir-ilustrasi');
        imagepng($im, $path);

        return $path;
    }

    /** @param  array<string, string>  $photos */
    private function seedCatalog(User $admin, array $photos): void
    {
        $units = DB::table('units')->pluck('id', 'code');
        $categories = [];
        foreach (array_values(array_unique(array_column(self::CATALOG, 1))) as $name) {
            $categories[$name] = Category::query()->firstOrCreate(['name' => $name])->id;
        }

        foreach (self::CATALOG as [$name, $category, $unit, $price, $min, $pop, $flagText]) {
            $flags = $flagText === '' ? [] : explode(' ', $flagText);
            $barcodes = in_array('ean', $flags, true) ? [$this->ean13()] : [];
            $packs = [];
            foreach ($flags as $flag) {
                if (str_starts_with($flag, 'pack:')) {
                    [, $packName, $factor] = explode(':', $flag);
                    $packs[] = ['id' => null, 'name' => $packName, 'factor' => (int) $factor, 'barcode' => $barcodes === [] ? null : $this->ean13()];
                }
            }
            $data = [
                'name' => $name,
                'code' => null,
                'category_id' => $categories[$category],
                'unit_id' => (int) $units[$unit],
                'price' => $price > 0 ? $price : null,
                'min_stock_milli' => $min * 1000,
                'track_stock' => ! in_array('untracked', $flags, true),
                'is_sellable' => true,
                'barcodes' => $barcodes,
                'photo_sha256' => $photos[$name] ?? null,
                'remove_photo' => false,
            ] + ($packs === [] ? [] : ['packs' => $packs]);

            Commit::run($admin, 'products.store', (string) Str::uuid(), $data, function () use ($admin, $data): CommitResult {
                $product = ProductWriter::create($admin, $data);

                return new CommitResult(['product_id' => $product->id, 'code' => $product->code], 'product', $product->id);
            });
        }
    }

    /** An invented EAN-13 (prefix 8998877) with a valid check digit. */
    private function ean13(): string
    {
        $base = '8998877'.str_pad((string) ++$this->barcodeSeq, 5, '0', STR_PAD_LEFT);

        return $base.Ean13::check($base);
    }

    /** Planning facts of every product (price, stock tracking, popularity, cost, pack) read from the catalog. */
    private function buildMeta(): void
    {
        $specs = [];
        foreach (self::CATALOG as [$name, , , , , $pop, $flagText]) {
            $specs[$name] = ['pop' => $pop, 'flags' => $flagText === '' ? [] : explode(' ', $flagText)];
        }
        $rows = DB::table('products as p')->join('units as u', 'u.id', '=', 'p.unit_id')->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->orderBy('p.id')
            ->get(['p.id', 'p.code', 'p.name', 'p.price', 'p.track_stock', 'p.is_sellable', 'p.is_active', 'p.min_stock_milli', 'u.allows_decimal', 'c.name as category']);
        foreach ($rows as $row) {
            $spec = $specs[$row->name] ?? ['pop' => self::DEMO_POPULARITY[$row->code] ?? 3, 'flags' => []];
            $pack = ProductPack::query()->where('product_id', $row->id)->where('is_active', true)->orderBy('id')->first();
            $price = (int) $row->price;
            $this->meta[(int) $row->id] = [
                'price' => $price,
                'track' => (bool) $row->track_stock,
                'dec' => (bool) $row->allows_decimal,
                'sellable' => (bool) $row->is_sellable && $price > 0,
                'active' => (bool) $row->is_active,
                'pop' => $spec['pop'],
                'min' => intdiv((int) $row->min_stock_milli, 1000),
                'service' => in_array('service', $spec['flags'], true),
                'retire' => in_array('retire', $spec['flags'], true),
                'late' => in_array('late', $spec['flags'], true),
                'cost' => $price > 0 ? intdiv($price * (self::COST_PERCENT[$row->category] ?? 65), 100) : 5000,
                'category' => (string) $row->category,
                'packId' => $pack?->id,
                'packFactor' => $pack === null ? 0 : intdiv((int) $pack->factor_milli, 1000),
                'branch' => mt_rand(1, 100) <= 65,
            ];
        }
    }

    // -------------------------------------------------------------------------------------------------
    // Planning one day
    // -------------------------------------------------------------------------------------------------

    /** @param  array<string, mixed>  $o */
    private function planDay(array $o, CarbonImmutable $day, int $d, int $realMinute): void
    {
        $first = $d === $o['days'];
        if (! $first && $d > 35 && mt_rand(1, 100) <= 2) {
            return; // the shop was closed that day; the last five weeks are never skipped, so presets always have data
        }
        $today = $d === 0;
        $outlet = $o['outlet'];
        $sup = $o['supervisor'];
        $dow = (int) $day->format('N');
        $dom = (int) $day->format('j');
        $idx = $o['days'] - $d;
        $progress = intdiv($idx * 100, $o['days']);
        $forced = $o['forced'] ? [5 => 'diff', 4 => 'return', 3 => 'void'][$d] ?? null : null;

        if (! $today) {
            if ($first) {
                $this->event(400, fn () => $this->receive($o, true, 0));
            } elseif ($dow === 1) {
                $this->event(420, fn () => $this->receive($o, false, $progress));
            }
        }

        $state = new stdClass;
        $state->shift = [];
        foreach ($this->segments($o, $day, $d, $dow, $realMinute) as $k => $seg) {
            $key = 'c'.$k;
            $user = $seg['user'];
            $float = $today ? 200000 : [200000, 200000, 300000, 500000][mt_rand(0, 3)];
            $this->event($seg['open'], fn () => $state->shift[$key] = $this->openShift($user, $outlet, $float));

            foreach ($this->minutes($seg['lo'], $seg['hi'], $seg['n']) as $i => $minute) {
                $voidLater = ! $today && (mt_rand(1, 100) <= 2 || ($forced === 'void' && $k === 0 && $i === 1));
                $ref = new stdClass;
                $ref->id = null;
                $this->event($minute, function () use ($o, $user, $voidLater, $ref): void {
                    $ref->id = $this->sell($o, $user, false, $voidLater);
                });
                if ($voidLater) {
                    $this->event($minute + mt_rand(1, 4), fn () => $this->voidSale($sup, $o, $ref->id));
                }
            }
            if (! $today && mt_rand(1, 100) <= 30) {
                $amount = [10000, 15000, 20000, 25000, 50000][mt_rand(0, 4)];
                $this->event(mt_rand($seg['lo'], $seg['hi']), fn () => $this->moveCash($user, $state->shift[$key], 'out', $amount, 'beli_keperluan'));
            }
            if (! $today && mt_rand(1, 100) <= 8) {
                $this->event($seg['lo'] + 1, fn () => $this->moveCash($user, $state->shift[$key], 'in', 100000, 'tambah_modal'));
            }

            $diff = $this->difference($forced === 'diff' && $k === 0);
            $deposit = ! $today && mt_rand(1, 100) <= 50;
            if ($seg['end'] === 'closed') {
                $this->event($seg['close'], fn () => $this->endShift($user, $state->shift[$key], $diff, true, $deposit));
            } elseif ($seg['end'] === 'counted') {
                $this->event($seg['close'], fn () => $this->endShift($user, $state->shift[$key], -5000, false, false));
            }
        }

        if (! $today) {
            $cover = mt_rand(1, 100) <= 18 ? mt_rand(1, 3) : 0;
            $returns = $forced === 'return' || mt_rand(1, 100) <= 13 ? 1 + (mt_rand(1, 100) <= 20 ? 1 : 0) : 0;
            if ($cover > 0 || $returns > 0) {
                $this->event(490, fn () => $state->shift['sup'] = $this->openShift($sup, $outlet, 500000));
                foreach ($this->minutes(500, 1100, $cover) as $minute) {
                    $this->event($minute, function () use ($o, $sup): void {
                        $this->sell($o, $sup, true, false);
                    });
                }
                for ($i = 0; $i < $returns; $i++) {
                    $this->event(mt_rand(700, 1100), fn () => $this->returnSale($sup, $o));
                }
                $supDiff = $this->difference(false);
                $this->event(1226 + mt_rand(0, 9), fn () => $this->endShift($sup, $state->shift['sup'], $supDiff, true, false));
            }
            if ($dom === 12) {
                $this->event(1240, fn () => $this->monthlyIssue($o, $sup, (int) $day->format('n')));
            }
            if ($idx % 91 === 45 || ($o['days'] < 60 && $idx === intdiv($o['days'], 2))) {
                $this->event(1245, fn () => $this->stockCount($o, $sup, true, 12));
            }
        }

        if ($d === 1) {
            // The final state: some products empty, some low, an unfinished count, retired products deactivated.
            $this->event(1280, fn () => $this->finalize($o, $sup));
            if ($o['draft']) {
                $this->event(1320, fn () => $this->retire($sup));
                $this->event(1330, fn () => $this->stockCount($o, $sup, false, 3));
            }
        }
    }

    /**
     * The shifts of the day. Ordinary days: one cashier from 07:45 to 20:00-20:25, or (30% of days at the main
     * outlet) two in turn. Today: kasir2's shift counted but not closed, kasir1's still open, compressed into
     * the minutes that have really passed.
     *
     * @param  array<string, mixed>  $o
     * @return list<array{user: User, open: int, lo: int, hi: int, close: int, n: int, end: string}>
     */
    private function segments(array $o, CarbonImmutable $day, int $d, int $dow, int $realMinute): array
    {
        $cashiers = $o['cashiers'];
        if ($d === 0) {
            $hi = max(10, $realMinute - 1);
            if (count($cashiers) > 1) {
                $open = max(1, intdiv($hi * 5, 100));
                $to = max($open + 1, intdiv($hi * 45, 100));
                $close = max($to + 1, intdiv($hi * 50, 100));
                $second = max($close + 1, intdiv($hi * 55, 100));

                return [
                    ['user' => $cashiers[1], 'open' => $open, 'lo' => $open + 1, 'hi' => $to, 'close' => $close, 'n' => 3, 'end' => 'counted'],
                    ['user' => $cashiers[0], 'open' => $second, 'lo' => $second + 1, 'hi' => max($second + 1, $hi - 1), 'close' => $hi, 'n' => 5, 'end' => 'open'],
                ];
            }
            $open = max(1, intdiv($hi * 30, 100));

            return [['user' => $cashiers[0], 'open' => $open, 'lo' => $open + 1, 'hi' => max($open + 1, $hi - 1), 'close' => $hi, 'n' => 2, 'end' => 'open']];
        }

        $month = (int) $day->format('n');
        $n = $dow === 7 ? mt_rand(3, 5) : mt_rand($o['min'], $o['max']);
        if ($month === 7 || $month === 12) {
            $n = min(12, $n + mt_rand(2, 4)); // the start of the school year, and the end of the year
        }
        $split = count($cashiers) > 1 && mt_rand(1, 100) <= 30;
        $firstCashier = mt_rand(0, count($cashiers) - 1);
        $closeLate = 1200 + mt_rand(0, 25);
        if (! $split) {
            return [['user' => $cashiers[$firstCashier], 'open' => 465, 'lo' => 480, 'hi' => 1170, 'close' => $closeLate, 'n' => $n, 'end' => 'closed']];
        }
        $half = intdiv($n + 1, 2);

        return [
            ['user' => $cashiers[$firstCashier], 'open' => 465, 'lo' => 480, 'hi' => 840, 'close' => 860, 'n' => $half, 'end' => 'closed'],
            ['user' => $cashiers[($firstCashier + 1) % count($cashiers)], 'open' => 865, 'lo' => 880, 'hi' => 1170, 'close' => $closeLate, 'n' => $n - $half, 'end' => 'closed'],
        ];
    }

    /** @return list<int> $n sorted minutes in [$lo, $hi] */
    private function minutes(int $lo, int $hi, int $n): array
    {
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $out[] = mt_rand($lo, $hi);
        }
        sort($out);

        return $out;
    }

    /** The cash difference of a close: about 10% of shifts are a little over or short (or `$force`). */
    private function difference(bool $force): int
    {
        if (! $force && mt_rand(1, 100) > 10) {
            return 0;
        }

        return mt_rand(1, 100) <= 60 ? [-500, -1000, -2000, -5000, -10000][mt_rand(0, 4)] : [500, 1000, 2000][mt_rand(0, 2)];
    }

    // -------------------------------------------------------------------------------------------------
    // Shifts
    // -------------------------------------------------------------------------------------------------

    /** C-12, the body of ShiftController::store, in its own commit. */
    private function openShift(User $user, Outlet $outlet, int $float): int
    {
        $result = Commit::run($user, 'shifts.store', (string) Str::uuid(), ['outlet_id' => $outlet->id, 'opening_float' => $float], function () use ($user, $outlet, $float): CommitResult {
            $shift = Shift::query()->create([
                'outlet_id' => $outlet->id, 'user_id' => $user->id, 'status' => 'OPEN', 'opening_float' => $float,
                'opened_at' => now(), 'business_date' => BusinessTime::date(),
            ]);
            Audit::record('shift.opened', $shift, ['opening_float' => $float], null, $outlet->id, $user);

            return new CommitResult(['shift_id' => $shift->id], 'shift', $shift->id);
        }, $outlet->id);

        return (int) $result->resultId;
    }

    private function moveCash(User $user, int $shiftId, string $direction, int $amount, string $reason): void
    {
        ShiftCash::move($user, Shift::query()->findOrFail($shiftId), [
            'client_uuid' => (string) Str::uuid(), 'direction' => $direction, 'amount' => $amount, 'reason' => $reason, 'note' => null,
        ]);
    }

    /**
     * An optional deposit of the cash above the float, then the blind count of what the drawer should hold
     * plus `$diff` and, when `$close`, the close with its difference note.
     */
    private function endShift(User $user, int $shiftId, int $diff, bool $close, bool $deposit): void
    {
        $shift = Shift::query()->findOrFail($shiftId);
        if ($deposit) {
            $excess = ShiftCash::totals($shiftId)['expected_cash'] - (int) $shift->opening_float - 100000;
            if ($excess >= 100000) {
                $this->moveCash($user, $shiftId, 'out', intdiv($excess, 50000) * 50000, 'setor_owner');
            }
        }
        $expected = ShiftCash::totals($shiftId)['expected_cash'];
        $counted = max(0, $expected + $diff);
        ShiftCash::count($user, $shift, ['client_uuid' => (string) Str::uuid(), 'counted_cash' => $counted, 'denominations' => null]);
        if ($close) {
            ShiftCash::close($user, Shift::query()->findOrFail($shiftId), [
                'client_uuid' => (string) Str::uuid(),
                'note' => $counted === $expected ? null : 'Selisih ditemukan saat hitung kas penutup.',
            ]);
        }
    }

    // -------------------------------------------------------------------------------------------------
    // Sales, voids, returns
    // -------------------------------------------------------------------------------------------------

    /** @return array<int, int> product id => quantity in thousandths, tracked products only */
    private function balances(int $outletId): array
    {
        return array_map('intval', DB::table('stock_balances')->where('outlet_id', $outletId)->pluck('qty_milli', 'product_id')->all());
    }

    /**
     * One checkout at the cashier's counter; returns the sale id, or null when nothing could be sold.
     * Only the supervisor discounts (a cashier would need an approval token, which cannot be backdated).
     *
     * @param  array<string, mixed>  $o
     */
    private function sell(array $o, User $user, bool $discount, bool $voidLater): ?int
    {
        /** @var Outlet $outlet */
        $outlet = $o['outlet'];
        $lines = $this->cart($this->balances($outlet->id));
        if ($lines === []) {
            return null;
        }
        $subtotal = array_sum(array_map(fn (array $l) => Money::lineAmount($l['qty_milli'], $l['expected_price']), $lines));
        $total = $subtotal;
        $request = [];
        if ($discount && $subtotal >= 10000 && Permissions::flagOn('KASIR_DISCOUNT') && mt_rand(1, 100) <= 55) {
            if (mt_rand(0, 1) === 0) {
                $bp = [500, 1000][mt_rand(0, 1)];
                $request = ['type' => 'percent', 'value' => $bp];
                $total = $subtotal - Money::percent($subtotal, $bp);
            } else {
                $amount = $subtotal >= 50000 ? 5000 : 1000;
                $request = ['type' => 'amount', 'value' => $amount];
                $total = $subtotal - $amount;
            }
        }

        try {
            $result = Checkout::run($user, $outlet, [
                'client_uuid' => (string) Str::uuid(),
                'lines' => $lines,
                'payments' => $this->payments($total),
            ] + ($request === [] ? [] : ['discount' => $request]));
        } catch (ApiError $e) {
            if ($e->errorCode === 'INSUFFICIENT_STOCK') {
                $this->skipped++;

                return null;
            }
            throw $e;
        }

        $id = (int) $result->response['sale_id'];
        if (! $voidLater) {
            $this->pool[$outlet->id][] = $id;
            if (count($this->pool[$outlet->id]) > 60) {
                array_shift($this->pool[$outlet->id]);
            }
        }

        return $id;
    }

    /**
     * One to four lines picked by popularity among what can be sold now (tracked products need stock).
     *
     * @param  array<int, int>  $stock
     * @return list<array{product_id: int, qty_milli: int, expected_price: int}>
     */
    private function cart(array $stock): array
    {
        $eligible = [];
        foreach ($this->meta as $id => $m) {
            if (! $m['active'] || ! $m['sellable']) {
                continue;
            }
            if ($m['track'] && ($stock[$id] ?? 0) < ($m['dec'] ? 500 : 1000)) {
                continue;
            }
            $eligible[$id] = $m['pop'];
        }
        $want = (int) $this->weighted([1 => 45, 2 => 40, 3 => 12, 4 => 3]);
        $lines = [];
        for ($i = 0; $i < $want && $eligible !== []; $i++) {
            $id = (int) $this->weighted($eligible);
            unset($eligible[$id]);
            $m = $this->meta[$id];
            $qty = $this->quantity($m);
            if ($m['track']) {
                $qty = min($qty, $m['dec'] ? intdiv($stock[$id], 500) * 500 : intdiv($stock[$id], 1000) * 1000);
            }
            if ($qty > 0) {
                $lines[] = ['product_id' => $id, 'qty_milli' => $qty, 'expected_price' => $m['price']];
            }
        }

        return $lines;
    }

    /** @param  array<string, mixed>  $m */
    private function quantity(array $m): int
    {
        if ($m['dec']) {
            return [1000, 1500, 2000, 3000, 5000][mt_rand(0, 4)];
        }
        if ($m['service']) {
            return [1, 1, 2, 2, 3, 5, 10, 20][mt_rand(0, 7)] * 1000;
        }
        $choices = $m['price'] >= 30000 ? [1, 1, 1, 1, 2] : ($m['price'] >= 8000 ? [1, 1, 1, 2, 3] : [1, 1, 2, 2, 3, 4, 5, 10]);

        return $choices[mt_rand(0, count($choices) - 1)] * 1000;
    }

    /**
     * Mostly cash, then QRIS, transfer, debit and credit card; 6% of larger sales split between a
     * non-cash part and cash (BR-07: applied amounts equal the total exactly).
     *
     * @return list<array<string, int|string>>
     */
    private function payments(int $total): array
    {
        $cash = $this->methods['Tunai'];
        if ($total >= 4000 && mt_rand(1, 100) <= 6) {
            $part = intdiv(intdiv($total * 4, 10), 1000) * 1000;
            if ($part >= 1000 && $part < $total) {
                return [$this->nonCash($part), ['payment_method_id' => $cash, 'tendered' => $this->tendered($total - $part)]];
            }
        }

        return mt_rand(1, 100) <= 52 ? [['payment_method_id' => $cash, 'tendered' => $this->tendered($total)]] : [$this->nonCash($total)];
    }

    /** @return array{payment_method_id: int, amount: int, reference: string} */
    private function nonCash(int $amount): array
    {
        $pick = mt_rand(1, 100);
        $name = $pick <= 55 ? 'QRIS' : ($pick <= 70 ? 'Transfer' : ($pick <= 93 ? 'Debit' : 'Kartu kredit'));

        return ['payment_method_id' => $this->methods[$name] ?? $this->methods['QRIS'], 'amount' => $amount, 'reference' => 'REF'.mt_rand(100000, 999999)];
    }

    /** The banknotes handed over for a cash amount due: exact, or rounded up to a common note. */
    private function tendered(int $due): int
    {
        $up = fn (int $step): int => intdiv($due + $step - 1, $step) * $step;
        $options = [$due, $up(1000), $up(5000), $up(10000)];
        if ($due >= 20000) {
            $options[] = $up(50000);
            $options[] = $up(100000);
        }

        return $options[mt_rand(0, count($options) - 1)];
    }

    /** @param  array<string, mixed>  $o */
    private function voidSale(User $by, array $o, ?int $saleId): void
    {
        if ($saleId === null) {
            return;
        }
        SaleVoid::run($by, $o['outlet'], Sale::query()->findOrFail($saleId), [
            'client_uuid' => (string) Str::uuid(),
            'reason' => ['salah_input', 'pelanggan_batal', 'pembayaran_gagal'][mt_rand(0, 2)],
            'note' => null,
        ]);
    }

    /**
     * A return of one line of a recent sale by the supervisor, from the supervisor's own open shift: cash
     * back when the sale had cash (BR-11). Small refunds only, so the drawer never goes negative.
     *
     * @param  array<string, mixed>  $o
     */
    private function returnSale(User $by, array $o): void
    {
        /** @var Outlet $outlet */
        $outlet = $o['outlet'];
        $pool = $this->pool[$outlet->id] ?? [];
        for ($try = 0; $try < 6 && $pool !== []; $try++) {
            $saleId = $pool[mt_rand(max(0, count($pool) - 40), count($pool) - 1)];
            $lines = DB::table('sale_lines')->where('sale_id', $saleId)->whereColumn('returned_qty_milli', '<', 'qty_milli')->orderBy('line_no')->get()->values();
            if ($lines->isEmpty() || DB::table('sales')->where('id', $saleId)->value('status') !== 'COMPLETED') {
                continue;
            }
            $line = $lines[mt_rand(0, $lines->count() - 1)];
            $left = (int) $line->qty_milli - (int) $line->returned_qty_milli;
            $qty = $left >= 2000 && mt_rand(0, 1) === 1 ? 1000 : $left;
            if (Money::mulDiv((int) $line->net_amount, $qty, (int) $line->qty_milli) > 100000) {
                continue;
            }
            $reason = ['berubah_pikiran', 'salah_barang', 'salah_barang', 'rusak', 'kedaluwarsa'][mt_rand(0, 4)];
            SaleReturn::run($by, $outlet, Sale::query()->findOrFail($saleId), [
                'client_uuid' => (string) Str::uuid(),
                'lines' => [['sale_line_id' => (int) $line->id, 'qty_milli' => $qty, 'restock' => ! in_array($reason, ['rusak', 'kedaluwarsa'], true)]],
                'reason' => $reason,
                'note' => null,
                'refund_method_id' => (int) SaleReturn::defaultRefundMethod($saleId),
            ]);

            return;
        }
    }

    // -------------------------------------------------------------------------------------------------
    // Stock documents
    // -------------------------------------------------------------------------------------------------

    /**
     * A receiving: the opening stock (everything up to its par level) or the weekly top-up of what has
     * fallen under REORDER_PERCENT of par. Unit costs drift upward with a little noise, so the moving
     * average moves; some lines come in the product's pack at a small pack discount.
     *
     * @param  array<string, mixed>  $o
     */
    private function receive(array $o, bool $initial, int $progress): void
    {
        /** @var Outlet $outlet */
        $outlet = $o['outlet'];
        $stock = $this->balances($outlet->id);
        $lines = [];
        $supplier = [];
        foreach ($this->meta as $id => $m) {
            if (! $m['track'] || ! $m['active'] || ! $m['sellable'] || ! ($o['all'] || $m['branch'])) {
                continue;
            }
            if (! $initial && $m['late'] && $progress > 60) {
                continue;
            }
            $par = $this->par($m, $o);
            $have = $stock[$id] ?? 0;
            if (! $initial && $have > intdiv($par * 1000 * self::REORDER_PERCENT, 100)) {
                continue;
            }
            $need = $par - intdiv($have, 1000);
            if ($need < 1) {
                continue;
            }
            $unitCost = $this->unitCost($m, $progress);
            if ($m['packId'] !== null && $m['packFactor'] > 1 && mt_rand(0, 1) === 1) {
                $packs = max(1, intdiv($need + $m['packFactor'] - 1, $m['packFactor']));
                $lines[] = ['product_id' => $id, 'pack_id' => $m['packId'], 'entered_qty_milli' => $packs * 1000, 'unit_cost' => intdiv($unitCost * $m['packFactor'] * 96, 100)];
            } else {
                $lines[] = ['product_id' => $id, 'entered_qty_milli' => $need * 1000, 'unit_cost' => $unitCost];
            }
            $supplier[$m['category']] = ($supplier[$m['category']] ?? 0) + 1;
        }
        if ($lines === []) {
            return;
        }
        arsort($supplier);
        $main = (string) array_key_first($supplier);
        Receiving::commit($o['supervisor'], $outlet, [
            'client_uuid' => (string) Str::uuid(),
            'lines' => $lines,
            'supplier_name' => $initial ? 'CV Cahaya Grosir ATK' : (self::SUPPLIERS[$main] ?? 'CV Cahaya Grosir ATK'),
            'reference_no' => 'SJ-'.mt_rand(10000, 99999),
            'note' => $initial ? 'Stok awal toko' : null,
        ]);
    }

    /** The par level in units: roughly two to four weeks of what a product sells. */
    private function par(array $m, array $o): int
    {
        $par = max($m['min'] * 2 + 4, intdiv($m['pop'] * 15, 10) + 8);
        if ($m['price'] >= 30000) {
            $par = max($m['min'] * 2, 6) + 2;
        }
        if ($m['dec']) {
            $par *= 3;
        }

        return $o['all'] ? $par : intdiv($par * 6, 10) + 1;
    }

    /** Purchase cost per unit: the category ratio of the price, +6% over the whole history, ±3% noise, rounded to Rp50. */
    private function unitCost(array $m, int $progress): int
    {
        $trend = 1000 + intdiv($progress * 60, 100);
        $noise = 970 + mt_rand(0, 60);
        $cost = intdiv($m['cost'] * $trend * $noise, 1_000_000);

        return max(100, intdiv($cost + 25, 50) * 50);
    }

    /**
     * The monthly issue: a few items written off as damaged (even months) or used by the shop (odd months).
     *
     * @param  array<string, mixed>  $o
     */
    private function monthlyIssue(array $o, User $by, int $month): void
    {
        $stock = $this->balances($o['outlet']->id);
        $pool = [];
        foreach ($this->meta as $id => $m) {
            if ($m['track'] && $m['active'] && ! $m['dec'] && ($stock[$id] ?? 0) >= 3000 && ($o['all'] || $m['branch'])) {
                $pool[] = $id;
            }
        }
        $lines = [];
        for ($i = 0; $i < 3 && $pool !== []; $i++) {
            $pick = mt_rand(0, count($pool) - 1);
            $lines[] = ['product_id' => $pool[$pick], 'entered_qty_milli' => mt_rand(1, 2) * 1000];
            array_splice($pool, $pick, 1);
        }
        if ($lines === []) {
            return;
        }
        Issue::commit($by, $o['outlet'], [
            'client_uuid' => (string) Str::uuid(), 'reason' => $month % 2 === 0 ? 'rusak' : 'dipakai', 'note' => null, 'lines' => $lines,
        ]);
    }

    /**
     * A stock count of `$lines` products with small variances (a unit short or over, mostly right); posted,
     * or left as a draft for the "Perlu perhatian" queue.
     *
     * @param  array<string, mixed>  $o
     */
    private function stockCount(array $o, User $by, bool $post, int $lines): void
    {
        /** @var Outlet $outlet */
        $outlet = $o['outlet'];
        $stock = $this->balances($outlet->id);
        $pool = [];
        foreach ($stock as $id => $qty) {
            $m = $this->meta[$id] ?? null;
            if ($m !== null && $m['track'] && $m['active'] && ! $m['dec']) {
                $pool[] = $id;
            }
        }
        $documentId = (int) StockCount::start($by, $outlet, (string) Str::uuid(), null)->resultId;
        for ($i = 0; $i < $lines && $pool !== []; $i++) {
            $pick = mt_rand(0, count($pool) - 1);
            $id = $pool[$pick];
            array_splice($pool, $pick, 1);
            $counted = max(0, $stock[$id] + [0, 0, 0, 0, -1000, -1000, 1000, -2000][mt_rand(0, 7)]);
            StockCount::upsert($by, $outlet, $documentId, [
                'client_uuid' => (string) Str::uuid(), 'product_id' => $id, 'counted_qty_milli' => $counted, 'version' => null,
            ]);
        }
        if ($post) {
            StockCount::review($by, $outlet, $documentId, (string) Str::uuid());
            StockCount::post($by, $outlet, $documentId, (string) Str::uuid());
        }
    }

    /**
     * The state the preview opens in: a few products written off to empty (damaged or lost) and a few run
     * down to half their minimum, by real issue documents, so "Stok menipis" and "Stok habis" have rows.
     *
     * @param  array<string, mixed>  $o
     */
    private function finalize(array $o, User $by): void
    {
        $stock = $this->balances($o['outlet']->id);
        $pool = [];
        foreach ($this->meta as $id => $m) {
            if ($m['track'] && $m['active'] && ! $m['dec'] && $m['sellable'] && $m['min'] > 0 && ($stock[$id] ?? 0) >= 3000 && ($o['all'] || $m['branch'])) {
                $pool[] = $id;
            }
        }
        for ($i = count($pool) - 1; $i > 0; $i--) {
            $j = mt_rand(0, $i);
            [$pool[$i], $pool[$j]] = [$pool[$j], $pool[$i]];
        }
        $empty = [];
        foreach (array_slice($pool, 0, $o['empties']) as $id) {
            $empty[] = ['product_id' => $id, 'entered_qty_milli' => $stock[$id]];
        }
        $low = [];
        foreach (array_slice($pool, $o['empties'], $o['lows']) as $id) {
            $remove = $stock[$id] - max(1, intdiv($this->meta[$id]['min'], 2)) * 1000;
            if ($remove > 0) {
                $low[] = ['product_id' => $id, 'entered_qty_milli' => $remove];
            }
        }
        foreach ([['rusak', $empty], ['dipakai', $low]] as [$reason, $lines]) {
            if ($lines !== []) {
                Issue::commit($by, $o['outlet'], ['client_uuid' => (string) Str::uuid(), 'reason' => $reason, 'note' => null, 'lines' => $lines]);
            }
        }
    }

    /**
     * Deactivates the products that were phased out (BR-21): they keep their history; what is left on the shelf
     * is first counted out to zero by the Owner, since a product with stock cannot be deactivated (KASIR-GAP-014).
     */
    private function retire(User $by): void
    {
        $owner = User::query()->where('role', 'owner')->orderBy('id')->firstOrFail();
        foreach ($this->meta as $id => $m) {
            if (! $m['retire'] || ! $m['active']) {
                continue;
            }
            foreach (DB::table('stock_balances')->where('product_id', $id)->where('qty_milli', '<>', 0)->orderBy('outlet_id')->get() as $balance) {
                StockCorrection::commit($owner, Outlet::query()->findOrFail($balance->outlet_id), [
                    'client_uuid' => (string) Str::uuid(), 'product_id' => $id, 'counted_qty_milli' => 0,
                ]);
            }
            DB::transaction(fn () => ProductWriter::toggle($by, Product::query()->findOrFail($id)));
            $this->meta[$id]['active'] = false;
        }
    }

    // -------------------------------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------------------------------

    /**
     * A key chosen with probability proportional to its weight.
     *
     * @param  array<int|string, int>  $weights
     */
    private function weighted(array $weights): int|string
    {
        $pick = mt_rand(1, array_sum($weights));
        foreach ($weights as $key => $weight) {
            $pick -= $weight;
            if ($pick <= 0) {
                return $key;
            }
        }

        return array_key_last($weights);
    }

    private function summary(int $days): void
    {
        $count = fn (string $table, ?Closure $where = null): int => (int) ($where ? $where(DB::table($table)) : DB::table($table))->count();
        $this->command?->info(sprintf(
            'Data pratinjau dibuat: %d produk, %d penjualan (%d dibatalkan), %d retur, %d shift (%d dengan selisih kas), %d penerimaan, %d pengeluaran, %d stok opname, %d hari riwayat%s.',
            $count('products'),
            $count('sales'),
            $count('sales', fn ($q) => $q->where('status', 'VOIDED')),
            $count('sale_returns'),
            $count('shifts'),
            $count('shifts', fn ($q) => $q->where('status', 'CLOSED')->where('difference', '<>', 0)),
            $count('stock_documents', fn ($q) => $q->where('type', 'TB')),
            $count('stock_documents', fn ($q) => $q->where('type', 'BK')),
            $count('stock_documents', fn ($q) => $q->where('type', 'SO')->where('status', 'POSTED')),
            $days,
            $this->skipped > 0 ? ", {$this->skipped} penjualan dilewati karena stok kurang" : '',
        ));
    }
}
