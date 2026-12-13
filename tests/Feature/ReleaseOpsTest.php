<?php

use App\Models\Outlet;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

/*
 * FT-OPS-01, the VS11 part (docs/06 §4, docs/03 §7, docs/07 §6): kasir:numbering-floor raises a
 * counter after a restore, never lowers it and audits numbering.raised; its product-code form moves
 * product_code_seq forward by 1,000. app:backup-files syncs the files volume with rclone, keeps
 * replaced files under a dated folder for 90 days and only warns while D-09 is unset.
 */

function floorCounter(int $outletId, string $type, string $date): ?int
{
    $row = DB::table('document_sequences')->where(['outlet_id' => $outletId, 'doc_type' => $type, 'business_date' => $date])->first();

    return $row === null ? null : (int) $row->last_no;
}

describe('FT-OPS-01 kasir:numbering-floor', function () {
    beforeEach(function () {
        $this->outlet = Outlet::factory()->create(['code' => 'LTS1']);
    });

    it('raises a counter to the paper number and audits it', function () {
        DB::table('document_sequences')->insert(['outlet_id' => $this->outlet->id, 'doc_type' => 'SALE', 'business_date' => '2026-12-04', 'last_no' => 12]);

        $this->artisan('kasir:numbering-floor', ['target' => 'lts1', 'type' => 'sale', 'date' => '2026-12-04', 'last_no' => '40'])
            ->expectsOutput('Raised: LTS1 SALE 2026-12-04 from 12 to 40.')->assertSuccessful();

        expect(floorCounter($this->outlet->id, 'SALE', '2026-12-04'))->toBe(40);
        $audit = auditEvents('numbering.raised')->sole();
        expect($audit->outlet_id)->toBe($this->outlet->id)
            ->and($audit->subject_label)->toBe('LTS1 SALE 2026-12-04')
            ->and($audit->data)->toMatchArray(['type' => 'SALE', 'business_date' => '2026-12-04', 'from' => 12, 'to' => 40]);
    });

    it('creates the counter of a day that has none', function () {
        $this->artisan('kasir:numbering-floor', ['target' => 'LTS1', 'type' => 'RT', 'date' => '2026-12-03', 'last_no' => '3'])->assertSuccessful();

        expect(floorCounter($this->outlet->id, 'RT', '2026-12-03'))->toBe(3)
            ->and(auditEvents('numbering.raised'))->toHaveCount(1);
    });

    it('never lowers a counter and audits nothing then', function () {
        DB::table('document_sequences')->insert(['outlet_id' => $this->outlet->id, 'doc_type' => 'TB', 'business_date' => '2026-12-04', 'last_no' => 9]);

        $this->artisan('kasir:numbering-floor', ['target' => 'LTS1', 'type' => 'TB', 'date' => '2026-12-04', 'last_no' => '5'])
            ->expectsOutput('Unchanged: LTS1 TB 2026-12-04 is already at 9.')->assertSuccessful();
        $this->artisan('kasir:numbering-floor', ['target' => 'LTS1', 'type' => 'TB', 'date' => '2026-12-04', 'last_no' => '9'])->assertSuccessful();

        expect(floorCounter($this->outlet->id, 'TB', '2026-12-04'))->toBe(9)
            ->and(auditEvents('numbering.raised'))->toHaveCount(0);
    });

    it('rejects an unknown outlet, type, date or number', function (array $args) {
        $this->artisan('kasir:numbering-floor', $args)->assertExitCode(2);

        expect(DB::table('document_sequences')->count())->toBe(0)
            ->and(auditEvents('numbering.raised'))->toHaveCount(0);
    })->with([
        'outlet' => [['target' => 'NOPE', 'type' => 'SALE', 'date' => '2026-12-04', 'last_no' => '4']],
        'type' => [['target' => 'LTS1', 'type' => 'XX', 'date' => '2026-12-04', 'last_no' => '4']],
        'date' => [['target' => 'LTS1', 'type' => 'SALE', 'date' => '2026-02-30', 'last_no' => '4']],
        'zero' => [['target' => 'LTS1', 'type' => 'SALE', 'date' => '2026-12-04', 'last_no' => '0']],
        'text' => [['target' => 'LTS1', 'type' => 'SALE', 'date' => '2026-12-04', 'last_no' => '4a']],
        'missing' => [['target' => 'LTS1', 'type' => 'SALE']],
    ]);

    it('moves product_code_seq forward by 1,000 and audits it', function () {
        DB::statement('ALTER SEQUENCE product_code_seq RESTART WITH 1'); // sequences ignore test rollbacks
        DB::selectOne("SELECT setval('product_code_seq', 37, true)");

        $this->artisan('kasir:numbering-floor', ['target' => 'product-code'])
            ->expectsOutput('Raised: product_code_seq from 37 to 1037.')->assertSuccessful();

        expect((int) DB::selectOne("SELECT nextval('product_code_seq') AS n")->n)->toBe(1038);
        expect(auditEvents('numbering.raised')->sole()->data)->toMatchArray(['type' => 'product_code_seq', 'from' => 37, 'to' => 1037]);
    });

    it('counts from zero when no product code was ever issued', function () {
        DB::statement('ALTER SEQUENCE product_code_seq RESTART WITH 1');
        $this->artisan('kasir:numbering-floor', ['target' => 'product-code'])
            ->expectsOutput('Raised: product_code_seq from 0 to 1000.')->assertSuccessful();

        expect((int) DB::selectOne("SELECT nextval('product_code_seq') AS n")->n)->toBe(1001);
    });
});

