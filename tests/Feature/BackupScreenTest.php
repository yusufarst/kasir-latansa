<?php

use App\Models\BackupEncryptionKey;
use App\Models\BackupRun;
use App\Models\BackupTransfer;
use App\Models\OpsEvent;
use App\Models\Outlet;
use App\Models\User;
use App\Support\Backup\BackupKey;
use App\Support\Backup\Package;
use App\Support\Catalog\ReferenceData;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * SCR-BACKUP and SCR-BACKUP-KEY (docs/09 §6.2, §7, §11): Owner-only routes, the idempotent manual backup, the
 * signed download, the transfer stages and the backup key. FT-BACKUP-01 covers authorization, the key and
 * the download; the queueing half of FT-BACKUP-02 is here too, the engine half is in BackupEngineTest.
 */

beforeEach(function () {
    ReferenceData::install();
    $this->outlet = Outlet::factory()->create(['code' => 'LTS1']);
    $this->owner = userWithRole('owner', [], ['name' => 'Rina Pemilik']);
    $this->admin = userWithRole('admin', [$this->outlet]);
    $this->cashier = userWithRole('cashier', [$this->outlet]);

    $this->root = sys_get_temp_dir().'/kasir-bks-'.bin2hex(random_bytes(6));
    mkdir("{$this->root}/backups", 0700, true);
    config(['backup.backups_path' => "{$this->root}/backups", 'backup.min_free_bytes' => 1024]);
});

afterEach(fn () => Package::removeTree($this->root));

/** The Owner with a fresh password confirmation, as after /user/confirm-password. */
function bscOwner(): mixed
{
    return test()->actingAs(test()->owner)->withSession(['auth.password_confirmed_at' => time()]);
}

/** Stores an active backup key made from a new code; returns the code only so a test can look for it. */
function bscKey(?User $by = null, bool $active = true): array
{
    $code = BackupKey::generateCode();
    $params = BackupKey::newParameters();
    $public = BackupKey::publicKey(BackupKey::keyPair($code, $params));
    $row = BackupEncryptionKey::query()->create([
        'key_id' => BackupKey::keyId($public), 'public_key' => $public, 'salt' => $params['salt'],
        'opslimit' => $params['opslimit'], 'memlimit' => $params['memlimit'], 'active' => $active,
        'created_by' => ($by ?? test()->owner)->id,
    ]);

    return ['code' => $code, 'row' => $row];
}

/** A VERIFIED run whose package really is in the backups folder. */
function bscRun(array $attrs = [], ?string $content = null): BackupRun
{
    $content ??= random_bytes(4096);
    $name = $attrs['file_name'] ?? 'kasir-latansa_ab12cd34_20261205-020000_'.bin2hex(random_bytes(3)).'.klb';
    if (! isset($attrs['no_file']) && ! str_contains($name, '/')) {
        file_put_contents(config('backup.backups_path').'/'.$name, $content);
    }
    unset($attrs['no_file']);

    return BackupRun::query()->create($attrs + [
        'uuid' => (string) Str::uuid(), 'kind' => 'manual', 'status' => 'VERIFIED', 'file_name' => $name,
        'size' => strlen($content), 'sha256' => hash('sha256', $content), 'started_at' => now()->subMinute(), 'finished_at' => now(),
    ])->refresh();
}

function bscCode(): array
{
    $code = BackupKey::generateCode();
    $groups = explode('-', $code);

    return [$code, [
        ['position' => 2, 'text' => strtolower($groups[1])],
        ['position' => 4, 'text' => $groups[3]],
        ['position' => 5, 'text' => $groups[4]],
    ]];
}

function bscKeyBody(string $code, array $retyped, array $over = []): array
{
    return $over + [
        'client_uuid' => (string) Str::uuid(), 'recovery_code' => $code, 'retyped' => $retyped,
        'acknowledged' => true, 'expected_key_id' => null,
    ];
}

function bscSigned(BackupRun $run, ?User $for = null, int $minutes = 10): string
{
    return URL::temporarySignedRoute('admin.backup.download', now()->addMinutes($minutes), ['run' => $run->uuid, 'u' => ($for ?? test()->owner)->id], absolute: false);
}

