<?php

namespace App\Http\Controllers\Sales;

use App\Models\Sale;
use App\Support\Approvals\Approvals;
use App\Support\OutletContext;
use App\Support\PaperWidth;
use App\Support\Permissions;
use App\Support\Sales\SaleVoid;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Sales: the list (SCR-SALES), the detail (SCR-SALE) and the receipt print view (SCR-PRINT).
 * R1 limits everything to the active outlet; R-VIEW lets holders of pos.sell without
 * sales.view_all list only their own sales but open any sale of the outlet by its exact number,
 * typed or scanned, with or without dashes. A copy (`copy=1`, marked SALINAN) needs sales.reprint.
 */
class SaleController
{
    public const PER_PAGE = 25;

    public function index(Request $request, OutletContext $outlet): InertiaResponse|JsonResponse|RedirectResponse
    {
        $user = $request->user();
        $all = Permissions::has($user, 'sales.view_all');
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:64'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'status' => ['nullable', Rule::in(['COMPLETED', 'VOIDED'])],
            'user' => ['nullable', 'integer'],
            'page' => ['nullable', 'integer', 'min:1'],
        ], ['to.after_or_equal' => 'Tanggal akhir sebelum tanggal awal.']);

        // SALES-LOOKUP: an exact number opens the sale, R-VIEW included.
        $q = trim((string) ($data['q'] ?? ''));
        $scanMiss = null;
        if ($q !== '') {
            $number = self::find($q, $outlet->id())?->number;
            if ($number !== null) {
                return redirect()->route('sales.show', $number);
            }
            $scanMiss = $q;
        }

        $today = CarbonImmutable::now('Asia/Jakarta')->toDateString();
        $from = $data['from'] ?? $today;
        $to = $data['to'] ?? $from;
        if (CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) > 365) {
            throw ValidationException::withMessages(['to' => 'Rentang tanggal paling lama 366 hari.']);
        }
        $page = (int) ($data['page'] ?? 1);
        $userFilter = $all && ! empty($data['user']) ? (int) $data['user'] : null;

        $query = DB::table('sales as s')->join('users as u', 'u.id', '=', 's.user_id')
            ->where('s.outlet_id', $outlet->id())
            ->whereBetween('s.business_date', [$from, $to])
            ->when(! $all, fn ($b) => $b->where('s.user_id', $user->id))
            ->when($userFilter, fn ($b, $id) => $b->where('s.user_id', $id))
            ->when($data['status'] ?? null, fn ($b, $st) => $b->where('s.status', $st));
        $total = (clone $query)->count();
        $rows = $query->orderByDesc('s.id')->forPage($page, self::PER_PAGE)
            ->get(['s.id', 's.number', 's.status', 's.grand_total', 's.created_at', 'u.name as cashier',
                DB::raw('(SELECT count(*) FROM sale_lines l WHERE l.sale_id = s.id) AS lines'),
                DB::raw('EXISTS (SELECT 1 FROM sale_returns r WHERE r.sale_id = s.id) AS returned')]);

        $start = ($page - 1) * self::PER_PAGE + 1;
        $list = [
            'from' => $start,
            'total' => $total,
            'data' => $rows->map(fn ($r) => [
                'id' => (int) $r->id,
                'number' => $r->number,
                'status' => $r->status,
                'total' => (int) $r->grand_total,
                'at' => $r->created_at,
                'cashier' => $r->cashier,
                'lines' => (int) $r->lines,
                'returned' => (bool) $r->returned,
            ])->all(),
            'nextPage' => $start + $rows->count() - 1 < $total ? $page + 1 : null,
        ];
        if ($request->wantsJson()) {
            return response()->json($list);
        }

        return Inertia::render('sales/index', [
            'sales' => $list,
            'filters' => ['from' => $from, 'to' => $to, 'status' => $data['status'] ?? null, 'user' => $userFilter],
            'scanMiss' => $scanMiss,
            'cashiers' => $all
                ? DB::table('users as u')->whereExists(fn ($e) => $e->from('sales')->whereColumn('sales.user_id', 'u.id')->where('sales.outlet_id', $outlet->id()))->orderByRaw('lower(u.name)')->get(['u.id', 'u.name'])
                : [],
            'can' => ['viewAll' => $all, 'shifts' => Permissions::allows($user, 'shift.own|shift.manage')],
        ]);
    }

    public function show(Request $request, OutletContext $outlet, string $number): InertiaResponse
    {
        $user = $request->user();
        $sale = self::find($number, $outlet->id());
        abort_if($sale === null, 404);
        $sale->load(['lines', 'payments', 'user:id,name']);
        $shift = DB::table('shifts')->where('id', $sale->shift_id)->first(['id', 'status', 'user_id']);
        $returns = DB::table('sale_returns as r')->join('users as u', 'u.id', '=', 'r.user_id')->where('r.sale_id', $sale->id)->orderBy('r.id')
            ->get(['r.number', 'r.refund_amount', 'r.refund_method_name', 'r.reason', 'r.created_at', 'u.name as user']);
        $completed = $sale->status === 'COMPLETED';
        $returnable = $completed && $sale->lines->contains(fn ($l) => $l->returned_qty_milli < $l->qty_milli);
        $ownShiftOpen = DB::table('shifts')->where('user_id', $user->id)->where('outlet_id', $outlet->id())->where('status', 'OPEN')->exists();
        $canVoid = $completed && Permissions::allows($user, 'sales.void|approval:sales.void');

        return Inertia::render('sales/show', [
            'sale' => [
                'id' => $sale->id,
                'number' => $sale->number,
                'status' => $sale->status,
                'at' => $sale->created_at?->toIso8601String(),
                'cashier' => $sale->user?->name,
                'subtotal' => $sale->subtotal,
                'discount' => $sale->discount_amount,
                // "Diskon (disetujui {nama})" (BR-27, docs/04 W-14): only when an approver backed it.
                'discountApprover' => $sale->discount_approved_by ? DB::table('users')->where('id', $sale->discount_approved_by)->value('name') : null,
                'total' => $sale->grand_total,
                'tendered' => $sale->cash_tendered,
                'change' => $sale->change_amount,
                'voidReason' => $sale->void_reason,
                'voidNote' => $sale->void_note,
                'voidedAt' => $sale->voided_at?->toIso8601String(),
                'shiftId' => $sale->shift_id,
                'shiftStatus' => $shift->status,
                'lines' => $sale->lines->sortBy('line_no')->values()->map(fn ($l) => [
                    'id' => $l->id, 'name' => $l->product_name, 'code' => $l->product_code, 'unit' => $l->unit_code,
                    'qtyMilli' => $l->qty_milli, 'price' => $l->unit_price, 'gross' => $l->line_amount, 'amount' => $l->net_amount, 'returnedMilli' => $l->returned_qty_milli,
                ])->all(),
                'payments' => $sale->payments->map(fn ($p) => ['method' => $p->method_name, 'kind' => $p->kind, 'amount' => $p->amount, 'reference' => $p->reference])->values()->all(),
                'returns' => $returns->map(fn ($r) => ['number' => $r->number, 'refund' => (int) $r->refund_amount, 'method' => $r->refund_method_name, 'reason' => $r->reason, 'at' => $r->created_at, 'user' => $r->user])->all(),
            ],
            'can' => [
                'reprint' => $completed && Permissions::has($user, 'sales.reprint'),
                'return' => $returnable && Permissions::allows($user, 'sales.return|approval:sales.return'),
                'returnNeedsShift' => ! $ownShiftOpen,
                'void' => $canVoid,
                // SALE-VOID: only while the sale's shift is OPEN and it has no returns (BR-10).
                'voidable' => $completed && $returns->isEmpty() && $shift->status === 'OPEN',
                'shift' => (int) $shift->user_id === $user->id ? Permissions::has($user, 'shift.own') : Permissions::has($user, 'shift.manage'),
            ],
            'voidReasons' => SaleVoid::REASONS,
            'approvers' => $canVoid && ! Permissions::has($user, 'sales.void') ? Approvals::approversFor('sales.void', $outlet->current(), $user) : [],
        ]);
    }

    public function receipt(Request $request, OutletContext $context, string $number): Response
    {
        $user = $request->user();
        $sale = self::find($number, null);
        abort_if($sale === null || ! $context->allows($sale->outlet_id), 404);
        $sale->load(['lines', 'payments', 'outlet', 'user:id,name']);

        // KASIR-DEF-003: a sale has one original. Only the selling cashier's first receipt of a completed sale is the
        // original; the conditional update claims it, so two tabs or a repeated request cannot both get one. Every
        // later receipt, any other viewer's and any of a voided sale is SALINAN, whatever the client asks.
        $voided = $sale->status === 'VOIDED';
        $original = ! $request->boolean('copy') && ! $voided && $sale->user_id === $user->id && $request->isMethod('GET')
            && DB::table('sales')->where('id', $sale->id)->whereNull('receipt_printed_at')->update(['receipt_printed_at' => now()]) === 1;
        abort_if(! $original && ! Permissions::allows($user, 'sales.reprint'), 403);

        return response()->view('print.receipt', ['sale' => $sale, 'copy' => ! $original, 'voided' => $voided, 'paperWidth' => PaperWidth::of($request)])
            ->header('Cache-Control', 'private, no-store');
    }

    /** A sale by its exact number, with or without dashes (IS-11, PR-02), within an outlet when given. */
    public static function find(string $number, ?int $outletId): ?Sale
    {
        $key = str_replace('-', '', mb_strtoupper(trim($number)));
        if ($key === '' || strlen($key) > 40) {
            return null;
        }

        return Sale::query()->whereRaw("replace(number, '-', '') = ?", [$key])
            ->when($outletId !== null, fn ($q) => $q->where('outlet_id', $outletId))->first();
    }
}
