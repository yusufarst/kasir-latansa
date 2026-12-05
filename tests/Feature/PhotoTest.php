<?php

use App\Models\Outlet;
use App\Models\Product;
use App\Support\ApiError;
use App\Support\Catalog\ProductPhotos;
use App\Support\Catalog\ReferenceData;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/*
 * FT-PHOTO-01 (docs/06 §4, COMMON-STANDARD §3.7). The app:backup-files part joins with VS11.
 */

/** A JPEG of $w×$h with an EXIF APP1 segment: Orientation and a GPS IFD (latitude ref "S"). */
function jpegWithExif(int $w, int $h, int $orientation): string
{
    $img = imagecreatetruecolor($w, $h);
    imagefilledrectangle($img, 0, 0, intdiv($w, 2), $h, (int) imagecolorallocate($img, 200, 30, 30));
    ob_start();
    imagejpeg($img, null, 90);
    $jpeg = (string) ob_get_clean();

    // TIFF, little endian: IFD0 with Orientation (0x0112) and the GPS IFD pointer (0x8825).
    $ifd0 = pack('v', 2)
        .pack('vvVvv', 0x0112, 3, 1, $orientation, 0)
        .pack('vvVV', 0x8825, 4, 1, 8 + 2 + 24 + 4)
        .pack('V', 0);
    $gps = pack('v', 1).pack('vvVa4', 0x0001, 2, 2, "S\0\0\0").pack('V', 0);
    $tiff = 'II'.pack('v', 42).pack('V', 8).$ifd0.$gps;
    $app1 = "Exif\0\0".$tiff;
    $segment = "\xFF\xE1".pack('n', strlen($app1) + 2).$app1;

    return substr($jpeg, 0, 2).$segment.substr($jpeg, 2);
}

function pngBytes(int $w, int $h, bool $alpha = false): string
{
    $img = imagecreatetruecolor($w, $h);
    if ($alpha) {
        imagesavealpha($img, true);
        imagefill($img, 0, 0, (int) imagecolorallocatealpha($img, 0, 0, 0, 127));
    }
    ob_start();
    imagepng($img);

    return (string) ob_get_clean();
}

function upload(string $bytes, string $name): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'ph');
    file_put_contents($path, $bytes);

    return new UploadedFile($path, $name, null, null, true);
}

/** A PNG whose header claims $w×$h; the body is not a real image (read from the header only). */
function pngHeaderOnly(int $w, int $h): string
{
    $ihdr = pack('NNCCCCC', $w, $h, 8, 2, 0, 0, 0);

    return "\x89PNG\r\n\x1a\n".pack('N', 13).'IHDR'.$ihdr.pack('N', crc32('IHDR'.$ihdr)).str_repeat("\0", 64);
}

beforeEach(function () {
    Storage::fake('local');
    ReferenceData::install();
    $this->outlet = Outlet::factory()->create(['code' => 'LTS1']);
    $this->admin = userWithRole('admin', [$this->outlet]);
    $this->actingAs($this->admin);
});