/** @return list<string> every place the code could leak to that a test can read: tables, session and logs */
function bscLeakSurface(): array
{
    $tables = ['backup_keys', 'backup_runs', 'backup_transfers', 'audit_logs', 'idempotency_keys', 'ops_events'];
    $dump = [];
    foreach ($tables as $table) {
        foreach (DB::table($table)->get() as $row) {
            $dump[] = json_encode($row);
        }
    }
    $dump[] = json_encode(session()->all());

    return $dump;
}

/** Posts one stage of a transfer as the Owner and checks the status. */
function bscStage(BackupRun $run, array $body, int $status = 200): TestResponse
{
    return bscOwner()->postJson("/admin/backup/{$run->uuid}/transfers", $body + ['client_uuid' => (string) Str::uuid()])->assertStatus($status);
}

function bscAssertNoCode(string $code, array $logged = []): void
{
    $plain = str_replace('-', '', $code);
    foreach (array_merge(bscLeakSurface(), $logged) as $where) {
        expect(str_contains($where, $code) || str_contains($where, $plain))->toBeFalse('the recovery code leaked');
    }
}

describe('FT-BACKUP-01 authorization', function () {
    it('refuses every backup route to the Admin and the Kasir, and changes nothing', function () {
        $run = bscRun();
        $runs = BackupRun::count();
        $paths = [
            ['get', '/admin/backup', []],
            ['post', '/admin/backup', ['client_uuid' => (string) Str::uuid()]],
            ['post', "/admin/backup/{$run->uuid}/link", []],
            ['post', "/admin/backup/{$run->uuid}/transfers", ['client_uuid' => (string) Str::uuid(), 'stage' => 'STARTED', 'method' => 'FSA']],
            ['get', '/admin/backup/key', []],
            ['post', '/admin/backup/key', bscKeyBody(...bscCode())],
        ];

        foreach ([$this->admin, $this->cashier] as $user) {
            foreach ($paths as [$method, $path, $body]) {
                $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()])->$method($path, $body)->assertForbidden();
            }
            $this->actingAs($user)->get(bscSigned($run))->assertForbidden();
            $this->actingAs($user)->get(bscSigned($run, $user))->assertForbidden();
        }

        expect(BackupRun::count())->toBe($runs)
            ->and(BackupTransfer::count())->toBe(0)
            ->and(BackupEncryptionKey::count())->toBe(0)
            ->and(DB::table('audit_logs')->where('event', 'like', 'backup.%')->count())->toBe(0)
            ->and(DB::table('idempotency_keys')->count())->toBe(0)
            ->and(OpsEvent::count())->toBe(0);
    });

    it('sends a guest to the sign-in page, not to a backup page', function () {
        $run = bscRun();
        $this->get('/admin/backup')->assertRedirect('/login');
        $this->get('/admin/backup/key')->assertRedirect('/login');
        $this->post('/admin/backup', ['client_uuid' => (string) Str::uuid()])->assertRedirect('/login');
        $this->get(bscSigned($run))->assertRedirect('/login');
    });

    it('asks the Owner for a recent password confirmation on the key routes only', function () {
        $this->actingAs($this->owner)->get('/admin/backup')->assertOk();
        $this->actingAs($this->owner)->get('/admin/backup/key')->assertRedirect(route('password.confirm'));
        $this->actingAs($this->owner)->post('/admin/backup/key', bscKeyBody(...bscCode()))->assertRedirect(route('password.confirm'));
        expect(BackupEncryptionKey::count())->toBe(0);

        bscOwner()->get('/admin/backup/key')->assertOk()->assertInertia(fn ($p) => $p->component('admin/backup-key')->where('current.set', false));
    });

    it('shows the Owner the status, the warnings and the history with the transfer stages', function () {
        bscKey();
        $run = bscRun(['kind' => 'daily']);
        BackupTransfer::query()->create(['backup_run_id' => $run->id, 'user_id' => $this->owner->id, 'method' => 'FSA', 'stage' => 'STARTED']);
        bscRun(['status' => 'FAILED', 'file_name' => null, 'size' => null, 'sha256' => null, 'failure_reason' => 'DISK_LOW', 'no_file' => true]);

        $this->actingAs($this->owner)->get('/admin/backup')->assertOk()->assertInertia(fn ($p) => $p
            ->component('admin/backup')
            ->where('status.key.set', true)
            ->where('status.warnings', fn ($w) => collect($w)->contains('BACKUP_FAILED') && collect($w)->contains('EXTERNAL_OVERDUE'))
            ->has('history.data', 2)
            ->where('history.from', 1)
            ->where('history.data.1.uuid', $run->uuid)
            ->where('history.data.1.transfers.0.stage', 'STARTED')
            ->where('active', null));
    });
});

