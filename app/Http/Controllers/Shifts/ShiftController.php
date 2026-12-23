<?php

namespace App\Http\Controllers\Shifts;

use App\Models\Shift;
use App\Support\ApiError;
use App\Support\Audit;
use App\Support\BusinessTime;
use App\Support\Commit;
use App\Support\CommitResult;
use App\Support\Money;
use App\Support\OutletContext;
use App\Support\PaperWidth;
use App\Support\Permissions;
use App\Support\Reports\Metrics;
use App\Support\Shifts\ShiftCash;
use App\Support\Shifts\ShiftSummary;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Shifts: open (C-12, the partial unique index decides a second open), the list (SCR-SHIFTS), the
 * detail (SCR-SHIFT) and the recap print (PR-06). Without shift.manage a user sees only own shifts
 * (R4); everything stays within the active outlet (R1).
 */
class ShiftController
{
    public const PER_PAGE = 25;

    public function index(Request $request, OutletContext $outlet): Response|JsonResponse
    {
        $user = $request->user();
        $manage = Permissions::has($user, 'shift.manage');
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'status' => ['nullable', Rule::in(['OPEN', 'COUNTED', 'CLOSED'])],
            'user' => ['nullable', 'integer'],
            'page' => ['nullable', 'integer', 'min:1'],
        ], ['to.after_or_equal' => 'Tanggal akhir sebelum tanggal awal.']);
        if (! empty($data['from']) && ! empty($data['to']) && CarbonImmutable::parse($data['from'])->diffInDays(CarbonImmutable::parse($data['to'])) > 365) {
            throw ValidationException::withMessages(['to' => 'Rentang tanggal paling lama 366 hari.']);
        }
        $page = (int) ($data['page'] ?? 1);
        $userFilter = $manage && ! empty($data['user']) ? (int) $data['user'] : null;

        $query = DB::table('shifts as h')->join('users as u', 'u.id', '=', 'h.user_id')
            ->leftJoin('shift_counts as c1', fn ($j) => $j->on('c1.shift_id', '=', 'h.id')->where('c1.seq', '=', 1))
            ->where('h.outlet_id', $outlet->id())
            ->when(! $manage, fn ($q) => $q->where('h.user_id', $user->id))
            ->when($userFilter, fn ($q, $id) => $q->where('h.user_id', $id))
            ->when($data['status'] ?? null, fn ($q, $st) => $q->where('h.status', $st))
            ->when($data['from'] ?? null, fn ($q, $d) => $q->where('h.business_date', '>=', $d))
            ->when($data['to'] ?? null, fn ($q, $d) => $q->where('h.business_date', '<=', $d));
        $total = (clone $query)->count();
        $rows = $query->orderByDesc('h.opened_at')->orderByDesc('h.id')->forPage($page, self::PER_PAGE)
            ->get(['h.id', 'h.status', 'h.business_date', 'h.opened_at', 'h.closed_at', 'h.difference', 'u.name as cashier',
                DB::raw('c1.counted_cash - c1.expected_cash AS first_difference'), DB::raw(Metrics::RECOUNTED_SQL.' AS recounted')]);

        $from = ($page - 1) * self::PER_PAGE + 1;
        $list = [
            'from' => $from,
            'total' => $total,
            'data' => $rows->map(fn ($r) => [
                'id' => (int) $r->id,
                'status' => $r->status,
                'cashier' => $r->cashier,
                'date' => $r->business_date,
                'openedAt' => $r->opened_at,
                'closedAt' => $r->closed_at,
                // A difference is shown once the shift is closed (BR-09, blind count).
                'difference' => $r->status === 'CLOSED' ? (int) $r->difference : null,
                // KASIR-GAP-009: a recount never hides a first count that did not match.
                'firstDifference' => $r->status === 'CLOSED' && $r->recounted ? (int) $r->first_difference : null,
            ])->all(),
            'nextPage' => $from + $rows->count() - 1 < $total ? $page + 1 : null,
        ];
        if ($request->wantsJson()) {
            return response()->json($list);
        }

        return Inertia::render('shifts/index', [
            'shifts' => $list,
            'filters' => ['from' => $data['from'] ?? null, 'to' => $data['to'] ?? null, 'status' => $data['status'] ?? null, 'user' => $userFilter],
            'cashiers' => $manage
                ? DB::table('users as u')->whereExists(fn ($e) => $e->from('shifts')->whereColumn('shifts.user_id', 'u.id')->where('shifts.outlet_id', $outlet->id()))
                    ->orderByRaw('lower(u.name)')->get(['u.id', 'u.name'])
                : [],
            'can' => ['manage' => $manage],
        ]);
    }

    public function show(Request $request, Shift $shift, OutletContext $context): Response
    {
        $this->authorizeView($request, $shift, $context);
        $user = $request->user();
        // BR-09: before the count nobody gets the cash movements, the earlier counts or the amount of each sale.
        $counted = ShiftSummary::counted($shift);

        return Inertia::render('shifts/show', [
            'shift' => ShiftSummary::for($shift, $user),
            'cashMovements' => $counted
                ? DB::table('cash_movements as m')->join('users as u', 'u.id', '=', 'm.user_id')
                    ->where('m.shift_id', $shift->id)->orderBy('m.id')
                    ->get(['m.id', 'm.direction', 'm.amount', 'm.reason', 'm.note', 'm.created_at', 'u.name as user'])
                    ->map(fn ($m) => ['id' => (int) $m->id, 'direction' => $m->direction, 'amount' => (int) $m->amount, 'reason' => $m->reason, 'note' => $m->note, 'at' => $m->created_at, 'user' => $m->user])->all()
                : [],
            'counts' => $counted
                ? DB::table('shift_counts as c')->join('users as u', 'u.id', '=', 'c.counted_by')->where('c.shift_id', $shift->id)->orderBy('c.seq')
                    ->get(['c.seq', 'c.counted_cash', 'c.expected_cash', 'c.created_at', 'u.name as user'])
                    ->map(fn ($c) => ['seq' => (int) $c->seq, 'counted' => (int) $c->counted_cash, 'expected' => (int) $c->expected_cash, 'at' => $c->created_at, 'user' => $c->user])->all()
                : [],
            'can' => ['close' => $shift->status !== 'CLOSED' && ShiftCash::mayAct($user, $shift), 'print' => $shift->status === 'CLOSED'],
            // SHIFT-OPEN-SALE: the shift's latest sales, linked to the sale page for holders of pos.sell or sales.view_all.
            'sales' => Permissions::allows($user, 'pos.sell|sales.view_all')
                ? DB::table('sales')->where('shift_id', $shift->id)->orderByDesc('id')->limit(30)
                    ->get(['id', 'number', 'status', 'grand_total', 'created_at'])
                    ->map(fn ($s) => ['id' => (int) $s->id, 'number' => $s->number, 'status' => $s->status, 'total' => $counted ? (int) $s->grand_total : null, 'at' => $s->created_at])->all()
                : [],
        ]);
    }

    public function print(Request $request, Shift $shift, OutletContext $context): HttpResponse
    {
        $this->authorizeView($request, $shift, $context);
        abort_unless($shift->status === 'CLOSED', 404);

        return response()->view('print.shift', ['s' => ShiftSummary::for($shift, $request->user()), 'outlet' => $shift->outlet, 'paperWidth' => PaperWidth::of($request)])
            ->header('Cache-Control', 'private, no-store');
    }

    private function authorizeView(Request $request, Shift $shift, OutletContext $context): void
    {
        abort_unless($context->allows($shift->outlet_id), 404); // R1
        $user = $request->user();
        abort_unless($shift->user_id === $user->id || Permissions::has($user, 'shift.manage'), 403); // R4
    }

    public function store(Request $request, OutletContext $context): RedirectResponse
    {
        $outlet = $context->current();
        abort_if($outlet === null, 404);
        $user = $request->user();

        $data = $request->validate([
            'opening_float' => ['required', 'integer', 'min:0', 'max:'.Money::MAX],
            'client_uuid' => ['required', 'uuid'],
        ], ['opening_float.*' => 'Isi modal awal dengan angka Rp0 atau lebih.']);

        try {
            $result = Commit::run($user, 'shifts.store', $data['client_uuid'], ['outlet_id' => $outlet->id, 'opening_float' => (int) $data['opening_float']], function () use ($user, $outlet, $data): CommitResult {
                $shift = Shift::query()->create([
                    'outlet_id' => $outlet->id,
                    'user_id' => $user->id,
                    'status' => 'OPEN',
                    'opening_float' => (int) $data['opening_float'],
                    'opened_at' => now(),
                    'business_date' => BusinessTime::date(),
                ]);
                Audit::record('shift.opened', $shift, ['opening_float' => $shift->opening_float], null, $outlet->id, $user);

                return new CommitResult(['shift_id' => $shift->id], 'shift', $shift->id);
            }, $outlet->id);
        } catch (UniqueConstraintViolationException) {
            throw new ApiError('SHIFT_ALREADY_OPEN');
        }

        Inertia::flash('toast', ['type' => $result->replayed ? 'info' : 'success', 'message' => 'Shift dibuka. Selamat berjualan.']);

        return redirect()->route('pos.index');
    }
}
