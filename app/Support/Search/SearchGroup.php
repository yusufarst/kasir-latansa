<?php

namespace App\Support\Search;

use App\Models\User;

interface SearchGroup
{
    public function allowed(User $user): bool;

    /** @return array{key: string, label: string, total: int, items: list<array<string, mixed>>, more: ?string} */
    public function search(User $user, string $q): array;
}