describe('FT-BACKUP-02 (queueing of BKP-NOW)', function () {
    it('needs a backup key', function () {
        bscOwner()->post('/admin/backup', ['client_uuid' => (string) Str::uuid()])
            ->assertSessionHasErrors(['form' => 'Atur kunci backup dulu sebelum membuat backup.']);

        expect(BackupRun::count())->toBe(0)->and(OpsEvent::count())->toBe(0);
    });

    it('queues one manual backup for the ops worker with an ops event and an audit entry', function () {
        $key = bscKey();
        $uuid = (string) Str::uuid();

        bscOwner()->post('/admin/backup', ['client_uuid' => $uuid])->assertRedirect()->assertSessionHasNoErrors();

        $run = BackupRun::query()->sole();
        expect($run)->kind->toBe('manual')->status->toBe('QUEUED')->requested_by->toBe($this->owner->id)->file_name->toBeNull();
        expect(OpsEvent::query()->where('kind', 'backup.queued')->where('backup_run_id', $run->id)->count())->toBe(1);
        $audit = auditEvents('backup.requested')->sole();
        expect($audit->user_id)->toBe($this->owner->id)->and($audit->subject_id)->toBe($run->id)->and($audit->data)->toMatchArray(['kind' => 'manual', 'key_id' => $key['row']->key_id]);
    });

    it('replays a resubmission with the same client_uuid instead of queueing twice', function () {
        bscKey();
        $uuid = (string) Str::uuid();
        bscOwner()->post('/admin/backup', ['client_uuid' => $uuid])->assertSessionHasNoErrors();
        bscOwner()->post('/admin/backup', ['client_uuid' => $uuid])->assertSessionHasNoErrors();

        expect(BackupRun::count())->toBe(1)->and(auditEvents('backup.requested'))->toHaveCount(1);
    });

    it('refuses a second backup while one is queued or running', function () {
        bscKey();
        bscOwner()->post('/admin/backup', ['client_uuid' => (string) Str::uuid()])->assertSessionHasNoErrors();

        foreach (['QUEUED', 'RUNNING'] as $status) {
            BackupRun::query()->update(['status' => $status]);
            bscOwner()->post('/admin/backup', ['client_uuid' => (string) Str::uuid()])
                ->assertSessionHasErrors(['form' => 'Backup atau pemulihan lain sedang berjalan. Tunggu sampai selesai.']);
        }

        expect(BackupRun::count())->toBe(1);

        BackupRun::query()->update(['status' => 'FAILED', 'finished_at' => now()]);
        bscOwner()->post('/admin/backup', ['client_uuid' => (string) Str::uuid()])->assertSessionHasNoErrors();
        expect(BackupRun::count())->toBe(2);
    });

    it('stops with DISK_LOW before queueing when the volume cannot hold two packages and the reserve', function () {
        bscKey();
        config(['backup.min_free_bytes' => PHP_INT_MAX]);

        bscOwner()->post('/admin/backup', ['client_uuid' => (string) Str::uuid()])
            ->assertSessionHasErrors(['form' => 'Ruang disk server tidak cukup untuk proses ini.']);

        expect(BackupRun::count())->toBe(0)->and(DB::table('idempotency_keys')->count())->toBe(0);
    });

    it('answers a JSON request with the contract error envelope', function () {
        bscOwner()->postJson('/admin/backup', ['client_uuid' => (string) Str::uuid()])
            ->assertStatus(409)->assertJsonPath('error.code', 'NO_BACKUP_KEY');
        bscOwner()->postJson('/admin/backup', [])->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION');
    });
});

