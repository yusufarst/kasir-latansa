<?php

use App\Models\BackupEncryptionKey;
use App\Models\BackupRun;
use App\Models\RecoveryRequest;
use App\Support\Backup\BackupKey;
use App\Support\Backup\Package;
use App\Support\Backup\PackageWriter;
use App\Support\Backup\Recovery\RecoveryControl;
use App\Support\Backup\Recovery\RecoverySeal;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\ContractProps;
use Tests\TestCase;

/*
 * RCV-START, RCV-CONFIRM, RCV-DRILL and RCV-CANCEL on the web side (docs/09 §9, FT-RECOVERY-01 and
 * FT-RECOVERY-02), and the maintenance switch (SCR-MAINTENANCE). The worker side runs against real
 * databases in RecoveryWorkerTest; here the worker is only a published seal key.
 */

beforeEach(function () {
    $root = sys_get_temp_dir().'/kasir-rr-'.bin2hex(random_bytes(6));
    foreach (['backups', 'incoming', 'control', 'ledger', 'locks'] as $dir) {
        mkdir("{$root}/{$dir}", 0700, true);
    }
    config([
        'backup.backups_path' => "{$root}/backups", 'backup.incoming_path' => "{$root}/incoming", 'backup.control_path' => "{$root}/control",
        'backup.ledger_path' => "{$root}/ledger", 'backup.shared_lock_path' => "{$root}/locks",
    ]);
    $this->root = $root;
    $this->owner = userWithRole('owner');
    $this->admin = userWithRole('admin');
    $this->cashier = userWithRole('cashier');

    $this->code = BackupKey::generateCode();
    $params = BackupKey::newParameters();
    $this->pair = BackupKey::keyPair($this->code, $params);
    $this->public = BackupKey::publicKey($this->pair);
    $this->key = BackupEncryptionKey::query()->create([
        'key_id' => BackupKey::keyId($this->public), 'public_key' => $this->public, 'salt' => $params['salt'],
        'opslimit' => $params['opslimit'], 'memlimit' => $params['memlimit'], 'active' => true, 'created_by' => $this->owner->id,
    ]);

    // A verified package on the server (a synthetic dump: only its header and checksums matter here).
    $name = 'kasir-latansa_aaaaaaaa_20261208-010000_manual.klb';
    $writer = new PackageWriter("{$root}/backups/{$name}", [
        'instance_id' => (string) Str::uuid(), 'key_id' => $this->key->key_id, 'kdf_salt' => base64_encode($params['salt']),
        'kdf_opslimit' => $params['opslimit'], 'kdf_memlimit' => $params['memlimit'], 'created_at' => '2026-12-08T01:00:00Z',
        'kind' => 'manual', 'app_version' => 'test', 'schema_version' => '2026_12_05_000800_create_stock_count_lines_table', 'pg_version' => '18.0',
    ], $this->public);
    $writer->addString(Package::DB_DUMP, random_bytes(2048));
    $writer->finish(['counts' => ['sales' => 0]]);
    $this->run = BackupRun::query()->create([
        'uuid' => (string) Str::uuid(), 'kind' => 'manual', 'status' => 'VERIFIED', 'file_name' => $name, 'size' => filesize("{$root}/backups/{$name}"),
        'sha256' => hash_file('sha256', "{$root}/backups/{$name}"), 'key_id' => $this->key->key_id, 'finished_at' => now(),
    ])->refresh();

    $this->seal = new RecoverySeal;
    $this->seal->publish();
});

afterEach(fn () => Package::removeTree($this->root));

function rrOwner(?int $confirmedAt = null): TestCase
{
    return test()->actingAs(test()->owner)->withSession(['auth.password_confirmed_at' => $confirmedAt ?? time()]);
}

function rrBody(array $over = []): array
{
    return $over + [
        'client_uuid' => (string) Str::uuid(), 'mode' => 'drill', 'source_type' => 'backup', 'source' => test()->run->uuid, 'code' => test()->code,
    ];
}

