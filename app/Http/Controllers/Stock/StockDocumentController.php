<?php

namespace App\Http\Controllers\Stock;

use App\Support\ApiError;
use App\Support\Approvals\Approvals;
use App\Support\OutletContext;
use App\Support\Permissions;
use App\Support\Stock\ReceiptCancel;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * stock.documents.index (SCR-DOCS) and stock.documents.show (SCR-DOC): posted and cancelled
 * TB/BK/SO documents of the active outlet, newest first. With costing on (R8), holders of reports.costing
 * see every cost and value, holders of stock.receive only the purchase prices entered on a receipt (TB):
 * a value worked out from the average cost is HPP. A document of another outlet is not found (R1).
 */
class StockDocumentController
{
    public const PER_PAGE = 25;

    private const TYPES = ['TB', 'BK', 'SO'];

    public function index(Request $request, OutletContext $outlet): Response|JsonResponse
    {
        $page = max(1, (int) $request->query('page', 1));
        $type = in_array($request->query('type'), self::TYPES, true) ? (string) $request->query('type') : null;
        [$from, $to] = $this->period($request);

        $query = DB::table('stock_documents as d')
            ->join('users as u', 'u.id', '=', 'd.created_by')
            ->where('d.outlet_id', $outlet->id())
            ->where('d.status', '<>', 'DRAFT')
            ->when($type, fn ($b, $t) => $b->where('d.type', $t))
            ->when($from, fn ($b, $f) => $b->where('d.business_date', '>=', $f))
            ->when($to, fn ($b, $t) => $b->where('d.business_date', '<=', $t));
        $total = (clone $query)->count();
        $rows = $query->orderByDesc('d.id')->forPage($page, self::PER_PAGE)
            ->get(['d.id', 'd.type', 'd.number', 'd.status', 'd.business_date', 'd.supplier_name', 'd.reason', 'd.posted_at', 'u.name as user',
                DB::raw('(SELECT count(*) FROM stock_document_lines l WHERE l.stock_document_id = d.id) + (SELECT count(*) FROM stock_count_lines c WHERE c.stock_document_id = d.id) AS lines')]);

        $start = ($page - 1) * self::PER_PAGE + 1;
        $list = [
            'from' => $start,
            'total' => $total,
            'data' => $rows->map(fn ($r) => [
                'id' => (int) $r->id,
                'type' => $r->type,
                'number' => $r->number,
                'status' => $r->status,
                'date' => $r->business_date,
                'supplier' => $r->supplier_name,
                'reason' => $r->reason,
                'lines' => (int) $r->lines,
                'user' => $r->user,
            ])->all(),
            'nextPage' => $start + $rows->count() - 1 < $total ? $page + 1 : null,
        ];

        if ($request->wantsJson()) {
            return response()->json($list);
        }

        return Inertia::render('stock/documents', [
            'documents' => $list,
            'filters' => ['type' => $type, 'from' => $from, 'to' => $to],
        ]);
    }