describe('FT-BACKUP-01 backup key (BKP-KEY-SAVE)', function () {
    it('keeps only the public key, the salt, the limits and the key id, and nothing of the code anywhere', function () {
        [$code, $retyped] = bscCode();
        $logged = [];
        Log::listen(function ($event) use (&$logged) {
            $logged[] = $event->message.json_encode($event->context);
        });

        bscOwner()->post('/admin/backup/key', bscKeyBody($code, $retyped))->assertRedirect(route('admin.backup.index'))->assertSessionHasNoErrors();

        $key = BackupEncryptionKey::query()->sole();
        expect($key->active)->toBeTrue()
            ->and(strlen($key->public_key))->toBe(SODIUM_CRYPTO_BOX_PUBLICKEYBYTES)
            ->and(strlen($key->salt))->toBe(SODIUM_CRYPTO_PWHASH_SALTBYTES)
            ->and($key->key_id)->toBe(BackupKey::keyId($key->public_key))
            ->and($key->created_by)->toBe($this->owner->id);
        // The stored half is the public half of the pair the code makes with the stored salt and limits.
        $pair = BackupKey::keyPair($code, ['salt' => $key->salt, 'opslimit' => $key->opslimit, 'memlimit' => $key->memlimit]);
        expect(BackupKey::publicKey($pair))->toBe($key->public_key);

        $audit = auditEvents('backup.key_set')->sole();
        expect($audit->data)->toBe(['key_id' => $key->key_id])->and($audit->user_id)->toBe($this->owner->id);
        bscAssertNoCode($code, $logged);

        // The page shown afterwards, and the key page itself, carry no code.
        $page = bscOwner()->get('/admin/backup')->assertOk()->getContent();
        $keyPage = bscOwner()->get('/admin/backup/key')->assertOk()->getContent();
        expect($page)->not->toContain($code)->and($keyPage)->not->toContain($code)->and($page)->toContain($key->key_id);
    });

    it('replaces the active key in one step and keeps the older one for older packages', function () {
        $first = bscKey();
        [$code, $retyped] = bscCode();

        bscOwner()->post('/admin/backup/key', bscKeyBody($code, $retyped, ['expected_key_id' => $first['row']->key_id]))->assertSessionHasNoErrors();

        expect(BackupEncryptionKey::count())->toBe(2)
            ->and(BackupEncryptionKey::query()->where('active', true)->count())->toBe(1)
            ->and($first['row']->refresh()->active)->toBeFalse();
        $audit = auditEvents('backup.key_set')->sole();
        expect($audit->data['previous_key_id'])->toBe($first['row']->key_id);
    });

    it('refuses a page that was open before the key changed, and flashes no code', function () {
        $current = bscKey();
        [$code, $retyped] = bscCode();

        bscOwner()->post('/admin/backup/key', bscKeyBody($code, $retyped, ['expected_key_id' => null]))
            ->assertSessionHasErrors(['form' => 'Data ini baru diubah oleh Owner lain. Muat ulang lalu terapkan lagi.']);

        expect(BackupEncryptionKey::count())->toBe(1)->and($current['row']->refresh()->active)->toBeTrue();
        expect(session()->getOldInput())->not->toHaveKey('recovery_code')->not->toHaveKey('retyped');
        bscAssertNoCode($code);
    });

    it('refuses a group that does not match the code, a missing tick and a malformed code, keeping nothing', function () {
        [$code, $retyped] = bscCode();
        $wrong = $retyped;
        $wrong[1]['text'] = $wrong[1]['text'] === 'AAAA' ? 'BBBB' : 'AAAA';

        bscOwner()->post('/admin/backup/key', bscKeyBody($code, $wrong))->assertSessionHasErrors(['retyped.1.text']);
        bscAssertNoCode($code);
        expect(session()->getOldInput())->not->toHaveKey('recovery_code');

        bscOwner()->post('/admin/backup/key', bscKeyBody($code, $retyped, ['acknowledged' => false]))->assertSessionHasErrors(['acknowledged']);
        bscOwner()->post('/admin/backup/key', bscKeyBody('NOT-A-CODE', $retyped))->assertSessionHasErrors(['recovery_code']);
        bscOwner()->post('/admin/backup/key', bscKeyBody($code, array_slice($retyped, 0, 2)))->assertSessionHasErrors(['retyped']);
        $same = [$retyped[0], $retyped[0], $retyped[1]];
        bscOwner()->post('/admin/backup/key', bscKeyBody($code, $same))->assertSessionHasErrors();

        expect(BackupEncryptionKey::count())->toBe(0)->and(DB::table('audit_logs')->where('event', 'backup.key_set')->count())->toBe(0);
    });

    it('accepts the look-alike characters people mix up when retyping', function () {
        $code = 'AO0O-B8BB-IJ1K-LMNP-QRST-UVWX'; // not a real code; the server reads 0 as O, 1 as I and 8 as B
        $normal = BackupKey::normalizeCode($code);
        expect($normal)->toBe('AOOOBBBBIJIKLMNPQRSTUVWX');

        bscOwner()->post('/admin/backup/key', bscKeyBody($code, [
            ['position' => 1, 'text' => 'ao00'], ['position' => 2, 'text' => 'b8bb'], ['position' => 3, 'text' => 'ijik'],
        ]))->assertSessionHasNoErrors();

        expect(BackupEncryptionKey::count())->toBe(1);
    });

    it('replays a resubmission with the same code and refuses the same key with another code', function () {
        [$code, $retyped] = bscCode();
        $uuid = (string) Str::uuid();

        bscOwner()->post('/admin/backup/key', bscKeyBody($code, $retyped, ['client_uuid' => $uuid]))->assertSessionHasNoErrors();
        bscOwner()->post('/admin/backup/key', bscKeyBody($code, $retyped, ['client_uuid' => $uuid]))->assertSessionHasNoErrors();
        expect(BackupEncryptionKey::count())->toBe(1);

        [$other, $otherRetyped] = bscCode();
        bscOwner()->post('/admin/backup/key', bscKeyBody($other, $otherRetyped, ['client_uuid' => $uuid]))
            ->assertSessionHasErrors(['form' => 'Permintaan ini sudah dipakai untuk data lain. Muat ulang halaman.']);

        expect(BackupEncryptionKey::count())->toBe(1);
        expect(session()->getOldInput())->not->toHaveKey('recovery_code')->not->toHaveKey('retyped');
        bscAssertNoCode($other);
        bscAssertNoCode($code);
    });

    it('does not echo the code in a JSON refusal either', function () {
        [$code, $retyped] = bscCode();
        $response = bscOwner()->postJson('/admin/backup/key', bscKeyBody($code, $retyped, ['acknowledged' => false]))
            ->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION');

        expect($response->getContent())->not->toContain($code)->not->toContain(str_replace('-', '', $code));
    });
});