/** A request the worker has validated, waiting for the Owner. */
function rrValidated(string $mode = 'restore', string $origin = 'signed'): RecoveryRequest
{
    rrOwner()->post('/admin/recovery', rrBody(['mode' => $mode]))->assertSessionHasNoErrors();
    $request = RecoveryRequest::query()->safe()->firstOrFail();
    DB::table('recovery_requests')->where('id', $request->id)->update(['status' => 'VALIDATED', 'validated_at' => now(), 'summary' => json_encode(['package' => ['created_at' => '2026-12-08T01:00:00Z', 'kind' => 'manual', 'size' => 1, 'key_id' => 'k', 'app_version' => 't', 'schema_version' => 's', 'pg_version' => '18', 'same_instance' => true, 'origin' => $origin], 'counts' => [], 'last_numbers' => [], 'files' => ['count' => 0, 'bytes' => 0], 'ledger' => 'included', 'plain_bytes' => 1, 'disk' => ['needed_bytes' => 1, 'free_bytes' => 2, 'ok' => true], 'lost' => ['since' => '2026-12-08T01:00:00Z']])]);

    return $request->refresh();
}

describe('RCV-START', function () {
    it('queues a request and hands the worker the package key, sealed, without ever storing the code', function () {
        $response = rrOwner()->post('/admin/recovery', rrBody());

        $request = RecoveryRequest::query()->safe()->firstOrFail();
        $response->assertRedirect('/admin/recovery/'.$request->uuid)->assertSessionHasNoErrors();
        expect($request->status)->toBe('QUEUED')->and($request->mode)->toBe('drill')->and($request->requested_by)->toBe($this->owner->id)
            ->and($request->key_id)->toBe($this->key->key_id)->and($request->seal_id)->toBe($this->seal->id())
            ->and($request->expires_at->isFuture())->toBeTrue();

        // Only the worker's own key opens the blob, and what it opens is the package key pair.
        $blob = DB::table('recovery_requests')->value('sealed_key');
        $blob = is_resource($blob) ? stream_get_contents($blob) : $blob;
        expect($blob)->not->toBeEmpty()->and($this->seal->open($blob))->toBe($this->pair)
            ->and((new RecoverySeal)->open($blob))->toBeNull(); // another process (a restarted worker) cannot

        // Nowhere else: no table, no audit entry, no session, no flash.
        $plain = strtolower(str_replace('-', '', $this->code));
        foreach (['recovery_requests', 'audit_logs', 'idempotency_keys', 'ops_events'] as $table) {
            $text = strtolower(DB::selectOne("SELECT coalesce(string_agg(t::text, ' '), '') AS text FROM {$table} t")->text);
            expect(str_contains($text, $plain))->toBeFalse("{$table} holds the code")
                ->and(str_contains($text, strtolower($this->code)))->toBeFalse("{$table} holds the code")
                ->and(str_contains($text, bin2hex($this->pair)))->toBeFalse("{$table} holds the key pair");
        }
        expect(json_encode(session()->all()))->not->toContain($this->code)
            ->and(session()->getOldInput())->not->toHaveKey('code');
        $event = auditEvents('recovery.requested')->sole();
        expect($event->data)->toEqual(['mode' => 'drill', 'source' => 'backup', 'key_id' => $this->key->key_id]);
    });

    it('answers a repeated client_uuid with the same request and creates no second one', function () {
        $body = rrBody();
        rrOwner()->post('/admin/recovery', $body)->assertSessionHasNoErrors();
        rrOwner()->post('/admin/recovery', $body)->assertSessionHasNoErrors();

        expect(RecoveryRequest::query()->count())->toBe(1)->and(auditEvents('recovery.requested'))->toHaveCount(1);
    });

    it('is refused for a code that is not the package\'s, with the field message and no input kept', function () {
        rrOwner()->post('/admin/recovery', rrBody(['code' => BackupKey::generateCode()]))
            ->assertSessionHasErrors(['code' => 'Kode pemulihan tidak cocok dengan kunci backup.']);
        rrOwner()->post('/admin/recovery', rrBody(['code' => 'NOT-A-CODE']))->assertSessionHasErrors('code');

        expect(RecoveryRequest::query()->count())->toBe(0)->and(session()->getOldInput())->not->toHaveKey('code');
    });

    it('is refused with OPS_UNAVAILABLE when the worker has published no fresh key', function () {
        unlink($this->root.'/control/'.RecoverySeal::FILE);
        rrOwner()->post('/admin/recovery', rrBody())->assertSessionHasErrors(['form']);
        expect(RecoveryRequest::query()->count())->toBe(0);

        $this->seal->publish();
        file_put_contents($this->root.'/control/'.RecoverySeal::FILE, json_encode([
            'id' => $this->seal->id(), 'public_key' => base64_encode($this->seal->publicKey()), 'published_at' => gmdate('Y-m-d\TH:i:s\Z', time() - 3600),
        ]));
        rrOwner()->postJson('/admin/recovery', rrBody())->assertStatus(409)->assertJsonPath('error.code', 'OPS_UNAVAILABLE');
    });

    it('needs a recent password confirmation, then no request exists', function () {
        $this->actingAs($this->owner)->post('/admin/recovery', rrBody())->assertRedirect('/user/confirm-password');
        rrOwner(time() - 4 * 3600)->post('/admin/recovery', rrBody())->assertRedirect('/user/confirm-password');

        expect(RecoveryRequest::query()->count())->toBe(0);
    });

    it('refuses an unknown package, an unknown mode and a missing field', function () {
        rrOwner()->post('/admin/recovery', rrBody(['source' => (string) Str::uuid()]))->assertSessionHasErrors('form');
        rrOwner()->post('/admin/recovery', rrBody(['mode' => 'wipe']))->assertSessionHasErrors('mode');
        rrOwner()->post('/admin/recovery', rrBody(['client_uuid' => 'x']))->assertSessionHasErrors('client_uuid');
        // A package that is not VERIFIED, or whose file is gone, is not a source.
        $this->run->forceFill(['status' => 'FAILED'])->save();
        rrOwner()->post('/admin/recovery', rrBody())->assertSessionHasErrors('form');

        expect(RecoveryRequest::query()->count())->toBe(0);
    });

    it('is refused while a backup is queued or running, and only one recovery is active', function () {
        BackupRun::query()->create(['uuid' => (string) Str::uuid(), 'kind' => 'manual', 'status' => 'QUEUED']);
        rrOwner()->post('/admin/recovery', rrBody())->assertSessionHasErrors(['form' => 'Backup atau pemulihan lain sedang berjalan. Tunggu sampai selesai.']);
        BackupRun::query()->where('status', 'QUEUED')->delete();

        rrOwner()->post('/admin/recovery', rrBody())->assertSessionHasNoErrors();
        rrOwner()->post('/admin/recovery', rrBody())->assertSessionHasErrors('form');
        expect(RecoveryRequest::query()->count())->toBe(1);
        // The database itself refuses a second active request, whatever the code does.
        expect(fn () => DB::table('recovery_requests')->insert(['uuid' => (string) Str::uuid(), 'mode' => 'drill', 'status' => 'QUEUED', 'expires_at' => now()->addMinute()]))
            ->toThrow(QueryException::class);
    });

    it('is refused for the Admin Operasional and the Kasir', function () {
        foreach ([$this->admin, $this->cashier] as $user) {
            $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()])->postJson('/admin/recovery', rrBody())
                ->assertStatus(403)->assertJsonPath('error.code', 'FORBIDDEN');
        }
        expect(RecoveryRequest::query()->count())->toBe(0);
    });
});

