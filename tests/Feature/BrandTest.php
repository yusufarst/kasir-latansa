<?php

use App\Models\Outlet;
use App\Support\Catalog\ReferenceData;
use Illuminate\Support\Facades\File;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * FT-BRAND-01 (docs/06 §3, D-10, KASIR-GAP-023): brand.logo serves `lockup` or `mark` from the files volume with
 * nosniff and, for SVG, a sandbox CSP; another variant or a missing file is 404 and the pages get no logo, so the
 * sign-in page and the sidebar show the wordmark (asserted in E2E-UI-01); no logo file is in the repository and
 * none can reach the image. The logo files here are synthetic and removed after each test.
 */

const BRAND_DIR = 'app/private/branding';

// A logo already provisioned on this machine is moved aside for the test and put back after it.
beforeEach(function () {
    $this->withoutVite();
    $this->kept = storage_path(BRAND_DIR.'-kept-by-test');
    if (is_dir(storage_path(BRAND_DIR)) && ! is_dir($this->kept)) {
        File::moveDirectory(storage_path(BRAND_DIR), $this->kept);
    }
    File::deleteDirectory(storage_path(BRAND_DIR));
});

afterEach(function () {
    File::deleteDirectory(storage_path(BRAND_DIR));
    if (is_dir($this->kept)) {
        File::moveDirectory($this->kept, storage_path(BRAND_DIR));
    }
});

function provisionLogo(string $variant, string $ext): string
{
    File::ensureDirectoryExists(storage_path(BRAND_DIR));
    $path = storage_path(BRAND_DIR."/$variant.$ext");
    if ($ext === 'svg') {
        file_put_contents($path, '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><rect width="10" height="10"/></svg>');
    } else {
        $image = imagecreatetruecolor(4, 4);
        imagepng($image, $path);
        imagedestroy($image);
    }

    return $path;
}

describe('FT-BRAND-01 private logo (D-10)', function () {
    it('serves an SVG logo with nosniff and a sandbox CSP', function () {
        provisionLogo('lockup', 'svg');
        $response = $this->get('/media/brand/lockup')->assertOk()
            ->assertHeader('Content-Type', 'image/svg+xml')->assertHeader('X-Content-Type-Options', 'nosniff');
        expect($response->headers->get('Content-Security-Policy'))->toContain("default-src 'none'")->toContain('sandbox');
    });

    it('serves a PNG mark with nosniff, and prefers the SVG when both exist', function () {
        provisionLogo('mark', 'png');
        $this->get('/media/brand/mark')->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');
        provisionLogo('mark', 'svg');
        $this->get('/media/brand/mark')->assertOk()->assertHeader('Content-Type', 'image/svg+xml');
    });

    it('answers 404 for another variant, a path trick or a missing file', function () {
        $this->get('/media/brand/lockup')->assertNotFound();
        $this->get('/media/brand/mark')->assertNotFound();
        provisionLogo('lockup', 'svg');
        foreach (['other', 'lockup.svg', '..%2Flockup', 'LOCKUP'] as $variant) {
            $this->get("/media/brand/$variant")->assertNotFound();
        }
        // Only the two names are files of the volume; anything else placed there is never served.
        file_put_contents(storage_path(BRAND_DIR.'/favicon.svg'), '<svg xmlns="http://www.w3.org/2000/svg"/>');
        $this->get('/media/brand/favicon')->assertNotFound();
    });

    it('tells the pages which logo exists, so the sign-in page and the sidebar fall back to the wordmark', function () {
        ReferenceData::install();
        $outlet = Outlet::factory()->create(['code' => 'LTS1']);
        $owner = userWithRole('owner', [$outlet]);
        $this->get('/login')->assertOk()->assertInertia(fn (Assert $p) => $p->where('brand', ['lockup' => false, 'mark' => false]));
        $this->actingAs($owner)->get('/settings/device')->assertOk()->assertInertia(fn (Assert $p) => $p->where('brand', ['lockup' => false, 'mark' => false]));
        provisionLogo('lockup', 'png');
        auth()->logout();
        $this->get('/login')->assertInertia(fn (Assert $p) => $p->where('brand', ['lockup' => true, 'mark' => false]));
    });

    it('keeps logo files out of the repository and out of the image build context', function () {
        $root = base_path();
        $skip = ['.git', 'vendor', 'node_modules', 'storage', 'public/build', 'test-results', 'playwright-report'];
        $found = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            fn (SplFileInfo $f) => ! in_array(ltrim(substr($f->getPathname(), strlen($root)), '/'), $skip, true),
        ));
        foreach ($iterator as $file) {
            $relative = ltrim(substr($file->getPathname(), strlen($root)), '/');
            if (preg_match('/\.(svg|png|jpe?g|webp|gif)$/i', $relative) && (preg_match('/logo|lockup|branding/i', $relative))) {
                $found[] = $relative;
            }
        }
        expect($found)->toBe([]);
        // The volume directory is ignored by git as a whole, and the image build context leaves the logo out.
        expect(array_map('trim', file(storage_path('app/private/.gitignore'))))->toContain('*')
            ->and(array_map('trim', file(base_path('.dockerignore'))))->toContain('storage/app/private/branding');
    });
});