describe('FT-PHOTO-01', function () {
    it('applies the EXIF orientation, removes all metadata and writes the three variants', function () {
        $sha = ProductPhotos::store(upload(jpegWithExif(400, 200, 6), 'foto.jpg'));
        $disk = Storage::disk('local');

        foreach (['', '-thumb', '-card'] as $suffix) {
            $disk->assertExists("products/{$sha}{$suffix}.webp");
            $bytes = $disk->get("products/{$sha}{$suffix}.webp");
            expect($bytes)->not->toContain('Exif')->not->toContain('GPS');
            expect(substr($bytes, 0, 4))->toBe('RIFF')->and(substr($bytes, 8, 4))->toBe('WEBP');
        }
        expect(hash('sha256', $disk->get("products/{$sha}.webp")))->toBe($sha);

        // Orientation 6 turns the 400×200 landscape into a 200×400 portrait.
        expect(array_slice(getimagesizefromstring($disk->get("products/{$sha}.webp")), 0, 2))->toBe([200, 400]);
        expect(array_slice(getimagesizefromstring($disk->get("products/{$sha}-thumb.webp")), 0, 2))->toBe([320, 320]);
        expect(array_slice(getimagesizefromstring($disk->get("products/{$sha}-card.webp")), 0, 2))->toBe([640, 640]);
    });

    it('limits the main file to 1600 px on the long edge', function () {
        $sha = ProductPhotos::store(upload(pngBytes(2400, 1200), 'besar.png'));
        expect(array_slice(getimagesizefromstring(Storage::disk('local')->get("products/{$sha}.webp")), 0, 2))->toBe([1600, 800]);
    });

    it('accepts JPG, PNG and WebP by content and refuses others', function () {
        ob_start();
        imagewebp(imagecreatetruecolor(50, 50));
        $webp = (string) ob_get_clean();
        ob_start();
        imagegif(imagecreatetruecolor(50, 50));
        $gif = (string) ob_get_clean();

        expect(ProductPhotos::store(upload($webp, 'a.webp')))->toMatch('/^[0-9a-f]{64}$/');
        expect(ProductPhotos::store(upload(pngBytes(50, 50, true), 'png-bernama.jpg')))->toMatch('/^[0-9a-f]{64}$/');
        expect(fn () => ProductPhotos::store(upload($gif, 'a.gif')))->toThrow(ValidationException::class, 'Format foto harus JPG, PNG, atau WebP.');
        expect(fn () => ProductPhotos::store(upload('ini bukan gambar', 'teks.jpg')))->toThrow(ValidationException::class, 'Format foto harus JPG, PNG, atau WebP.');
    });

    it('refuses more than 10 MB and more than 24 megapixels before decoding', function () {
        expect(fn () => ProductPhotos::store(UploadedFile::fake()->create('besar.jpg', 10 * 1024 + 1, 'image/jpeg')))
            ->toThrow(ValidationException::class, 'Ukuran foto maksimal 10 MB. Pilih foto lain.');
        expect(fn () => ProductPhotos::store(upload(pngHeaderOnly(6000, 4001), 'raksasa.png')))
            ->toThrow(ValidationException::class, 'Foto terlalu besar. Maksimal 24 megapiksel.');
        Storage::disk('local')->assertDirectoryEmpty('products');
    });

    it('answers BUSY while the processing slot is held', function () {
        config(['kasir.photo_lock_wait' => 0]);
        $lock = Cache::lock('product-photo', 60);
        $lock->get();
        try {
            ProductPhotos::store(upload(pngBytes(20, 20), 'a.png'));
            $this->fail('expected BUSY');
        } catch (ApiError $e) {
            expect($e->errorCode)->toBe('BUSY');
        } finally {
            $lock->release();
        }
    });

    it('sets, replaces and removes the photo through the product form with audit', function () {
        $this->post('/products', productPayload(['photo' => upload(pngBytes(100, 100), 'a.png')]))->assertSessionHasNoErrors();
        $product = Product::query()->firstOrFail();
        $first = $product->photo_sha256;
        expect($first)->toMatch('/^[0-9a-f]{64}$/');

        $img = imagecreatetruecolor(100, 100);
        imagefill($img, 0, 0, (int) imagecolorallocate($img, 0, 90, 200));
        ob_start();
        imagepng($img);
        $other = (string) ob_get_clean();
        $this->post("/products/{$product->id}", productPayload([
            '_method' => 'put', 'code' => $product->code, 'version' => 1, 'client_uuid' => null, 'photo' => upload($other, 'b.png'),
        ]))->assertSessionHasNoErrors();
        expect($product->fresh()->photo_sha256)->not->toBe($first)->not->toBeNull();

        $this->put("/products/{$product->id}", productPayload(['code' => $product->code, 'version' => 2, 'client_uuid' => null, 'remove_photo' => true]))
            ->assertSessionHasNoErrors();
        expect($product->fresh()->photo_sha256)->toBeNull();
        expect(auditEvents('product.photo_set'))->toHaveCount(2);
        expect(auditEvents('product.photo_removed'))->toHaveCount(1);
    });

    it('requires products.manage to upload', function () {
        $this->actingAs(userWithRole('cashier', [$this->outlet]))
            ->post('/products', productPayload(['photo' => upload(pngBytes(10, 10), 'a.png')]))->assertForbidden();
        Storage::disk('local')->assertDirectoryEmpty('products');
    });

    it('serves photos privately with immutable caching and refuses bad names', function () {
        $sha = ProductPhotos::store(upload(pngBytes(30, 30), 'a.png'));

        $response = $this->get("/media/products/{$sha}-thumb.webp")->assertOk();
        expect($response->headers->get('Content-Type'))->toBe('image/webp');
        expect($response->headers->get('X-Content-Type-Options'))->toBe('nosniff');
        expect($response->headers->get('Cache-Control'))->toContain('private')->toContain('max-age=31536000')->toContain('immutable');

        $this->get('/media/products/'.str_repeat('a', 64).'.webp')->assertNotFound();
        $this->get('/media/products/..%2F..%2F.env')->assertNotFound();
        $this->get("/media/products/{$sha}.png")->assertNotFound();
        $this->get("/media/products/{$sha}-big.webp")->assertNotFound();

        auth()->logout();
        $this->get("/media/products/{$sha}.webp")->assertRedirect('/login');
    });

    it('prunes files unreferenced for 24 hours and keeps referenced ones', function () {
        $kept = ProductPhotos::store(upload(pngBytes(30, 30), 'a.png'));
        Product::factory()->create(['photo_sha256' => $kept]);
        $img = imagecreatetruecolor(30, 30);
        imagefill($img, 0, 0, (int) imagecolorallocate($img, 9, 9, 9));
        ob_start();
        imagepng($img);
        $orphan = ProductPhotos::store(upload((string) ob_get_clean(), 'b.png'));
        $fresh = ProductPhotos::store(upload(pngBytes(31, 31), 'c.png'));
        $disk = Storage::disk('local');
        foreach ([$kept, $orphan] as $sha) {
            foreach (['', '-thumb', '-card'] as $s) {
                touch($disk->path("products/{$sha}{$s}.webp"), now()->subHours(25)->getTimestamp());
            }
        }

        $this->artisan('app:prune')->assertSuccessful();

        $disk->assertExists("products/{$kept}.webp");
        $disk->assertMissing("products/{$orphan}.webp");
        $disk->assertMissing("products/{$orphan}-card.webp");
        $disk->assertExists("products/{$fresh}-thumb.webp");
    });
});