describe('RCV-CONFIRM and RCV-DRILL', function () {
    it('needs the exact phrase for a restore, a password from the last five minutes, and then hands over to the worker', function () {
        $request = rrValidated('restore');
        $url = '/admin/recovery/'.$request->uuid.'/confirm';

        // (The framework trims surrounding spaces, so "PULIHKAN " is the word itself; the form's button needs it exact.)
        foreach (['', 'pulihkan', 'PULIHKA', 'PULIHKAN!'] as $phrase) {
            rrOwner()->post($url, ['client_uuid' => (string) Str::uuid(), 'phrase' => $phrase])->assertSessionHasErrors(['phrase' => 'Ketik PULIHKAN untuk melanjutkan.']);
        }
        rrOwner(time() - 600)->post($url, ['client_uuid' => (string) Str::uuid(), 'phrase' => 'PULIHKAN'])->assertRedirect('/user/confirm-password');
        expect($request->refresh()->status)->toBe('VALIDATED');

        rrOwner(time() - 200)->post($url, ['client_uuid' => (string) Str::uuid(), 'phrase' => 'PULIHKAN'])->assertSessionHasNoErrors();
        expect($request->refresh()->status)->toBe('CONFIRMED')->and($request->confirmed_by)->toBe($this->owner->id)
            ->and(auditEvents('recovery.confirmed'))->toHaveCount(1);
    });

    it('needs the Owner to confirm the origin of a package this installation did not sign, and audits it (KASIR-NEW-08)', function (string $mode, string $origin) {
        $request = rrValidated($mode, $origin);
        $url = '/admin/recovery/'.$request->uuid.'/confirm';
        $body = fn (array $extra = []) => ['client_uuid' => (string) Str::uuid(), 'phrase' => 'PULIHKAN'] + $extra;

        rrOwner()->post($url, $body())->assertSessionHasErrors('accept_origin');
        rrOwner()->post($url, $body(['accept_origin' => false]))->assertSessionHasErrors('accept_origin');
        expect($request->refresh()->status)->toBe('VALIDATED')->and(auditEvents('recovery.confirmed'))->toHaveCount(0);

        rrOwner()->post($url, $body(['accept_origin' => true]))->assertSessionHasNoErrors();
        $request->refresh();
        expect($request->status)->toBe('CONFIRMED')->and($request->summary['origin_accepted_by'])->toBe($this->owner->id)
            ->and($request->summary['package']['origin'])->toBe($origin)
            ->and((array) auditEvents('recovery.confirmed')->sole()->data)->toMatchArray(['origin' => $origin, 'origin_accepted' => true]);
    })->with([['restore', 'unsigned'], ['drill', 'invalid']]);

    it('starts a drill without a phrase', function () {
        $request = rrValidated('drill');

        rrOwner()->post('/admin/recovery/'.$request->uuid.'/confirm', ['client_uuid' => (string) Str::uuid()])->assertSessionHasNoErrors();

        expect($request->refresh()->status)->toBe('CONFIRMED');
    });

    it('is refused for a request that is not waiting, or has expired, with RECOVERY_STATE', function () {
        $request = rrValidated('drill');
        $body = fn () => ['client_uuid' => (string) Str::uuid()];
        DB::table('recovery_requests')->where('id', $request->id)->update(['expires_at' => now()->subMinute()]);

        rrOwner()->postJson('/admin/recovery/'.$request->uuid.'/confirm', $body())->assertStatus(409)->assertJsonPath('error.code', 'RECOVERY_STATE')
            ->assertJsonPath('error.message', 'Permintaan pemulihan ini sudah kedaluwarsa. Mulai lagi dari Backup & Pemulihan.');
        DB::table('recovery_requests')->where('id', $request->id)->update(['expires_at' => now()->addHour(), 'status' => 'RUNNING', 'confirmed_by' => $this->owner->id, 'confirmed_at' => now(), 'sealed_key' => null]);
        rrOwner()->postJson('/admin/recovery/'.$request->uuid.'/confirm', $body())->assertStatus(409)->assertJsonPath('error.code', 'RECOVERY_STATE');
        expect(auditEvents('recovery.confirmed'))->toHaveCount(0);
    });

    it('is refused for the Admin Operasional and the Kasir', function () {
        $request = rrValidated('drill');
        foreach ([$this->admin, $this->cashier] as $user) {
            $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()])
                ->postJson('/admin/recovery/'.$request->uuid.'/confirm', ['client_uuid' => (string) Str::uuid()])->assertStatus(403);
        }
        expect($request->refresh()->status)->toBe('VALIDATED');
    });
});

