<?php

namespace App\Support\Catalog\Import;

use App\Models\Category;
use App\Models\Outlet;
use App\Models\User;
use App\Support\Audit;
use App\Support\BusinessTime;
use App\Support\Catalog\CatalogVersion;
use App\Support\Commit;
use App\Support\CommitResult;
use App\Support\IssuanceRegister;
use App\Support\Numbering;
use App\Support\NumberingFence;
use App\Support\Stock\Receiving;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Product import (CAP-12, D-07, commit C-16 of docs/03 §5). Two steps:
 *
 *  - preview: reads and checks the file and writes nothing. When no row has an error it keeps the raw rows in the
 *    cache for 30 minutes under a random token of this user and outlet; the token is the idempotency key of the
 *    commit ("Import uses its preview token as the key", docs/03 §6);
 *  - commit: one transaction through Commit::run. After the key claim the rows are read back from the cache and
 *    checked again against the locked catalog (the catalog may have changed), then categories, products and
 *    barcodes are inserted, the opening stock is posted as one TB document *Stok awal (impor)* through
 *    Receiving::post (ledger, balances, last cost, numbering and issuance register), the catalog version is bumped
 *    last (step f) and one `import.completed` audit entry is written. A repeat of the same token replays the stored
 *    response without reading the cache; nothing is written twice.
 *
 * Repeats (D1, owner decision 2026-12-10): a file whose content, normalized (ImportValidator::fingerprint), is
 * the same as an import that already succeeded is refused at the preview and again at the commit, and the
 * product_imports row of each import holds that fingerprint under a unique index. Commits of imports are
 * serialized by an advisory lock taken before the rows are checked again, so a second preview token of the
 * same file waits for the first commit and then sees it; should anything get past that, the unique index
 * rolls the whole second commit back. Rows that could duplicate a product unnoticed are refused by the row
 * rules (ImportValidator::checkNames).
 *
 * Products get codes the way ProductWriter does (P000123 from product_code_seq, skipping codes in use), but drawn
 * in one batch and registered once, with the highest value, in the issuance register (docs/09 §8: only the
 * high-water mark matters, so a batch of 5,000 costs one fsync and not 5,000).
 */
final class ProductImporter
{
    public const ACTION = 'products.import.store';

    public const TTL_MINUTES = 30;

    /** Rows shown in the preview table; rows with errors come first. */
    public const SHOWN_ROWS = 200;

    private const CHUNK = 400;

    /** Advisory lock that serializes import commits; distinct from OpsLock, NumberingFence and the test barrier. */
    public const LOCK_KEY = 7_160_212_003;

    public static function cacheKey(string $token): string
    {
        return 'product-import:'.$token;
    }

    /**
     * Checks a file and keeps it for the commit when it is clean. Writes no catalog data.
     *
     * @return array{token: ?string, totals: array<string, int>, rows: list<array<string, mixed>>, hidden: int, ignored: list<string>}
     *
     * @throws ImportFileException
     */
    public static function preview(User $user, Outlet $outlet, string $path, string $extension): array
    {
        $read = ImportReader::read($path, $extension);
        $checked = ImportValidator::validate($read['rows'], $user);

        // Checked before the row errors: a file imported once fails the row rules the second time (its codes
        // and names are in the catalog then), and the owner should read why the whole file is refused.
        $repeat = $checked['fingerprint'] === null ? null : self::repeatMessage($checked['fingerprint']);
        if ($repeat !== null) {
            throw new ImportFileException($repeat);
        }

        $token = null;
        if ($checked['errorRows'] === 0) {
            $token = (string) Str::uuid();
            Cache::put(self::cacheKey($token), [
                'user_id' => $user->id, 'outlet_id' => $outlet->id, 'rows' => $read['rows'], 'fingerprint' => $checked['fingerprint'],
            ], now()->addMinutes(self::TTL_MINUTES));
        }

        $bad = array_values(array_filter($checked['rows'], fn (array $r) => $r['errors'] !== []));
        $good = array_values(array_filter($checked['rows'], fn (array $r) => $r['errors'] === []));
        $shown = array_slice([...$bad, ...$good], 0, self::SHOWN_ROWS);

        return [
            'token' => $token,
            'totals' => [
                'rows' => count($checked['rows']),
                'valid' => count($good),
                'invalid' => count($bad),
                'categories' => count($checked['newCategories']),
                'stock_lines' => $checked['stockLines'],
            ],
            'rows' => array_map(fn (array $r) => [
                'row' => $r['row'], 'name' => $r['name'], 'code' => $r['code'], 'category' => $r['category'], 'unit' => $r['unit'],
                'price' => $r['price'], 'stock_milli' => $r['stock_milli'], 'errors' => $r['errors'],
            ], $shown),
            'hidden' => count($checked['rows']) - count($shown),
            'ignored' => $read['ignored'],
        ];
    }

