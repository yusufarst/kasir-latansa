<?php

use App\Models\AuditLog;
use App\Models\Outlet;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Tests\TestCase;

/*
 * Feature tests run against PostgreSQL 18 (docs/06 §2): the same engine, locks and constraints as
 * production. Unit tests boot the framework but touch no database.
 */
pest()->extend(TestCase::class)->use(RefreshDatabase::class)->in('Feature');
pest()->extend(TestCase::class)->in('Unit');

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
