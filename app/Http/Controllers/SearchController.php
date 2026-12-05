<?php

namespace App\Http\Controllers;

use App\Support\Search\SearchRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Pencarian Cepat records (SCR-CMDK, FT-SEARCH-01): q of 2–64 characters,
 * at most 5 results per group plus the group total. Each record group is
 * registered by the slice that builds its records, checks its own
 * permission and applies outlet scope (R1).
 */
class SearchController
{
    public function __invoke(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        if (mb_strlen($q) < 2) {
            return response()->json(['q' => $q, 'groups' => []]);
        }
        $q = mb_substr($q, 0, 64);

        return response()->json(['q' => $q, 'groups' => SearchRegistry::search($request->user(), $q)]);
    }
}
