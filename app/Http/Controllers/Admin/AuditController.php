<?php

namespace App\Http\Controllers\Admin;

use App\Support\Audit;
use App\Support\AuditCatalog;
use App\Support\BusinessTime;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * SCR-AUDIT (AUD-FILTER, AUD-MORE): the append-only audit log for the Owner, newest first. Filters are a
 * date range of at most 366 days (WIB business dates), one user and one event type; paging is by cursor
 * (the id of the last row), so rows added meanwhile never shift a page. The same route answers the
 * "Muat lebih banyak" request with JSON.
 */
class AuditController
{
    private const PAGE = 50;

    private const MAX_DAYS = 366;

    public function __invoke(Request $request): Response|JsonResponse
    {
        $today = BusinessTime::date();
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'user' => ['nullable', 'integer', Rule::exists('users', 'id')],
            'event' => ['nullable', 'string', Rule::in(AuditCatalog::events())],
            'cursor' => ['nullable', 'integer', 'min:1'],
        ], [
            'from.date_format' => 'Tanggal awal tidak valid.',
            'to.date_format' => 'Tanggal akhir tidak valid.',
            'event.in' => 'Jenis aktivitas tidak dikenal.',
        ]);

        $to = $data['to'] ?? $today;
        $from = $data['from'] ?? CarbonImmutable::createFromFormat('Y-m-d', $to, BusinessTime::zone())->subDays(6)->format('Y-m-d');
        $days = (int) CarbonImmutable::createFromFormat('Y-m-d', $from, BusinessTime::zone())->diffInDays(CarbonImmutable::createFromFormat('Y-m-d', $to, BusinessTime::zone()), false);
        if ($days < 0) {
            throw ValidationException::withMessages(['to' => 'Tanggal akhir tidak boleh sebelum tanggal awal.']);
        }
        if ($days + 1 > self::MAX_DAYS) {
            throw ValidationException::withMessages(['to' => 'Rentang tanggal maksimal 366 hari.']);
        }

        [$start, $end] = BusinessTime::utcRange($from, $to);
        $rows = DB::table('audit_logs AS a')
            ->leftJoin('users AS u', 'u.id', '=', 'a.user_id')
            ->leftJoin('users AS ap', 'ap.id', '=', 'a.approver_id')
            ->leftJoin('outlets AS o', 'o.id', '=', 'a.outlet_id')
            ->where('a.occurred_at', '>=', $start)
            ->where('a.occurred_at', '<', $end)
            ->when($data['user'] ?? null, fn ($q, $id) => $q->where('a.user_id', (int) $id))
            ->when($data['event'] ?? null, fn ($q, $event) => $q->where('a.event', $event))
            ->when($data['cursor'] ?? null, fn ($q, $cursor) => $q->where('a.id', '<', (int) $cursor))
            ->orderByDesc('a.id')
            ->limit(self::PAGE + 1)
            ->get(['a.id', 'a.occurred_at', 'a.event', 'a.subject_label', 'a.subject_type', 'a.data', 'a.ip', 'u.name AS user_name', 'u.username', 'ap.name AS approver_name', 'o.code AS outlet_code']);

        $more = $rows->count() > self::PAGE;
        $page = $rows->take(self::PAGE);
        $entries = $page->map(fn (object $r) => [
            'id' => (int) $r->id,
            'at' => CarbonImmutable::parse($r->occurred_at)->utc()->toIso8601String(),
            'event' => $r->event,
            'label' => AuditCatalog::label($r->event),
            'user' => $r->user_name,
            'username' => $r->username,
            'approver' => $r->approver_name,
            'outlet' => $r->outlet_code,
            'subject' => $r->subject_label,
            'subjectType' => $r->subject_type,
            'ip' => $r->ip,
            // Entries never hold secrets; the filter runs once more at the edge as a second line.
            'data' => Audit::clean((array) json_decode((string) $r->data, true)),
        ])->values()->all();
        $next = $more ? $page->last()->id : null;

        if ($request->wantsJson()) {
            return response()->json(['entries' => $entries, 'nextCursor' => $next]);
        }

        return Inertia::render('admin/audit', [
            'entries' => $entries,
            'nextCursor' => $next,
            'filters' => ['from' => $from, 'to' => $to, 'user' => isset($data['user']) ? (int) $data['user'] : null, 'event' => $data['event'] ?? null],
            'users' => DB::table('users')->orderBy('name')->orderBy('id')->get(['id', 'name', 'username'])
                ->map(fn (object $u) => ['id' => (int) $u->id, 'name' => $u->name, 'username' => $u->username])->all(),
            'events' => AuditCatalog::groups(),
        ]);
    }
}