describe('app:backup-files', function () {
    beforeEach(function () {
        config(['kasir.files_bucket' => 'kasir-files', 'kasir.offsite_configured' => true]);
    });

    it('only warns while the off-server bucket (D-09) is not configured', function (array $config) {
        config($config);
        Process::fake();
        Log::shouldReceive('warning')->once()->withArgs(fn ($message) => str_contains($message, 'D-09'));

        $this->artisan('app:backup-files')->assertSuccessful();

        Process::assertNothingRan();
    })->with([
        'no bucket' => [['kasir.files_bucket' => null]],
        'no remote' => [['kasir.offsite_configured' => false]],
    ]);

    it('syncs the files volume and keeps replaced files in a dated folder', function () {
        $this->travelTo(now()->setTimezone('Asia/Jakarta')->setDate(2026, 12, 5)->setTime(3, 30));
        Process::fake(fn (PendingProcess $p) => $p->command[1] === 'lsf'
            ? Process::result("2026-08-01/\n2026-09-06/\n2026-09-07/\n2026-12-04/\nnot-a-date/\n")
            : Process::result());

        $this->artisan('app:backup-files')->assertSuccessful();

        Process::assertRan(fn (PendingProcess $p) => $p->command === [
            'rclone', 'sync', storage_path('app/private'), 'offsite:kasir-files/files/current',
            '--backup-dir', 'offsite:kasir-files/files/deleted/2026-12-05',
            '--s3-no-check-bucket', '--stats-one-line', '--stats', '0', '--log-level', 'NOTICE',
        ]);
        // 90 days before 2026-12-05 is 2026-09-06: older folders go, that day and later stay.
        Process::assertRan(fn (PendingProcess $p) => $p->command === ['rclone', 'purge', 'offsite:kasir-files/files/deleted/2026-08-01']);
        Process::assertRanTimes(fn (PendingProcess $p) => ($p->command[1] ?? null) === 'purge', 1);
    });

    it('fails without purging anything when the sync fails', function () {
        Process::fake(fn (PendingProcess $p) => $p->command[1] === 'sync' ? Process::result(errorOutput: 'access denied', exitCode: 1) : Process::result());
        Log::shouldReceive('error')->once();

        $this->artisan('app:backup-files')->assertFailed();

        Process::assertRanTimes(fn (PendingProcess $p) => ($p->command[1] ?? null) !== 'sync', 0);
    });

    it('treats a missing deleted folder as nothing to purge', function () {
        Process::fake(fn (PendingProcess $p) => $p->command[1] === 'lsf' ? Process::result(exitCode: 3) : Process::result());
        Log::shouldReceive('warning')->never();

        $this->artisan('app:backup-files')->assertSuccessful();
    });

    it('is scheduled at 03:30 WIB before app:prune at 04:00 WIB', function () {
        $events = collect(app(Schedule::class)->events())->mapWithKeys(fn ($e) => [trim(Str::after($e->command, 'artisan'), " '\"") => $e]);

        expect($events['app:backup-files']->expression)->toBe('30 3 * * *')
            ->and($events['app:backup-files']->timezone)->toBe('Asia/Jakarta')
            ->and($events['app:prune']->expression)->toBe('0 4 * * *');
    });
});

/*
 * The release image build (Dockerfile, build stage) runs `npm run build`, whose Wayfinder step boots Artisan with no
 * .env and no APP_KEY. That boot must keep working, or release.yml fails on main after every check of the pull request
 * was green (CI always has a key). The first run proves this test really boots without a key.
 */
describe('release image asset build', function () {
    it('generates the Wayfinder files without an APP_KEY, as the Dockerfile build stage runs it', function () {
        $dir = sys_get_temp_dir().'/wayfinder-'.Str::random(8);
        $run = fn (array $env) => Process::path(base_path())->env(['APP_KEY' => '', 'APP_ENV' => 'production'] + $env)
            ->timeout(120)->run([PHP_BINARY, 'artisan', 'wayfinder:generate', '--with-form', '--path='.$dir]);

        $keyless = $run([]);
        expect($keyless->failed())->toBeTrue()
            ->and($keyless->output().$keyless->errorOutput())->toContain('No application encryption key');

        $build = $run(['SESSION_ENCRYPT' => 'false']);
        expect($build->successful())->toBeTrue($build->output().$build->errorOutput())
            ->and(is_dir($dir.'/routes'))->toBeTrue();

        Process::run(['rm', '-rf', $dir]);
        expect(file_get_contents(base_path('Dockerfile')))->toContain('&& SESSION_ENCRYPT=false npm run build');
    });
});
