<?php

namespace Tests\Support;

/** Synthetic migration files for the migration guard and kasir:migrate tests (FT-DB-02). */
final class MigrationFixtures
{
    /** @var list<string> folders written by write() and not yet removed */
    private static array $written = [];

    /** The source of a migration class with the given statements in up() and down(). */
    public static function source(string $up, string $down = '// rollback'): string
    {
        return <<<PHP
            <?php

            use Illuminate\Database\Migrations\Migration;
            use Illuminate\Database\Schema\Blueprint;
            use Illuminate\Support\Facades\DB;
            use Illuminate\Support\Facades\Schema;

            return new class extends Migration
            {
                public function up(): void
                {
                    {$up}
                }

                public function down(): void
                {
                    {$down}
                }
            };
            PHP;
    }

    /**
     * Writes one migration file per body into a new temporary folder.
     *
     * @param  list<string>  $upBodies
     * @return array{dir: string, names: list<string>}
     */
    public static function write(array $upBodies): array
    {
        $dir = sys_get_temp_dir().'/kasir-mig-'.bin2hex(random_bytes(4));
        mkdir($dir);
        self::$written[] = $dir;
        $names = [];
        foreach ($upBodies as $i => $body) {
            $names[] = $name = sprintf('2099_01_01_%06d_dp_fixture_%d', $i + 1, $i + 1);
            file_put_contents("{$dir}/{$name}.php", self::source($body));
        }

        return ['dir' => $dir, 'names' => $names];
    }

    /** The folder of the latest write(). */
    public static function lastDirectory(): string
    {
        return end(self::$written) ?: throw new \LogicException('Nothing was written.');
    }

    /** Removes every folder write() created. */
    public static function cleanup(): void
    {
        foreach (self::$written as $dir) {
            self::remove($dir);
        }
        self::$written = [];
    }

    public static function remove(string $dir): void
    {
        array_map('unlink', glob($dir.'/*.php'));
        @rmdir($dir);
    }
}