describe('FT-BACKUP-01 download (BKP-SAVE, BKP-DOWNLOAD)', function () {
    it('hands out a link valid for ten minutes with the package name, size and SHA-256', function () {
        $content = random_bytes(5000);
        $run = bscRun([], $content);
        $now = Carbon::now()->startOfSecond();
        Carbon::setTestNow($now);

        $body = bscOwner()->postJson("/admin/backup/{$run->uuid}/link")->assertOk()->json();

        expect($body)->toMatchArray(['file_name' => $run->file_name, 'size' => 5000, 'sha256' => hash('sha256', $content)])
            ->and($body['expires_at'])->toBe($now->copy()->addMinutes(10)->utc()->format('Y-m-d\TH:i:s\Z'))
            ->and($body['url'])->toStartWith("/admin/backup/{$run->uuid}/download?");
        parse_str((string) parse_url($body['url'], PHP_URL_QUERY), $query);
        expect((int) $query['expires'])->toBe($now->copy()->addMinutes(10)->timestamp)->and((int) $query['u'])->toBe($this->owner->id)->and($query)->toHaveKey('signature');
        Carbon::setTestNow();
    });

    it('streams the encrypted package from disk to the Owner who holds the link and records it once', function () {
        $content = random_bytes(70_000);
        $run = bscRun([], $content);
        $link = bscOwner()->postJson("/admin/backup/{$run->uuid}/link")->json('url');

        $response = bscOwner()->get($link)->assertOk()->assertDownload($run->file_name);

        expect($response->streamedContent())->toBe($content)
            ->and($response->headers->get('Content-Type'))->toBe('application/octet-stream')
            ->and($response->headers->get('Cache-Control'))->toContain('no-store');
        $audit = auditEvents('backup.downloaded')->sole();
        expect($audit->user_id)->toBe($this->owner->id)->and($audit->data)->toMatchArray(['file_name' => $run->file_name, 'size' => 70_000]);

        // A ranged read of the same package (a resumed download) is not a second download.
        $part = bscOwner()->get($link, ['Range' => 'bytes=100-199'])->assertStatus(206);
        expect($part->streamedContent())->toBe(substr($content, 100, 100));
        expect(auditEvents('backup.downloaded'))->toHaveCount(1);
    });

    it('refuses a link without its signature, with a changed one, after ten minutes, or without the Owner session', function () {
        $run = bscRun();
        $url = bscSigned($run);

        $this->actingAs($this->owner)->get("/admin/backup/{$run->uuid}/download?u={$this->owner->id}")->assertForbidden();
        $this->actingAs($this->owner)->get($url.'0')->assertForbidden();
        $this->actingAs($this->owner)->get(str_replace("u={$this->owner->id}", 'u=999', $url))->assertForbidden();
        $this->actingAs($this->owner)->get($url)->assertOk();

        Carbon::setTestNow(now()->addMinutes(10)->addSecond());
        $this->actingAs($this->owner)->get($url)->assertForbidden();
        Carbon::setTestNow();

        $this->actingAs($this->admin)->get($url)->assertForbidden();
        $this->actingAs($this->cashier)->get($url)->assertForbidden();
    });

    it('refuses a link that another Owner session was not issued for', function () {
        $run = bscRun();
        $second = userWithRole('owner');

        $this->actingAs($second)->get(bscSigned($run, $this->owner))->assertForbidden();
        $this->actingAs($second)->get(bscSigned($run, $second))->assertOk();
    });

    it('serves only a VERIFIED package that is present with the recorded size', function () {
        $run = bscRun();
        foreach (['QUEUED', 'RUNNING', 'FAILED', 'PRUNED'] as $status) {
            $other = bscRun();
            $other->forceFill(['status' => $status])->save();
            bscOwner()->postJson("/admin/backup/{$other->uuid}/link")->assertNotFound();
            $this->actingAs($this->owner)->get(bscSigned($other->refresh()))->assertNotFound();
        }

        $missing = bscRun(['no_file' => true]);
        bscOwner()->postJson("/admin/backup/{$missing->uuid}/link")->assertNotFound();

        $short = bscRun();
        file_put_contents(config('backup.backups_path').'/'.$short->file_name, 'x');
        bscOwner()->postJson("/admin/backup/{$short->uuid}/link")->assertNotFound();

        bscOwner()->postJson('/admin/backup/'.Str::uuid().'/link')->assertNotFound();
        bscOwner()->postJson("/admin/backup/{$run->id}/link")->assertNotFound();
        bscOwner()->postJson("/admin/backup/{$run->uuid}/link")->assertOk();
    });

    it('reads nothing outside the backups folder (FT-BACKUP-03, path part)', function () {
        $secret = $this->root.'/secret.klb';
        file_put_contents($secret, 'not a backup');
        $size = strlen('not a backup');
        symlink($secret, "{$this->root}/backups/linked.klb");
        mkdir("{$this->root}/backups/.tmp", 0700);
        file_put_contents("{$this->root}/backups/.tmp/partial.klb", 'not a backup');

        foreach (['../secret.klb', '../../etc/passwd', $secret, 'sub/../x.klb', '.tmp/partial.klb', 'linked.klb', '..', 'secret.txt', "x.klb\0", '..\\secret.klb'] as $name) {
            $run = bscRun(['file_name' => $name, 'size' => $size, 'sha256' => hash('sha256', 'not a backup'), 'no_file' => true]);
            bscOwner()->postJson("/admin/backup/{$run->uuid}/link")->assertNotFound();
            $this->actingAs($this->owner)->get(bscSigned($run))->assertNotFound();
        }

        expect(auditEvents('backup.downloaded'))->toHaveCount(0);
    });
});

