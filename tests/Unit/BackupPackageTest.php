<?php

use App\Support\Backup\BackupKey;
use App\Support\Backup\Package;
use App\Support\Backup\PackageException;
use App\Support\Backup\PackageWriter;
use App\Support\Backup\Tar;

/*
 * Package format and encryption (docs/09 §6.1–§6.2), part of FT-BACKUP-02 and FT-BACKUP-03:
 * round trip, no plaintext in the file, and every kind of damaged or foreign package refused.
 */

function pkgDir(): string
{
    $dir = sys_get_temp_dir().'/klb-'.bin2hex(random_bytes(6));
    mkdir($dir, 0700);

    return $dir;
}

function pkgKey(): array
{
    $code = BackupKey::generateCode();
    $params = BackupKey::newParameters();
    $pair = BackupKey::keyPair($code, $params);

    return ['code' => $code, 'params' => $params, 'pair' => $pair, 'public' => BackupKey::publicKey($pair), 'id' => BackupKey::keyId(BackupKey::publicKey($pair))];
}

function pkgHeader(array $key, array $overrides = []): array
{
    return $overrides + [
        'instance_id' => '0d9a4f6e-6a64-4f7e-9d1a-2f4a9b1c0e11',
        'key_id' => $key['id'],
        'kdf_salt' => base64_encode($key['params']['salt']),
        'kdf_opslimit' => $key['params']['opslimit'],
        'kdf_memlimit' => $key['params']['memlimit'],
        'created_at' => '2026-12-05T19:00:00Z',
        'kind' => 'manual',
        'app_version' => 'test',
        'schema_version' => '2026_12_05_000800_create_stock_count_lines_table',
        'pg_version' => '18.7',
    ];
}

/** A package with a dump of $dumpSize random bytes, a photo and the register; returns its path. */
function pkgWrite(string $dir, array $key, int $dumpSize = 3_500_000, array $header = []): string
{
    $dump = $dir.'/source.dump';
    file_put_contents($dump, random_bytes($dumpSize));
    $path = $dir.'/test.klb';
    $writer = new PackageWriter($path, pkgHeader($key, $header), $key['public']);
    $writer->addFile(Package::DB_DUMP, $dump);
    $writer->addString('files/products/'.str_repeat('a', 120).'/photo-1.webp', 'RIFF-synthetic-photo');
    $writer->addString(Package::LEDGER, "{\"type\":\"SALE\",\"number\":1}\n");
    $writer->finish(['counts' => ['sales' => 1]]);

    return $path;
}

afterEach(function () {
    foreach (glob(sys_get_temp_dir().'/klb-*') ?: [] as $dir) {
        Package::removeTree($dir);
    }
});

it('formats, normalizes and derives the recovery code deterministically', function () {
    $code = BackupKey::generateCode();
    expect($code)->toMatch('/^([A-Z2-7]{4}-){5}[A-Z2-7]{4}$/');
    expect(BackupKey::normalizeCode(strtolower(str_replace('-', ' ', $code))))->toBe(str_replace('-', '', $code));
    expect(BackupKey::normalizeCode('ABCD-EFGH'))->toBeNull();

    $params = BackupKey::newParameters();
    $a = BackupKey::keyPair($code, $params);
    expect(BackupKey::keyPair(strtolower($code), $params))->toBe($a)
        ->and(BackupKey::keyPair(BackupKey::generateCode(), $params))->not->toBe($a)
        ->and(BackupKey::keyId(BackupKey::publicKey($a)))->toMatch('/^[0-9a-f]{16}$/');
});

it('round-trips a multi-chunk package and keeps no plaintext in the file', function () {
    $dir = pkgDir();
    $key = pkgKey();
    $dump = random_bytes(10);
    $path = pkgWrite($dir, $key);

    expect(Package::header($path))->toMatchArray(['app' => 'kasir-latansa', 'kind' => 'manual', 'key_id' => $key['id']]);
    $raw = file_get_contents($path);
    expect($raw)->not->toContain('RIFF-synthetic-photo')->not->toContain('"number":1')->not->toContain('manifest');

    $manifest = Package::extract($path, $key['pair'], $dir.'/out');
    expect($manifest['info'])->toBe(['counts' => ['sales' => 1]])
        ->and(array_keys($manifest['members']))->toContain(Package::DB_DUMP, Package::LEDGER)
        ->and(hash_file('sha256', $dir.'/out/db.dump'))->toBe(hash_file('sha256', $dir.'/source.dump'))
        ->and(file_get_contents($dir.'/out/files/products/'.str_repeat('a', 120).'/photo-1.webp'))->toBe('RIFF-synthetic-photo');
    expect(Package::verify($path, $key['pair']))->toBe($manifest);
});

