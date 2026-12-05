<?php

namespace App\Support;

use App\Models\Outlet;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * The outlet a signed-in user is acting in (R1, D-02). Resolved once per request by the
 * ResolveOutlet middleware from the session, then `last_outlet_id`, then the first accessible
 * outlet. Outlet-owned queries scope by `id()`; records of other outlets answer 404.
 */
final class OutletContext
{
    private ?Outlet $current = null;

    /** @var Collection<int, Outlet> */
    private Collection $accessible;

    public function __construct()
    {
        $this->accessible = collect();
    }

    public function resolve(User $user, ?int $preferred): void
    {
        $this->accessible = $user->accessibleOutlets();
        $this->current = $this->accessible->firstWhere('id', $preferred)
            ?? $this->accessible->firstWhere('id', $user->last_outlet_id)
            ?? $this->accessible->first();
    }

    public function current(): ?Outlet
    {
        return $this->current;
    }

    public function id(): ?int
    {
        return $this->current?->id;
    }

    /** @return Collection<int, Outlet> */
    public function accessible(): Collection
    {
        return $this->accessible;
    }

    public function allows(int $outletId): bool
    {
        return $this->accessible->contains('id', $outletId);
    }
}