describe('FT-BACKUP-01 transfer stages (BKP-SAVE, BKP-CHECK, BKP-CONFIRM-EXT)', function () {
    it('records the stages of a save in order, each with an audit entry', function () {
        $run = bscRun();

        bscStage($run, ['stage' => 'STARTED', 'method' => 'FSA'])->assertJsonPath('stage', 'STARTED');
        bscStage($run, ['stage' => 'FILE_VERIFIED', 'method' => 'FSA', 'sha256' => strtoupper($run->sha256)])->assertJsonPath('stage', 'FILE_VERIFIED');
        bscStage($run, ['stage' => 'EXTERNAL_CONFIRMED', 'drive_label' => '  WD Merah  '])->assertJsonPath('stage', 'EXTERNAL_CONFIRMED');

        $rows = BackupTransfer::query()->orderBy('id')->get();
        expect($rows->pluck('stage')->all())->toBe(['STARTED', 'FILE_VERIFIED', 'EXTERNAL_CONFIRMED'])
            ->and($rows->pluck('method')->unique()->all())->toBe(['FSA'])
            ->and($rows[1]->sha256)->toBe($run->sha256)
            ->and($rows[2]->drive_label)->toBe('WD Merah')
            ->and($rows->pluck('user_id')->unique()->all())->toBe([$this->owner->id]);
        expect(auditEvents('backup.transfer')->pluck('data.stage')->all())->toBe(['STARTED', 'FILE_VERIFIED', 'EXTERNAL_CONFIRMED']);
    });

    it('never records FILE_VERIFIED for a hash that differs from the package', function () {
        $run = bscRun();

        bscStage($run, ['stage' => 'FILE_VERIFIED', 'method' => 'CHECK', 'sha256' => str_repeat('a', 64)])->assertJsonPath('stage', 'TRANSFER_FAILED');

        $row = BackupTransfer::query()->sole();
        expect($row->stage)->toBe('TRANSFER_FAILED')->and($row->sha256)->toBeNull()->and($row->reason)->not->toBeNull();
        // The Owner cannot confirm a copy that was never verified.
        bscStage($run, ['stage' => 'EXTERNAL_CONFIRMED'], 422)->assertJsonPath('error.fields.stage.0', 'Periksa dulu berkas di drive, lalu catat salinan eksternal.');
        expect(BackupTransfer::where('stage', 'EXTERNAL_CONFIRMED')->count())->toBe(0);
    });

    it('records a failed or cancelled save with its reason', function () {
        $run = bscRun();
        bscStage($run, ['stage' => 'TRANSFER_FAILED', 'method' => 'FSA', 'reason' => 'Penyimpanan dibatalkan.']);

        expect(BackupTransfer::query()->sole())->stage->toBe('TRANSFER_FAILED')->reason->toBe('Penyimpanan dibatalkan.');
    });

    it('keeps the way the file was verified when the Owner confirms it', function () {
        $run = bscRun();
        bscStage($run, ['stage' => 'STARTED', 'method' => 'DOWNLOAD']);
        bscStage($run, ['stage' => 'FILE_VERIFIED', 'method' => 'CHECK', 'sha256' => $run->sha256]);
        bscStage($run, ['stage' => 'EXTERNAL_CONFIRMED', 'method' => 'FSA']);

        expect(BackupTransfer::query()->orderByDesc('id')->first())->stage->toBe('EXTERNAL_CONFIRMED')->method->toBe('CHECK');
    });

    it('replays the same client_uuid and refuses it for other data', function () {
        $run = bscRun();
        $uuid = (string) Str::uuid();

        bscStage($run, ['client_uuid' => $uuid, 'stage' => 'STARTED', 'method' => 'FSA'])->assertJsonPath('replayed', false);
        bscStage($run, ['client_uuid' => $uuid, 'stage' => 'STARTED', 'method' => 'FSA'])->assertJsonPath('replayed', true)->assertJsonPath('stage', 'STARTED');
        expect(BackupTransfer::count())->toBe(1)->and(auditEvents('backup.transfer'))->toHaveCount(1);

        bscStage($run, ['client_uuid' => $uuid, 'stage' => 'STARTED', 'method' => 'DOWNLOAD'], 409)->assertJsonPath('error.code', 'IDEMPOTENCY_CONFLICT');
        $other = bscRun();
        bscStage($other, ['client_uuid' => $uuid, 'stage' => 'STARTED', 'method' => 'FSA'], 409)->assertJsonPath('error.code', 'IDEMPOTENCY_CONFLICT');
        expect(BackupTransfer::count())->toBe(1);
    });

    it('validates the stage, the way it was done, the hash and the lengths', function () {
        $run = bscRun();
        $cases = [
            ['stage' => 'NOPE', 'method' => 'FSA'],
            ['stage' => 'STARTED'],
            ['stage' => 'STARTED', 'method' => 'CHECK'],
            ['stage' => 'STARTED', 'method' => 'USB'],
            ['stage' => 'FILE_VERIFIED', 'method' => 'DOWNLOAD', 'sha256' => $run->sha256],
            ['stage' => 'FILE_VERIFIED', 'method' => 'FSA'],
            ['stage' => 'FILE_VERIFIED', 'method' => 'FSA', 'sha256' => 'abc'],
            ['stage' => 'TRANSFER_FAILED', 'method' => 'FSA', 'reason' => str_repeat('x', 201)],
            ['stage' => 'EXTERNAL_CONFIRMED', 'drive_label' => str_repeat('x', 61)],
            ['stage' => 'STARTED', 'method' => 'FSA', 'client_uuid' => 'not-a-uuid'],
        ];
        foreach ($cases as $case) {
            bscStage($run, $case, 422)->assertJsonPath('error.code', 'VALIDATION');
        }
        expect(BackupTransfer::count())->toBe(0)->and(DB::table('idempotency_keys')->count())->toBe(0);
    });

    it('refuses a package that is not VERIFIED any more', function () {
        $run = bscRun();
        $run->forceFill(['status' => 'PRUNED'])->save();

        bscStage($run, ['stage' => 'STARTED', 'method' => 'FSA'], 409)->assertJsonPath('error.code', 'DOCUMENT_STATE');
        expect(BackupTransfer::count())->toBe(0);
    });

    it('answers an unknown package with not found', function () {
        bscOwner()->postJson('/admin/backup/'.Str::uuid().'/transfers', ['client_uuid' => (string) Str::uuid(), 'stage' => 'STARTED', 'method' => 'FSA'])->assertNotFound();
    });
});

