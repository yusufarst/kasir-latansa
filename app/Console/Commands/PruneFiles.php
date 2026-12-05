<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** app:prune (COMMON-STANDARD §3.7, §12.5): deletes product photo files no product has referenced for 24 hours. */
class PruneFiles extends Command
{
    protected $signature = 'app:prune';

    protected $description = 'Delete product photo files unreferenced for 24 hours';

    public function handle(): int
    {
        $disk = Storage::disk('local');
        $referenced = DB::table('products')->whereNotNull('photo_sha256')->distinct()->pluck('photo_sha256')->flip();
        $cutoff = now()->subDay()->getTimestamp();
        $deleted = 0;

        foreach ($disk->files('products') as $file) {
            if (! preg_match('/^products\/([0-9a-f]{64})(?:-thumb|-card)?\.webp$/', $file, $m)) {
                continue;
            }
            if (! isset($referenced[$m[1]]) && $disk->lastModified($file) < $cutoff) {
                $disk->delete($file);
                $deleted++;
            }
        }

        $this->info("{$deleted} berkas dihapus.");

        return self::SUCCESS;
    }
}
