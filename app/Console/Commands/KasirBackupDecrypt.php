<?php

namespace App\Console\Commands;

use App\Support\Backup\BackupKey;
use App\Support\Backup\Package;
use App\Support\Backup\PackageException;
use Illuminate\Console\Command;

/**
 * kasir:backup-decrypt (docs/09 §10): opens a package on any machine that has this code base, with
 * no database. The recovery code is asked for with a hidden prompt, the key pair is derived from it
 * with the parameters in the package header, and the package is decrypted, checked member by member
 * and extracted into a new directory. The code is never printed, logged or accepted as an argument.
 */
class KasirBackupDecrypt extends Command
{
    protected $signature = 'kasir:backup-decrypt {package : Path of the .klb file} {target-dir : New directory to extract into}';

    protected $description = 'Decrypt, verify and extract a backup package (disaster recovery; asks for the recovery code)';

    public function handle(): int
    {
        $path = (string) $this->argument('package');
        $target = (string) $this->argument('target-dir');
        if (file_exists($target)) {
            $this->error("{$target} already exists; give a new directory.");

            return self::INVALID;
        }

        try {
            $header = Package::header($path);
            $salt = base64_decode((string) ($header['kdf_salt'] ?? ''), true);
            $ops = $header['kdf_opslimit'] ?? null;
            $mem = $header['kdf_memlimit'] ?? null;
            if ($salt === false || strlen($salt) !== SODIUM_CRYPTO_PWHASH_SALTBYTES || ! is_int($ops) || ! is_int($mem)) {
                $this->error('This package does not carry the key derivation parameters, so it cannot be opened here.');

                return self::FAILURE;
            }
            $code = (string) $this->secret('Recovery code (not shown)');
            if (BackupKey::normalizeCode($code) === null) {
                $this->error('The recovery code is not in the expected format (six groups of four letters and digits).');

                return self::INVALID;
            }
            $pair = BackupKey::keyPair($code, ['salt' => $salt, 'opslimit' => $ops, 'memlimit' => $mem]);
            unset($code);
            $manifest = Package::extract($path, $pair, $target);
        } catch (PackageException $e) {
            $this->error($e->userMessage().' ('.$e->reason.')');

            return self::FAILURE;
        }

        $this->info('Backup verified and extracted to '.$target);
        $this->line('Created: '.($manifest['created_at'] ?? '?').'  kind: '.($manifest['kind'] ?? '?').'  schema: '.($manifest['schema_version'] ?? '?'));
        $this->line('Members: '.count($manifest['members'] ?? []).'  (db.dump restores with pg_restore into a new database)');

        return self::SUCCESS;
    }
}