describe('RCV-CANCEL', function () {
    it('cancels a request that is not confirmed, clears its key and returns to Backup & pemulihan', function () {
        $request = rrValidated('restore');

        rrOwner()->post('/admin/recovery/'.$request->uuid.'/cancel', ['client_uuid' => (string) Str::uuid()])->assertRedirect('/admin/backup');

        expect($request->refresh()->status)->toBe('CANCELLED')->and(auditEvents('recovery.cancelled'))->toHaveCount(1)
            ->and(DB::table('recovery_requests')->whereNotNull('sealed_key')->count())->toBe(0);
        // Another can be started now, and the cancelled one cannot be cancelled or confirmed again.
        rrOwner()->postJson('/admin/recovery/'.$request->uuid.'/cancel', ['client_uuid' => (string) Str::uuid()])->assertStatus(409)->assertJsonPath('error.code', 'RECOVERY_STATE');
        rrOwner()->post('/admin/recovery', rrBody())->assertSessionHasNoErrors();
    });

    it('cannot cancel once the worker has the request', function () {
        $request = rrValidated('restore');
        foreach (['CONFIRMED', 'RUNNING', 'COMPLETED'] as $status) {
            DB::table('recovery_requests')->where('id', $request->id)->update(['status' => $status, 'confirmed_by' => $this->owner->id, 'confirmed_at' => now(), 'sealed_key' => null]);
            rrOwner()->postJson('/admin/recovery/'.$request->uuid.'/cancel', ['client_uuid' => (string) Str::uuid()])->assertStatus(409)->assertJsonPath('error.code', 'RECOVERY_STATE');
        }
    });
});

