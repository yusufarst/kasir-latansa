<?php

namespace App\Support\Search;

use App\Models\User;

/** Record groups of Pencarian Cepat, in display order (docs/04 §5.3). */
final class SearchRegistry
{
    /** @var list<class-string<SearchGroup>> */
    private const GROUPS = [ProductSearch::class, SaleSearch::class, StockDocumentSearch::class];

    /** @return list<array{key: string, label: string, total: int, items: list<array<string, mixed>>, more: ?string}> */
    public static function search(User $user, string $q): array
    {
        $groups = [];
        foreach (self::GROUPS as $class) {
            $group = new $class;
            if (! $group->allowed($user)) {
                continue;
            }
            $result = $group->search($user, $q);
            if ($result['total'] > 0) {
                $groups[] = $result;
            }
        }

        return $groups;
    }

    /** Escape LIKE wildcards so % and _ match literally (FT-SEARCH-01). */
    public static function like(string $q): string
    {
        return '%'.addcslashes($q, '\\%_').'%';
    }
}
