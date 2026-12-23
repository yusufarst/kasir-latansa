<?php

namespace App\Http\Controllers\Stock;

use App\Support\Catalog\QuickRegistration;
use App\Support\OutletContext;
use App\Support\Permissions;
use App\Support\Stock\StockCount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Stock counts: the list (SCR-COUNTS), start (C-06), the count sheet with its review (SCR-COUNT),
 * post (C-08) and cancel (C-09). Quantities only: the sheet shows no values (R8). The count is blind
 * (BR-16): the sheet carries system quantities and differences only once the count is posted, or in the
 * review stage for holders of stock.count_post; never for a cancelled count.
 */
class StockCountController
{
    public const PER_PAGE = 25;

    private const STATUSES = ['DRAFT', 'POSTED', 'CANCELLED'];

    public function index(Request $request, OutletContext $outlet): Response|JsonResponse
    {
        $page = max(1, (int) $request->query('page', 1));
        $status = in_array($request->query('status'), self::STATUSES, true) ? (string) $request->query('status') : null;

        $query = DB::table('stock_documents as d')->join('users as u', 'u.id', '=', 'd.created_by')
            ->leftJoin('categories as c', 'c.id', '=', 'd.scope_category_id')
            ->where('d.outlet_id', $outlet->id())->where('d.type', 'SO')
            ->when($status, fn ($b, $s) => $b->where('d.status', $s));
        $total = (clone $query)->count();
        $rows = $query->orderByRaw("d.status = 'DRAFT' DESC")->orderByDesc('d.id')->forPage($page, self::PER_PAGE)
            ->get(['d.id', 'd.number', 'd.status', 'd.business_date', 'd.created_at', 'd.posted_at', 'u.name as user', 'c.name as category',
                DB::raw('(SELECT count(*) FROM stock_count_lines l WHERE l.stock_document_id = d.id) AS lines')]);

        $start = ($page - 1) * self::PER_PAGE + 1;
        $list = [
            'from' => $start,
            'total' => $total,
            'data' => $rows->map(fn ($r) => [
                'id' => (int) $r->id, 'number' => $r->number, 'status' => $r->status, 'date' => $r->business_date,
                'createdAt' => $r->created_at, 'postedAt' => $r->posted_at, 'user' => $r->user, 'category' => $r->category, 'lines' => (int) $r->lines,
            ])->all(),
            'nextPage' => $start + $rows->count() - 1 < $total ? $page + 1 : null,
        ];
        if ($request->wantsJson()) {
            return response()->json($list);
        }

        return Inertia::render('stock/counts', [
            'counts' => $list,
            'filters' => ['status' => $status],
            'categories' => DB::table('categories')->where('is_active', true)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function store(Request $request, OutletContext $context): JsonResponse
    {
        $outlet = $context->current();
        abort_if($outlet === null, 404);
        $input = $request->validate([
            'client_uuid' => ['required', 'uuid'],
            'scope_category_id' => ['nullable', 'integer', Rule::exists('categories', 'id')],
        ], ['scope_category_id.*' => 'Kategori tidak ditemukan.']);

        $result = StockCount::start($request->user(), $outlet, $input['client_uuid'], $input['scope_category_id'] ?? null);

        return response()->json($result->response + ['replayed' => $result->replayed]);
    }

    public function show(Request $request, OutletContext $outlet, int $count): Response
    {
        $document = DB::table('stock_documents as d')->join('users as u', 'u.id', '=', 'd.created_by')
            ->leftJoin('categories as c', 'c.id', '=', 'd.scope_category_id')
            ->leftJoin('users as p', 'p.id', '=', 'd.posted_by')
            ->where('d.id', $count)->where('d.outlet_id', $outlet->id())->where('d.type', 'SO')
            ->first(['d.id', 'd.number', 'd.status', 'd.business_date', 'd.created_at', 'd.posted_at', 'd.cancelled_at', 'd.scope_category_id', 'u.name as user', 'c.name as category', 'p.name as poster']);
        abort_if($document === null, 404);

        $lines = DB::table('stock_count_lines as l')->join('products as p', 'p.id', '=', 'l.product_id')->join('units as u', 'u.id', '=', 'p.unit_id')
            ->join('users as w', 'w.id', '=', 'l.counted_by')
            ->leftJoin('stock_balances as b', fn ($j) => $j->on('b.product_id', '=', 'l.product_id')->where('b.outlet_id', $outlet->id()))
            ->where('l.stock_document_id', $document->id)->orderByDesc('l.counted_at')->orderByDesc('l.id')
            ->get(['l.id', 'l.product_id', 'p.code', 'p.name', 'p.photo_sha256', 'u.code as unit', 'u.allows_decimal', 'l.counted_qty_milli', 'l.system_qty_milli',
                'l.version', 'l.counted_at', 'w.name as counter', 'l.delta_qty_milli', DB::raw('coalesce(b.qty_milli, 0) AS current_milli'),
                // KASIR-DEF-006: counted again by another document after this line was saved (StockCount::recounted).
                DB::raw(StockCount::RECOUNTED_SQL.' AS recounted')]);
        $draft = $document->status === 'DRAFT';
        $mayPost = $draft && Permissions::has($request->user(), 'stock.count_post');
        $reviewed = $draft && StockCount::reviewed((int) $document->id);
        $reveal = $document->status === 'POSTED' || ($reviewed && $mayPost);

        return Inertia::render('stock/count', [
            'count' => [
                'id' => (int) $document->id, 'number' => $document->number, 'status' => $document->status, 'date' => $document->business_date,
                'createdAt' => $document->created_at, 'postedAt' => $document->posted_at, 'cancelledAt' => $document->cancelled_at,
                'user' => $document->user, 'poster' => $document->poster, 'category' => $document->category, 'categoryId' => $document->scope_category_id === null ? null : (int) $document->scope_category_id,
                'reviewed' => $reviewed,
            ],
            'lines' => $lines->map(function ($l) use ($draft, $reveal) {
                // BR-16: the difference against the system quantity at count; a draft shows its effect on today's balance.
                $delta = $l->delta_qty_milli !== null ? (int) $l->delta_qty_milli : (int) $l->counted_qty_milli - (int) $l->system_qty_milli;

                return [
                    'id' => (int) $l->id, 'productId' => (int) $l->product_id, 'code' => $l->code, 'name' => $l->name, 'photo' => $l->photo_sha256,
                    'unit' => $l->unit, 'allowsDecimal' => (bool) $l->allows_decimal, 'countedMilli' => (int) $l->counted_qty_milli,
                    'systemMilli' => $reveal ? (int) $l->system_qty_milli : null, 'deltaMilli' => $reveal ? $delta : null, 'version' => (int) $l->version,
                    'countedAt' => $l->counted_at, 'counter' => $l->counter, 'recounted' => $draft && (bool) $l->recounted,
                    'currentMilli' => $draft && $reveal ? (int) $l->current_milli : null,
                    'afterMilli' => $draft && $reveal ? (int) $l->current_milli + $delta : null,
                ];
            })->all(),
            'focusProduct' => $request->integer('product') ?: null,
            // COUNT-REGISTER (CAP-11): the lists of the quick registration dialog, for those who may register.
            'qreg' => $draft && Permissions::has($request->user(), 'products.manage') ? QuickRegistration::options() : null,
            'can' => ['edit' => $draft, 'post' => $mayPost, 'cancel' => $draft],
        ]);
    }

    /** COUNT-REVIEW: opens the review stage; the page then carries the differences. */
    public function review(Request $request, OutletContext $context, int $count): JsonResponse
    {
        $outlet = $context->current();
        abort_if($outlet === null, 404);
        $input = $request->validate(['client_uuid' => ['required', 'uuid']]);
        $result = StockCount::review($request->user(), $outlet, $count, $input['client_uuid']);

        return response()->json($result->response + ['replayed' => $result->replayed]);
    }

    public function post(Request $request, OutletContext $context, int $count): JsonResponse
    {
        $outlet = $context->current();
        abort_if($outlet === null, 404);
        $input = $request->validate(['client_uuid' => ['required', 'uuid']]);
        $result = StockCount::post($request->user(), $outlet, $count, $input['client_uuid']);

        return response()->json($result->response + ['replayed' => $result->replayed]);
    }

    public function cancel(Request $request, OutletContext $context, int $count): JsonResponse
    {
        $outlet = $context->current();
        abort_if($outlet === null, 404);
        $input = $request->validate(['client_uuid' => ['required', 'uuid']]);
        $result = StockCount::cancel($request->user(), $outlet, $count, $input['client_uuid']);

        return response()->json($result->response + ['replayed' => $result->replayed]);
    }
}
