<?php

use App\Models\AuditLog;
use App\Models\Outlet;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
 * Feature tests run against PostgreSQL 18 (docs/06 §2): the same engine, locks and constraints as
 * production. Unit tests boot the framework but touch no database.
 */
pest()->extend(TestCase::class)->use(RefreshDatabase::class)->in('Feature');
pest()->extend(TestCase::class)->in('Unit');
// Real contention between processes (docs/06 §2): its own database, real commits, no RefreshDatabase.
pest()->extend(TestCase::class)->in('Concurrency');

/** A synthetic user of the role, assigned to the given outlets (owners need none, R1). */
function userWithRole(string $role, array $outlets = [], array $attributes = []): User
{
    $user = User::factory()->create(['role' => $role] + $attributes);
    $user->outlets()->sync(collect($outlets)->map(fn ($o) => $o instanceof Outlet ? $o->id : $o)->all());

    return $user->fresh();
}

function auditEvents(string $event): Collection
{
    return AuditLog::query()->where('event', $event)->orderBy('id')->get();
}

/** A valid product form payload (FT-PROD-01, FT-PHOTO-01). */
function productPayload(array $overrides = []): array
{
    return $overrides + [
        'name' => 'Pulpen gel hitam',
        'code' => '',
        'unit_id' => Unit::query()->where('code', 'pcs')->value('id'),
        'price' => 4500,
        'min_stock_milli' => 5000,
        'track_stock' => true,
        'is_sellable' => true,
        'barcodes' => [],
        'client_uuid' => (string) Str::uuid(),
    ];
}