    public function show(Request $request, string $number, OutletContext $outlet): Response
    {
        $document = DB::table('stock_documents as d')
            ->join('users as u', 'u.id', '=', 'd.created_by')
            ->where('d.number', $number)->where('d.outlet_id', $outlet->id())->where('d.status', '<>', 'DRAFT')
            ->first(['d.*', 'u.name as user']);
        abort_if($document === null, 404);

        $user = $request->user();
        $costing = Permissions::flagOn('KASIR_COSTING');
        $showAll = $costing && Permissions::has($user, 'reports.costing');
        $showCost = $showAll || ($costing && $document->type === 'TB' && Permissions::has($user, 'stock.receive'));
        // KASIR-GAP-002: the receipt a BK cancels or returns goods of, and the BKs that refer to this receipt.
        $source = $document->source_document_id === null ? null : DB::table('stock_documents')->where('id', $document->source_document_id)->value('number');
        $related = $document->type !== 'TB' ? collect() : DB::table('stock_documents')->where('source_document_id', $document->id)->where('status', 'POSTED')
            ->orderBy('id')->get(['number', 'reason']);
        $receiptOpen = $document->type === 'TB' && $document->status === 'POSTED';
        $canCancelPerm = $receiptOpen && Permissions::allows($user, ReceiptCancel::ACTION.'|approval:'.ReceiptCancel::ACTION);
        $cancelDirect = $canCancelPerm && Permissions::has($user, ReceiptCancel::ACTION);
        $blockedProduct = $canCancelPerm ? ReceiptCancel::blockedProduct($outlet->id(), (int) $document->id) : null;
        $cancelReason = $blockedProduct !== null ? ApiError::message('RECEIPT_USED', ['produk' => $blockedProduct]) : null;
        $canCancel = $canCancelPerm && $cancelReason === null;
        $lines = DB::table('stock_document_lines as l')
            ->join('products as p', 'p.id', '=', 'l.product_id')
            ->join('units as u', 'u.id', '=', 'p.unit_id')
            ->where('l.stock_document_id', $document->id)->orderBy('l.line_no')
            ->get(['l.line_no', 'l.product_id', 'p.name', 'p.code', 'p.photo_sha256', 'u.code as unit', 'l.pack_name', 'l.factor_milli', 'l.entered_qty_milli', 'l.qty_milli', 'l.unit_cost', 'l.value', 'l.cost_missing']);
        // R8: a line without an entered price is valued at the average or last cost, which only reports.costing may see.
        $valued = fn (object $l): bool => $showAll || ($showCost && $l->unit_cost !== null);
        $priced = $lines->filter($valued);

        return Inertia::render('stock/document', [
            'document' => [
                'id' => (int) $document->id,
                'type' => $document->type,
                'number' => $document->number,
                'status' => $document->status,
                'date' => $document->business_date,
                'postedAt' => $document->posted_at,
                'supplier' => $document->supplier_name,
                'reference' => $document->reference_no,
                'reason' => $document->reason,
                'note' => $document->note,
                'user' => $document->user,
                'total' => $priced->isNotEmpty() ? (int) $priced->sum('value') : null,
                // Lines whose value the total leaves out because no purchase price was entered.
                'unpriced' => $showCost ? $lines->count() - $priced->count() : 0,
                'cancelledAt' => $document->cancelled_at,
                'source' => $source,
                'related' => $related->map(fn ($r) => ['number' => $r->number, 'reason' => $r->reason])->all(),
            ],
            'can' => [
                'cancel' => $canCancel,
                'cancelDirect' => $cancelDirect,
                'cancelReason' => $cancelReason,
                'supplierReturn' => $receiptOpen && Permissions::has($user, 'stock.issue'),
            ],
            'approvers' => $canCancel && ! $cancelDirect ? Approvals::approversFor(ReceiptCancel::ACTION, $outlet->current(), $user) : [],
            'lines' => $lines->map(fn ($l) => [
                'no' => (int) $l->line_no,
                'productId' => (int) $l->product_id,
                'name' => $l->name,
                'code' => $l->code,
                'photo' => $l->photo_sha256,
                'unit' => $l->unit,
                'pack' => $l->pack_name,
                'factorMilli' => (int) $l->factor_milli,
                'enteredMilli' => (int) $l->entered_qty_milli,
                'qtyMilli' => (int) $l->qty_milli,
                'unitCost' => $showCost && $l->unit_cost !== null ? (int) $l->unit_cost : null,
                'value' => $valued($l) ? (int) $l->value : null,
                'costMissing' => $showCost && $l->cost_missing,
            ])->all(),
            'showCost' => $showCost,
            // SO (VS8): counted lines with the difference applied at posting (BR-16); quantities only. A cancelled count was
            // never posted, so its system quantities stay hidden.
            'countLines' => $document->type !== 'SO' ? [] : DB::table('stock_count_lines as c')
                ->join('products as p', 'p.id', '=', 'c.product_id')->join('units as u', 'u.id', '=', 'p.unit_id')
                ->where('c.stock_document_id', $document->id)->orderBy('p.name')
                ->get(['c.product_id', 'p.name', 'p.code', 'p.photo_sha256', 'u.code as unit', 'c.system_qty_milli', 'c.counted_qty_milli', 'c.delta_qty_milli'])
                ->map(fn ($c) => [
                    'productId' => (int) $c->product_id, 'name' => $c->name, 'code' => $c->code, 'photo' => $c->photo_sha256, 'unit' => $c->unit,
                    'systemMilli' => $document->status === 'POSTED' ? (int) $c->system_qty_milli : null, 'countedMilli' => (int) $c->counted_qty_milli,
                    'deltaMilli' => $document->status !== 'POSTED' || $c->delta_qty_milli === null ? null : (int) $c->delta_qty_milli,
                ])->all(),
        ]);
    }

    /** DOCS-FILTER: an optional date range of at most 366 days (RC-02 beyond it). */
    private function period(Request $request): array
    {
        $parse = function (string $field) use ($request): ?string {
            $v = $request->query($field);
            if ($v === null || $v === '') {
                return null;
            }
            if (! is_string($v) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || ! checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4))) {
                throw ValidationException::withMessages([$field => 'Tanggal tidak valid.']);
            }

            return $v;
        };
        [$from, $to] = [$parse('from'), $parse('to')];
        if ($from && $to) {
            if ($from > $to) {
                throw ValidationException::withMessages(['to' => 'Tanggal akhir sebelum tanggal awal.']);
            }
            if (CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) > 365) {
                throw ValidationException::withMessages(['to' => 'Rentang tanggal paling lama 366 hari.']);
            }
        }

        return [$from, $to];
    }
}