it('carries the key derivation parameters, so a package opens with only the code', function () {
    $dir = pkgDir();
    $key = pkgKey();
    $path = pkgWrite($dir, $key, 1000);
    $h = Package::header($path);
    $pair = BackupKey::keyPair($key['code'], ['salt' => base64_decode($h['kdf_salt']), 'opslimit' => $h['kdf_opslimit'], 'memlimit' => $h['kdf_memlimit']]);

    expect(Package::verify($path, $pair)['kdf_salt'])->toBe($h['kdf_salt']);
});

it('returns the package checksum and size it wrote', function () {
    $dir = pkgDir();
    $key = pkgKey();
    $writer = new PackageWriter($dir.'/x.klb', pkgHeader($key), $key['public']);
    $writer->addString(Package::DB_DUMP, 'dump');
    $result = $writer->finish();

    expect($result['sha256'])->toBe(hash_file('sha256', $dir.'/x.klb'))
        ->and($result['size'])->toBe(filesize($dir.'/x.klb'));
});

function expectRefused(callable $fn, string $reason): void
{
    try {
        $fn();
    } catch (PackageException $e) {
        expect($e->reason)->toBe($reason);

        return;
    }
    test()->fail("Expected PackageException {$reason}");
}

it('refuses the wrong recovery code', function () {
    $dir = pkgDir();
    $path = pkgWrite($dir, pkgKey(), 1000);
    expectRefused(fn () => Package::verify($path, pkgKey()['pair']), PackageException::KEY_MISMATCH);
});

it('refuses a flipped byte anywhere in the body', function (float $at) {
    $dir = pkgDir();
    $key = pkgKey();
    $path = pkgWrite($dir, $key);
    $raw = file_get_contents($path);
    $headerEnd = 8 + unpack('N', substr($raw, 4, 4))[1];
    $i = $headerEnd + 4 + (int) ((strlen($raw) - $headerEnd - 5) * $at);
    $raw[$i] = chr(ord($raw[$i]) ^ 0x01);
    file_put_contents($path, $raw);

    expectRefused(fn () => Package::verify($path, $key['pair']), PackageException::TAMPERED);
})->with([0.0, 0.5, 0.999]);

it('refuses a changed header field even when it still parses', function () {
    $dir = pkgDir();
    $key = pkgKey();
    $path = pkgWrite($dir, $key, 1000);
    $raw = file_get_contents($path);
    $tampered = str_replace('"kind":"manual"', '"kind":"daily_"', $raw);
    expect($tampered)->not->toBe($raw);
    file_put_contents($path, $tampered);

    expectRefused(fn () => Package::verify($path, $key['pair']), PackageException::TAMPERED);
});

it('refuses a truncated file at any length', function (float $keep) {
    $dir = pkgDir();
    $key = pkgKey();
    $path = pkgWrite($dir, $key);
    $raw = file_get_contents($path);
    file_put_contents($path, substr($raw, 0, (int) (strlen($raw) * $keep)));

    expectRefused(fn () => Package::verify($path, $key['pair']), PackageException::TRUNCATED);
})->with([0.4, 0.75, 0.9999]);

it('refuses a dropped or swapped middle chunk', function () {
    $dir = pkgDir();
    $key = pkgKey();
    $path = pkgWrite($dir, $key);
    $raw = file_get_contents($path);
    $pos = 8 + unpack('N', substr($raw, 4, 4))[1];
    $chunks = [];
    while ($pos < strlen($raw)) {
        $n = unpack('N', substr($raw, $pos, 4))[1];
        $chunks[] = substr($raw, $pos, 4 + $n);
        $pos += 4 + $n;
    }
    expect(count($chunks))->toBeGreaterThanOrEqual(4);
    $head = substr($raw, 0, 8 + unpack('N', substr($raw, 4, 4))[1]);

    file_put_contents($path, $head.$chunks[0].implode('', array_slice($chunks, 2)));
    expectRefused(fn () => Package::verify($path, $key['pair']), PackageException::TAMPERED);

    [$chunks[1], $chunks[2]] = [$chunks[2], $chunks[1]];
    file_put_contents($path, $head.implode('', $chunks));
    expectRefused(fn () => Package::verify($path, $key['pair']), PackageException::TAMPERED);
});

it('refuses data appended after the final chunk', function () {
    $dir = pkgDir();
    $key = pkgKey();
    $path = pkgWrite($dir, $key, 1000);
    file_put_contents($path, 'x', FILE_APPEND);
    expectRefused(fn () => Package::verify($path, $key['pair']), PackageException::TAMPERED);
});

