<?php

use App\Support\Ops\MigrationGuard;
use Tests\Support\MigrationFixtures;

/*
 * docs/09 §5.1 (part of FT-DB-02): the destructive migration scanner. Every migration of the repository
 * passes, which is also the CI gate against a pull request that adds a destructive one; synthetic
 * migrations written to a temporary folder are flagged.
 */

/** @return list<string> the rules found in a fixture, through real files like kasir:migrate scans */
function scanFixtures(string $up, string $down = '// rollback'): array
{
    $dir = sys_get_temp_dir().'/kasir-mg-'.bin2hex(random_bytes(4));
    mkdir($dir);
    file_put_contents($dir.'/2099_01_01_000001_fixture.php', MigrationFixtures::source($up, $down));
    try {
        return array_column((new MigrationGuard)->scan(glob($dir.'/*.php')), 'rule');
    } finally {
        MigrationFixtures::remove($dir);
    }
}

describe('MigrationGuard (docs/09 §5.1)', function () {
    it('passes every migration of the repository', function () {
        $files = glob(database_path('migrations/*.php'));

        expect($files)->not->toBeEmpty()
            ->and((new MigrationGuard)->scan($files))->toBe([]);
    });

    it('flags destructive schema builder calls in up()', function (string $body, string $rule) {
        expect(scanFixtures($body))->toContain($rule);
    })->with([
        'drop' => ['Schema::drop("t");', 'drop()'],
        'dropIfExists' => ['Schema::dropIfExists("t");', 'dropIfExists()'],
        'dropColumn' => ['Schema::table("t", fn (Blueprint $t) => $t->dropColumn("c"));', 'dropColumn()'],
        'dropColumns' => ['Schema::table("t", fn (Blueprint $t) => $t->dropColumn(["a", "b"]));', 'dropColumn()'],
        'dropConstrainedForeignId' => ['Schema::table("t", fn (Blueprint $t) => $t->dropConstrainedForeignId("c"));', 'dropConstrainedForeignId()'],
        'renameColumn' => ['Schema::table("t", fn (Blueprint $t) => $t->renameColumn("a", "b"));', 'renameColumn()'],
        'rename' => ['Schema::rename("a", "b");', 'rename()'],
        'truncate' => ['DB::table("t")->truncate();', 'truncate()'],
        'delete' => ['DB::table("t")->where("id", 1)->delete();', 'delete()'],
        'change' => ['Schema::table("t", fn (Blueprint $t) => $t->string("c", 5)->change());', 'change()'],
    ]);

    it('flags destructive SQL text in up()', function (string $sql, string $rule) {
        expect(scanFixtures("DB::statement('{$sql}');"))->toContain($rule);
    })->with([
        'DROP TABLE' => ['DROP TABLE t', 'DROP'],
        'drop column' => ['ALTER TABLE t DROP COLUMN c', 'DROP'],
        'DROP SCHEMA' => ['drop schema public cascade', 'DROP'],
        'TRUNCATE' => ['TRUNCATE TABLE t', 'TRUNCATE'],
        'DELETE FROM' => ['DELETE FROM t WHERE true', 'DELETE FROM'],
        'ALTER COLUMN TYPE' => ['ALTER TABLE t ALTER COLUMN c TYPE bigint', 'ALTER … TYPE'],
        'SET DATA TYPE' => ['ALTER TABLE t ALTER c SET DATA TYPE text', 'ALTER … TYPE'],
        'RENAME TO' => ['ALTER TABLE t RENAME TO u', 'RENAME'],
        'RENAME COLUMN' => ['ALTER TABLE t RENAME COLUMN a TO b', 'RENAME'],
    ]);

    it('flags SQL inside a heredoc and inside a helper method called from up()', function () {
        $rules = scanFixtures("DB::unprepared(<<<'SQL'\n    DELETE FROM t;\n    SQL);");
        expect($rules)->toContain('DELETE FROM');

        $file = MigrationFixtures::source('$this->cleanup();')."\n";
        $withHelper = str_replace('public function down()', "private function cleanup(): void { DB::statement('DROP TABLE t'); }\n\n    public function down()", $file);
        expect(array_column((new MigrationGuard)->scanSource($withHelper), 'rule'))->toContain('DROP');
    });

    it('ignores down(), comments, indexes, foreign keys and the append-only trigger definitions', function () {
        $down = 'Schema::dropIfExists("t"); DB::statement("DROP TABLE t"); DB::table("t")->truncate();';
        $up = <<<'PHP'
            // dropColumn and DROP TABLE are only mentioned here
            /* DELETE FROM t */
            Schema::table('t', function (Blueprint $t) {
                $t->dropIndex('t_a_index');
                $t->dropUnique('t_b_unique');
                $t->dropForeign('t_c_foreign');
                $t->dropPrimary();
                $t->renameIndex('old_idx', 'new_idx');
            });
            DB::statement('ALTER TABLE t DROP CONSTRAINT t_ck');
            DB::statement('DROP INDEX t_idx');
            DB::statement('ALTER TABLE t ALTER COLUMN c DROP DEFAULT');
            DB::statement('ALTER TABLE t ALTER COLUMN c DROP NOT NULL');
            DB::unprepared("CREATE TRIGGER t_forbid_truncate BEFORE TRUNCATE ON t FOR EACH STATEMENT EXECUTE FUNCTION forbid_change()");
            DB::unprepared("CREATE TRIGGER t_forbid BEFORE UPDATE OR TRUNCATE OR DELETE ON t FOR EACH STATEMENT EXECUTE FUNCTION forbid_change()");
            DB::statement("UPDATE t SET c = 1");
            PHP;

        expect(scanFixtures($up, $down))->toBe([]);
    });

    it('reports file, line and rule so a finding can be read in the pull request', function () {
        $findings = (new MigrationGuard)->scanSource(MigrationFixtures::source("Schema::dropIfExists('t');"), 'x.php');

        expect($findings)->toHaveCount(1)
            ->and($findings[0])->toMatchArray(['file' => 'x.php', 'rule' => 'dropIfExists()'])
            ->and($findings[0]['line'])->toBeInt()->toBeGreaterThan(10);
    });
});