    /**
     * @return CommitResult response: products, categories, stock_lines, document (the TB number or null)
     */
    public static function commit(User $user, Outlet $outlet, string $token): CommitResult
    {
        return Commit::run($user, self::ACTION, $token, ['preview_token' => $token], function () use ($user, $outlet, $token): CommitResult {
            // One import commit at a time: a concurrent one (another preview token of the same file included)
            // waits here, at most the transaction's lock_timeout (then BUSY, nothing written), and then checks
            // everything below against the catalog the first one committed.
            DB::select('SELECT pg_advisory_xact_lock(?)', [self::LOCK_KEY]);

            $entry = Cache::get(self::cacheKey($token));
            if (! is_array($entry) || ($entry['user_id'] ?? null) !== $user->id || ($entry['outlet_id'] ?? null) !== $outlet->id
                || ! is_string($entry['fingerprint'] ?? null)) {
                throw ValidationException::withMessages(['file' => 'Pratinjau sudah kedaluwarsa. Periksa file lagi.']);
            }
            $repeat = self::repeatMessage($entry['fingerprint']);
            if ($repeat !== null) {
                throw ValidationException::withMessages(['file' => $repeat]);
            }

            $checked = ImportValidator::validate($entry['rows'], $user);
            if ($checked['errorRows'] > 0) {
                throw ValidationException::withMessages(['file' => $checked['errorRows'].' baris tidak lolos pemeriksaan ulang karena data berubah sejak pratinjau. Periksa file lagi.']);
            }
            // The fingerprint of what is written now (the same as the preview's unless a permission changed).
            $fingerprint = (string) $checked['fingerprint'];
            $repeat = $fingerprint === $entry['fingerprint'] ? null : self::repeatMessage($fingerprint);
            if ($repeat !== null) {
                throw ValidationException::withMessages(['file' => $repeat]);
            }

            $response = self::write($user, $outlet, $checked);
            DB::table('product_imports')->insert([
                'fingerprint' => $fingerprint, 'outlet_id' => $outlet->id, 'user_id' => $user->id, 'rows' => count($checked['rows']),
                'products' => $response['products'], 'document_number' => $response['document'], 'created_at' => now(),
            ]);
            DB::afterCommit(fn () => Cache::forget(self::cacheKey($token)));

            return new CommitResult($response, 'product_import', null);
        }, $outlet->id);
    }

    /** Null when no import with this fingerprint has succeeded; otherwise the Indonesian refusal. */
    private static function repeatMessage(string $fingerprint): ?string
    {
        $done = DB::table('product_imports')->where('fingerprint', $fingerprint)->first(['created_at', 'document_number']);
        if ($done === null) {
            return null;
        }
        $when = CarbonImmutable::parse($done->created_at)->setTimezone(BusinessTime::zone())->format('d/m/Y H:i');
        $document = $done->document_number === null ? '' : " (stok awal {$done->document_number})";

        return "Isi file ini sama dengan impor yang sudah berhasil pada {$when}{$document}, jadi tidak diimpor lagi: "
            .'produk dan stok awalnya akan tercatat dua kali. Bila ingin menambah produk, buat file yang hanya berisi produk baru.';
    }