describe('SCR-RECOVERY', function () {
    it('shows the request to the Owner without any key material, and 403 to everyone else', function () {
        $request = rrValidated('restore');

        $page = rrOwner()->get('/admin/recovery/'.$request->uuid);
        $page->assertInertia(fn (Assert $p) => $p->component('admin/recovery')
            ->where('recovery.uuid', $request->uuid)->where('recovery.mode', 'restore')->where('recovery.status', 'VALIDATED')
            ->where('recovery.can_confirm', true)->where('recovery.can_cancel', true)->where('recovery.working', false)
            ->where('recovery.source.label', $this->run->file_name)
            ->has('recovery.steps', 8)->has('password_confirmed_for'));
        $html = $page->getContent();
        foreach (['sealed_key', $this->code, bin2hex($this->pair), base64_encode($this->pair)] as $secret) {
            expect(str_contains($html, $secret))->toBeFalse("the page carries {$secret}");
        }

        foreach ([$this->admin, $this->cashier] as $user) {
            $this->actingAs($user)->get('/admin/recovery/'.$request->uuid)->assertForbidden();
        }
        rrOwner()->get('/admin/recovery/'.Str::uuid())->assertNotFound();
    });

    it('says a request that waited too long has expired', function () {
        $request = rrValidated('drill');
        DB::table('recovery_requests')->where('id', $request->id)->update(['expires_at' => now()->subMinute()]);

        rrOwner()->get('/admin/recovery/'.$request->uuid)->assertInertia(fn (Assert $p) => $p->where('recovery.status', 'EXPIRED')->where('recovery.can_confirm', false));
    });

    it('keeps the props of contracts/props/admin/recovery.json (FT-CONTRACT-03)', function () {
        $validated = rrValidated('restore');
        $responses = [rrOwner()->get('/admin/recovery/'.$validated->uuid)->assertOk()->viewData('page')['props']];
        DB::table('recovery_requests')->where('id', $validated->id)->update(['expires_at' => now()->subMinute()]);
        $responses[] = rrOwner()->get('/admin/recovery/'.$validated->uuid)->assertOk()->viewData('page')['props'];

        $shared = json_decode((string) file_get_contents(ContractProps::path('_shared')), true, flags: JSON_THROW_ON_ERROR);
        [$committed, $generated] = ContractProps::compare('admin/recovery', ContractProps::page($responses, $shared));
        expect($committed)->toBe($generated, 'contracts/props is stale: KASIR_WRITE_CONTRACTS=1 php artisan test --filter=FT-CONTRACT-03');
    });

    it('offers the start form on Backup & pemulihan with the packages that can be used', function () {
        rrOwner()->get('/admin/backup')->assertInertia(fn (Assert $p) => $p->component('admin/backup')
            ->where('recovery.worker_ready', true)->where('recovery.active', null)->where('recovery.last_drill_at', null)
            ->has('recovery.sources', 1)->where('recovery.sources.0.uuid', $this->run->uuid)->where('recovery.sources.0.type', 'backup')
            ->where('recovery.upload.max_bytes', 20 * 1024 * 1024 * 1024));
    });
});