describe('the history rows (SCR-BACKUP)', function () {
    it('lists newest first, twenty to a page, numbering from the first row of the page', function () {
        foreach (range(1, 23) as $i) {
            bscRun(['uuid' => sprintf('00000000-0000-4000-8000-%012d', $i), 'file_name' => "kasir-latansa_ab12cd34_20261205-0200{$i}_x.klb"]);
        }

        $this->actingAs($this->owner)->get('/admin/backup')->assertInertia(fn ($p) => $p
            ->has('history.data', 20)->where('history.from', 1)->where('history.total', 23)->where('history.last_page', 2)
            ->where('history.data.0.uuid', sprintf('00000000-0000-4000-8000-%012d', 23)));
        $this->actingAs($this->owner)->get('/admin/backup?page=2')->assertInertia(fn ($p) => $p
            ->has('history.data', 3)->where('history.from', 21)->where('history.page', 2));
        $this->actingAs($this->owner)->get('/admin/backup?page=9')->assertInertia(fn ($p) => $p->where('history.page', 2)->where('history.from', 21));
    });

    it('names the people behind confirmed copies and the run being made', function () {
        $run = bscRun();
        BackupTransfer::query()->create(['backup_run_id' => $run->id, 'user_id' => $this->owner->id, 'method' => 'FSA', 'stage' => 'FILE_VERIFIED', 'sha256' => $run->sha256]);
        BackupTransfer::query()->create(['backup_run_id' => $run->id, 'user_id' => $this->owner->id, 'method' => 'FSA', 'stage' => 'EXTERNAL_CONFIRMED', 'drive_label' => 'WD']);
        $queued = BackupRun::query()->create(['uuid' => (string) Str::uuid(), 'kind' => 'manual', 'status' => 'QUEUED']);

        $this->actingAs($this->owner)->get('/admin/backup')->assertInertia(fn ($p) => $p
            ->where('history.people', [(string) $this->owner->id => 'Rina Pemilik'])
            ->where('active', ['uuid' => $queued->uuid, 'status' => 'QUEUED', 'kind' => 'manual'])
            ->where('status.last_external.stage', 'EXTERNAL_CONFIRMED'));
    });
});