    /**
     * @param  array{rows: list<array<string, mixed>>, newCategories: list<string>, stockLines: int}  $checked
     * @return array{products: int, categories: int, stock_lines: int, document: ?string}
     */
    private static function write(User $user, Outlet $outlet, array $checked): array
    {
        $rows = $checked['rows'];

        // Categories that do not exist yet; a concurrent import of the same name just reuses it.
        $created = 0;
        foreach ($checked['newCategories'] as $name) {
            $id = DB::selectOne(
                'INSERT INTO categories (name, is_active, version, updated_by, created_at, updated_at) VALUES (?, true, 1, ?, now(), now()) ON CONFLICT DO NOTHING RETURNING id',
                [$name, $user->id],
            )?->id;
            if ($id !== null) {
                $created++;
                Audit::record('category.created', Category::query()->find($id), ['name' => $name, 'source' => 'import'], $name, $outlet->id, $user);
            }
        }
        $categoryIds = [];
        foreach (array_chunk(array_map(mb_strtolower(...), $checked['newCategories']), 500) as $chunk) {
            foreach (DB::table('categories')->whereIn(DB::raw('lower(name)'), $chunk)->get(['id', 'name']) as $c) {
                $categoryIds[mb_strtolower($c->name)] = (int) $c->id;
            }
        }

        // Codes for the rows that came without one.
        $need = count(array_filter($rows, fn (array $r) => $r['code'] === null));
        $generated = $need > 0 ? self::generateCodes($need, $rows) : [];
        foreach ($rows as $i => $row) {
            if ($row['code'] === null) {
                $rows[$i]['code'] = array_shift($generated);
            }
            if ($row['category'] !== null && $row['category_id'] === null) {
                $rows[$i]['category_id'] = $categoryIds[mb_strtolower($row['category'])] ?? null;
            }
        }

        $now = now();
        foreach (array_chunk($rows, self::CHUNK) as $chunk) {
            DB::table('products')->insert(array_map(fn (array $r) => [
                'code' => $r['code'], 'name' => $r['name'], 'category_id' => $r['category_id'], 'unit_id' => $r['unit_id'],
                'price' => $r['price'], 'min_stock_milli' => $r['min_stock_milli'], 'track_stock' => true, 'is_sellable' => true,
                'is_active' => true, 'version' => 1, 'created_by' => $user->id, 'created_at' => $now, 'updated_at' => $now,
            ], $chunk));
        }
        $ids = [];
        foreach (array_chunk(array_map(fn (array $r) => mb_strtolower($r['code']), $rows), 1000) as $chunk) {
            foreach (DB::table('products')->whereIn(DB::raw('lower(code)'), $chunk)->get(['id', 'code']) as $p) {
                $ids[mb_strtolower($p->code)] = (int) $p->id;
            }
        }

        $barcodes = [];
        $lines = [];
        foreach ($rows as $row) {
            $id = $ids[mb_strtolower($row['code'])];
            foreach ($row['barcodes'] as $barcode) {
                $barcodes[] = ['product_id' => $id, 'code' => $barcode, 'created_by' => $user->id];
            }
            if ($row['stock_milli'] > 0) {
                $lines[] = ['product_id' => $id, 'entered_qty_milli' => $row['stock_milli'], 'unit_cost' => $row['unit_cost']];
            }
        }
        foreach (array_chunk($barcodes, 1500) as $chunk) {
            DB::table('product_barcodes')->insert($chunk);
        }

        // Opening stock: one TB document through the normal receiving path (ledger, balances, cost, number, register).
        $number = null;
        if ($lines !== []) {
            $documentId = Receiving::post($user, $outlet, $lines, ['source' => 'import', 'note' => 'Stok awal (impor)']);
            $number = Receiving::response($documentId)['number'];
        }

        CatalogVersion::bump();
        $response = ['products' => count($rows), 'categories' => $created, 'stock_lines' => count($lines), 'document' => $number];
        Audit::record('import.completed', null, $response, 'Impor produk', $outlet->id, $user);

        return $response;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<string> $count codes P000123, none in use as a product code, a barcode or elsewhere in the file
     */
    private static function generateCodes(int $count, array $rows): array
    {
        Numbering::assertOpen();
        NumberingFence::enter();
        $used = [];
        foreach ($rows as $row) {
            if ($row['code'] !== null) {
                $used[mb_strtolower($row['code'])] = true;
            }
            foreach ($row['barcodes'] as $barcode) {
                $used[mb_strtolower($barcode)] = true;
            }
        }

        $codes = [];
        while (count($codes) < $count) {
            $values = array_map(
                fn ($r) => (int) $r->n,
                DB::select("SELECT nextval('product_code_seq') AS n FROM generate_series(1, ?)", [$count - count($codes)]),
            );
            IssuanceRegister::productCode(max($values));
            $candidates = array_map(fn (int $n) => 'P'.str_pad((string) $n, 6, '0', STR_PAD_LEFT), $values);
            $lower = array_map(strtolower(...), $candidates);
            foreach (array_chunk($lower, 1000) as $chunk) {
                foreach (DB::table('products')->whereIn(DB::raw('lower(code)'), $chunk)->pluck('code') as $taken) {
                    $used[mb_strtolower($taken)] = true;
                }
                foreach (DB::table('product_barcodes')->whereIn(DB::raw('lower(code)'), $chunk)->pluck('code') as $taken) {
                    $used[mb_strtolower($taken)] = true;
                }
            }
            foreach ($candidates as $candidate) {
                if (! isset($used[strtolower($candidate)])) {
                    $used[strtolower($candidate)] = true;
                    $codes[] = $candidate;
                }
            }
        }

        return $codes;
    }
}