describe('the maintenance switch (SCR-MAINTENANCE)', function () {
    $on = fn () => RecoveryControl::write(['state' => 'running', 'maintenance' => true, 'mode' => 'restore', 'phase' => 'restore', 'steps' => RecoveryControl::pendingSteps(), 'message' => 'Sedang memulihkan data.', 'names' => ['live_db' => 'secret_db_name']]);

    it('sends pages to the progress page and refuses forms and JSON with MAINTENANCE', function () use ($on) {
        $on();

        $this->actingAs($this->owner)->get('/admin')->assertRedirect('/pemulihan')->assertHeader('Retry-After', '30');
        $this->actingAs($this->owner)->get('/', ['X-Inertia' => 'true'])->assertStatus(409)->assertHeader('X-Inertia-Location', '/pemulihan');
        $this->actingAs($this->owner)->post('/pos/checkout', [])->assertStatus(503)->assertJsonPath('error.code', 'MAINTENANCE');
        $this->postJson('/login', ['username' => 'x', 'password' => 'y'])->assertStatus(503)->assertJsonPath('error.code', 'MAINTENANCE');
        $this->getJson('/admin/backup')->assertStatus(503)->assertJsonPath('error.code', 'MAINTENANCE');
    });

    it('keeps the health check, the progress page and the assets reachable', function () use ($on) {
        $on();

        $this->get('/up')->assertOk()->assertSee('Pemulihan data sedang berjalan.');
        $this->get('/version')->assertOk();
        $this->get('/pemulihan')->assertOk()->assertInertia(fn (Assert $p) => $p->component('recovery/status')->where('status.state', 'running'));
    });

    it('shows only generic progress, never a name, a path or business data', function () use ($on) {
        $on();

        $json = $this->getJson('/pemulihan')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        expect($json->json('status'))->toHaveKeys(['state', 'mode', 'steps', 'message', 'started_at', 'updated_at', 'numbering_blocked'])
            ->and($json->json('status.steps.0'))->toBe(['key' => 'lock', 'label' => 'Mengunci aplikasi', 'status' => 'pending'])
            ->and($json->getContent())->not->toContain('secret_db_name')->not->toContain('names')->not->toContain('live_db');
        $this->get('/pemulihan')->assertOk()->assertDontSee('secret_db_name');
    });

    it('fails closed when the control file cannot be read, and opens again when it says so', function () {
        file_put_contents($this->root.'/control/'.RecoveryControl::FILE, '{not json');
        $this->actingAs($this->owner)->get('/admin')->assertRedirect('/pemulihan');
        $this->getJson('/pemulihan')->assertJsonPath('status.state', 'attention');

        RecoveryControl::write(['state' => 'completed', 'maintenance' => false, 'message' => 'Pemulihan selesai.', 'steps' => []]);
        $this->actingAs($this->owner)->get('/admin')->assertOk();
        $this->getJson('/pemulihan')->assertJsonPath('status.state', 'completed');

        RecoveryControl::clear();
        $this->getJson('/pemulihan')->assertJsonPath('status.state', 'idle')->assertJsonPath('status.steps', []);
    });
});