it('refuses another app and unknown formats', function () {
    $dir = pkgDir();
    $key = pkgKey();
    $path = pkgWrite($dir, $key, 1000);
    $raw = file_get_contents($path);
    file_put_contents($dir.'/jogja.klb', str_replace('"app":"kasir-latansa"', '"app":"latansa-jogja"', $raw));
    file_put_contents($dir.'/plain.klb', 'PGDMP not a package');

    expectRefused(fn () => Package::header($dir.'/jogja.klb'), PackageException::APP_MISMATCH);
    expectRefused(fn () => Package::header($dir.'/plain.klb'), PackageException::FORMAT);
});

/** Encrypts a hand-made archive body, as an attacker holding the public key could. */
function pkgCrafted(string $dir, array $key, string $body): string
{
    $path = $dir.'/crafted.klb';
    $fileKey = sodium_crypto_secretstream_xchacha20poly1305_keygen();
    [$state, $streamHeader] = sodium_crypto_secretstream_xchacha20poly1305_init_push($fileKey);
    $json = json_encode(pkgHeader($key) + ['format' => 1, 'app' => 'kasir-latansa',
        'sealed_key' => base64_encode(sodium_crypto_box_seal($fileKey, $key['public'])), 'stream_header' => base64_encode($streamHeader)]);
    $head = 'KLB1'.pack('N', strlen($json)).$json;
    $cipher = sodium_crypto_secretstream_xchacha20poly1305_push($state, $body, hash('sha256', $head, true), SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);
    file_put_contents($path, $head.pack('N', strlen($cipher)).$cipher);

    return $path;
}

function tarMember(string $name, string $data, string $type = '0'): string
{
    $head = Tar::header('db.dump', strlen($data));
    $head = substr_replace($head, str_pad($name, 100, "\0"), 0, 100);
    $head = substr_replace($head, $type, 156, 1);
    $head = substr_replace($head, '        ', 148, 8);
    $head = substr_replace($head, sprintf("%06o\0 ", array_sum(array_map('ord', str_split($head)))), 148, 8);

    return $head.$data.Tar::padding(strlen($data));
}

it('refuses path traversal, absolute paths, links and unlisted members without writing outside', function (string $name, string $type) {
    $dir = pkgDir();
    $key = pkgKey();
    $path = pkgCrafted($dir, $key, tarMember($name, 'evil', $type).Tar::end());

    expectRefused(fn () => Package::extract($path, $key['pair'], $dir.'/out'), PackageException::UNSAFE_MEMBER);
    expect(file_exists($dir.'/out'))->toBeFalse()
        ->and(file_exists($dir.'/evil'))->toBeFalse();
})->with([
    ['files/../../evil', '0'],
    ['/etc/evil', '0'],
    ['files/.hidden', '0'],
    ['notes.txt', '0'],
    ['files/link', '2'],
    ['files/hard', '1'],
    ['files/dir', '5'],
]);

it('refuses a member list that does not match the manifest', function () {
    $dir = pkgDir();
    $key = pkgKey();
    $manifest = json_encode(pkgHeader($key) + ['format' => 1, 'app' => 'kasir-latansa', 'members' => ['db.dump' => ['size' => 4, 'sha256' => hash('sha256', 'good')]], 'info' => []]);
    $path = pkgCrafted($dir, $key, tarMember('db.dump', 'evil').tarMember('manifest.json', $manifest).Tar::end());

    expectRefused(fn () => Package::verify($path, $key['pair']), PackageException::CHECKSUM);
});

it('stops at the size limit before writing past it', function () {
    $dir = pkgDir();
    $key = pkgKey();
    $path = pkgWrite($dir, $key, 2_000_000);

    expectRefused(fn () => Package::extract($path, $key['pair'], $dir.'/out', 1_000_000), PackageException::TOO_LARGE);
    expect(file_exists($dir.'/out'))->toBeFalse();
});

it('never leaves a partial package after an aborted write', function () {
    $dir = pkgDir();
    $key = pkgKey();
    $writer = new PackageWriter($dir.'/partial.klb', pkgHeader($key), $key['public']);
    $writer->addString(Package::DB_DUMP, 'dump');
    $writer->abort();

    expect(file_exists($dir.'/partial.klb'))->toBeFalse();
    expect(fn () => (new PackageWriter($dir.'/n.klb', pkgHeader($key), $key['public']))->addString('../x', 'y'))
        ->toThrow(InvalidArgumentException::class);
});
