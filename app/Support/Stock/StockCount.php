<?php

namespace App\Support\Stock;

use App\Models\Outlet;
use App\Models\StockDocument;
use App\Models\User;
use App\Support\ApiError;
use App\Support\Audit;
use App\Support\BusinessTime;
use App\Support\Commit;
use App\Support\CommitResult;
use App\Support\Numbering;
use App\Support\Qty;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Stock counts, commits C-06…C-09 (docs/03 §5, BR-14, BR-15, BR-16). A count reserves its SO number
 * at start; each upsert snapshots the current balance as the system quantity (read without a lock:
 * the delta is applied to the balance at posting, so sales during counting stay correct); posting
 * locks the document, then the balances of its lines in ascending product_id, and applies
 * `delta = counted − system-at-count` with BR-15 values. Uncounted products are never changed.
 *
 * The count is blind (BR-16): no reply of the counting step carries a system quantity. A holder of
 * stock.count_post opens the review stage with review(); its audit entry is the mark of that stage, so
 * a count can be posted, and its differences read, only after it. Later changes of lines are audited.
 */
final class StockCount
{
    public const MAX_QTY_MILLI = 99_999_000;

    /** The audit event that marks the review stage of a count. */
    public const REVIEWED = 'stock_count.reviewed';

    /** A line added, counted again or removed after the review. */
    public const CHANGED = 'stock_count.line_changed';

    /** C-06 */
    public static function start(User $user, Outlet $outlet, string $clientUuid, ?int $scopeCategoryId): CommitResult
    {
        $payload = ['outlet_id' => $outlet->id, 'scope_category_id' => $scopeCategoryId];

        return Commit::run($user, 'stock.counts.store', $clientUuid, $payload, function () use ($user, $outlet, $scopeCategoryId): CommitResult {
            $businessDate = BusinessTime::date();
            $number = Numbering::next($outlet->id, $outlet->code, 'SO', $businessDate);
            $id = DB::table('stock_documents')->insertGetId([
                'outlet_id' => $outlet->id, 'type' => 'SO', 'number' => $number, 'business_date' => $businessDate,
                'status' => 'DRAFT', 'source' => 'manual', 'scope_category_id' => $scopeCategoryId,
                'created_by' => $user->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            Audit::record('stock_count.started', null, ['number' => $number], $number, $outlet->id, $user);

            return new CommitResult(['document_id' => $id, 'number' => $number], 'stock_document', $id);
        }, $outlet->id);
    }

    /**
     * C-07: saves the counted quantity of one product with the balance as its system quantity. The
     * client sends the line version it loaded (none for a new line); a line changed meanwhile by
     * someone else refuses with STALE_VERSION and nothing is written.
     */
    public static function upsert(User $user, Outlet $outlet, int $documentId, array $input): CommitResult
    {
        $payload = ['document_id' => $documentId, 'product_id' => (int) $input['product_id'], 'counted_qty_milli' => (int) $input['counted_qty_milli'], 'version' => isset($input['version']) ? (int) $input['version'] : null];

        return Commit::run($user, 'stock.counts.lines.upsert', $input['client_uuid'], $payload, function () use ($user, $outlet, $documentId, $payload): CommitResult {
            $document = self::draft($outlet, $documentId, 'FOR SHARE');
            $product = DB::table('products as p')->join('units as u', 'u.id', '=', 'p.unit_id')->where('p.id', $payload['product_id'])->first(['p.id', 'p.code', 'p.track_stock', 'u.allows_decimal']);
            if ($product === null) {
                throw ValidationException::withMessages(['product_id' => 'Produk tidak ditemukan.']);
            }
            if (! $product->track_stock) {
                throw ValidationException::withMessages(['product_id' => 'Stok produk ini tidak dicatat.']);
            }
            $qty = $payload['counted_qty_milli'];
            if ($qty < 0 || $qty > self::MAX_QTY_MILLI || (! $product->allows_decimal && ! Qty::isWhole($qty))) {
                throw ValidationException::withMessages(['counted_qty_milli' => 'Jumlah tidak valid.']);
            }
            // KASIR-DEF-006: FOR SHARE on the balance waits for a posting that holds it, so the system quantity and the
            // basis (the latest movement it includes) are read together, after every movement that committed first.
            $balance = DB::selectOne('SELECT qty_milli FROM stock_balances WHERE outlet_id = ? AND product_id = ? FOR SHARE', [$outlet->id, $product->id]);
            $system = (int) ($balance->qty_milli ?? 0);
            $basis = (int) (DB::table('stock_movements')->where('outlet_id', $outlet->id)->where('product_id', $product->id)->max('id') ?? 0);
            $values = ['counted_qty_milli' => $qty, 'system_qty_milli' => $system, 'basis_movement_id' => $basis, 'counted_by' => $user->id, 'counted_at' => now(), 'updated_at' => now()];

            $line = DB::selectOne('SELECT id, version, counted_by, counted_qty_milli, system_qty_milli, basis_movement_id, counted_at FROM stock_count_lines WHERE stock_document_id = ? AND product_id = ? FOR UPDATE', [$documentId, $product->id]);
            if ($line === null) {
                // A concurrent first save of the same product waits on the unique index and then loses.
                $id = DB::table('stock_count_lines')->insertOrIgnore(['stock_document_id' => $documentId, 'product_id' => $product->id, 'version' => 1, 'created_at' => now()] + $values) === 0
                    ? null
                    : (int) DB::table('stock_count_lines')->where('stock_document_id', $documentId)->where('product_id', $product->id)->value('id');
                if ($id === null) {
                    self::stale($documentId, $product->id);
                }
                $version = 1;
            } else {
                if ($payload['version'] !== (int) $line->version) {
                    self::stale($documentId, $product->id);
                }
                $id = (int) $line->id;
                $version = (int) $line->version + 1;
                if ((int) $line->counted_qty_milli === $qty && ! self::recounted($outlet->id, $product->id, $line)) {
                    // The same quantity saved again is the same physical count: its snapshot stays, so the sales and
                    // receipts since then still apply on top of it when the count is posted.
                    $values = ['updated_at' => now()];
                }
                DB::table('stock_count_lines')->where('id', $id)->update($values + ['version' => $version]);
            }
            if (isset($values['counted_qty_milli'])) {
                self::auditChange($document, $product->code, $line === null ? null : (int) $line->counted_qty_milli, $qty, $outlet, $user);
            }

            // BR-16: the reply never carries the system quantity; the review stage shows it.
            return new CommitResult([
                'line_id' => $id, 'product_id' => (int) $product->id, 'counted_qty_milli' => $qty, 'version' => $version,
            ], 'stock_count_line', $id);
        }, $outlet->id);
    }

    /** C-07: deletes a line of a draft (undo saves it again). */
    public static function remove(User $user, Outlet $outlet, int $documentId, int $lineId, string $clientUuid): CommitResult
    {
        return Commit::run($user, 'stock.counts.lines.destroy', $clientUuid, ['document_id' => $documentId, 'line_id' => $lineId], function () use ($user, $outlet, $documentId, $lineId): CommitResult {
            $document = self::draft($outlet, $documentId, 'FOR SHARE');
            $line = DB::selectOne('SELECT l.counted_qty_milli, p.code FROM stock_count_lines l JOIN products p ON p.id = l.product_id WHERE l.id = ? AND l.stock_document_id = ? FOR UPDATE OF l', [$lineId, $documentId]);
            $deleted = $line === null ? 0 : DB::table('stock_count_lines')->where('id', $lineId)->delete();
            if ($deleted === 1) {
                self::auditChange($document, $line->code, (int) $line->counted_qty_milli, null, $outlet, $user);
            }

            return new CommitResult(['line_id' => $lineId, 'deleted' => $deleted === 1], 'stock_count_line', $lineId);
        }, $outlet->id);
    }

    /**
     * Opens the review stage (COUNT-REVIEW): from here the sheet carries the system quantities for holders of
     * stock.count_post, and the count can be posted. The mark is written once; a repeated review changes nothing.
     */
    public static function review(User $user, Outlet $outlet, int $documentId, string $clientUuid): CommitResult
    {
        return Commit::run($user, 'stock.counts.review', $clientUuid, ['document_id' => $documentId], function () use ($user, $outlet, $documentId): CommitResult {
            $document = self::draft($outlet, $documentId, 'FOR UPDATE');
            $lines = DB::table('stock_count_lines')->where('stock_document_id', $documentId)->count();
            if ($lines === 0) {
                throw ValidationException::withMessages(['lines' => 'Belum ada barang yang dihitung.']);
            }
            if (! self::reviewed($documentId)) {
                Audit::record(self::REVIEWED, StockDocument::query()->findOrFail($documentId), ['number' => $document->number, 'lines' => $lines], $document->number, $outlet->id, $user);
            }

            return new CommitResult(['document_id' => $documentId, 'number' => $document->number], 'stock_document', $documentId);
        }, $outlet->id);
    }

    /** Whether the review stage of the count is open: its audit entry exists (append-only, INV-10). */
    public static function reviewed(int $documentId): bool
    {
        return DB::table('audit_logs')->where('subject_type', 'stock_document')->where('subject_id', $documentId)->where('event', self::REVIEWED)->exists();
    }

    /** After the review a quantity may still change, but never unseen: old and new counted quantity go to the audit log. */
    private static function auditChange(object $document, string $product, ?int $from, ?int $to, Outlet $outlet, User $user): void
    {
        if (self::reviewed((int) $document->id)) {
            Audit::record(self::CHANGED, StockDocument::query()->findOrFail($document->id), [
                'number' => $document->number, 'product' => $product, 'from_qty_milli' => $from, 'to_qty_milli' => $to,
            ], $document->number, $outlet->id, $user);
        }
    }

    /** C-08 */
    public static function post(User $user, Outlet $outlet, int $documentId, string $clientUuid): CommitResult
    {
        return Commit::run($user, 'stock.counts.post', $clientUuid, ['document_id' => $documentId], function () use ($user, $outlet, $documentId): CommitResult {
            // (a) the document
            $document = self::draft($outlet, $documentId, 'FOR UPDATE');
            $lines = DB::table('stock_count_lines as l')->join('products as p', 'p.id', '=', 'l.product_id')->join('units as u', 'u.id', '=', 'p.unit_id')
                ->where('l.stock_document_id', $documentId)->orderBy('l.product_id')
                ->get(['l.id', 'l.product_id', 'l.counted_qty_milli', 'l.system_qty_milli', 'l.basis_movement_id', 'l.counted_at', 'p.name', 'p.track_stock', 'u.code as unit_code']);
            if ($lines->isEmpty()) {
                throw ValidationException::withMessages(['lines' => 'Belum ada barang yang dihitung.']);
            }
            if (! self::reviewed($documentId)) {
                throw ValidationException::withMessages(['lines' => 'Tinjau selisih dulu sebelum memposting.']);
            }
            $untracked = $lines->firstWhere('track_stock', false);
            if ($untracked !== null) {
                throw ValidationException::withMessages(['lines' => "Stok {$untracked->name} tidak dicatat lagi. Hapus barisnya."]);
            }

            // (c) balances of the counted products, ascending
            $balances = StockLedger::lock($outlet->id, $lines->pluck('product_id')->map(fn ($id) => (int) $id)->all());
            // KASIR-DEF-006: a product counted again by another document after this line was saved would get the
            // same difference twice. The balances are locked, so every such count has committed by now.
            $recounted = $lines->first(fn ($l) => self::recounted($outlet->id, (int) $l->product_id, $l));
            if ($recounted !== null) {
                throw ValidationException::withMessages(['lines' => "Stok {$recounted->name} sudah dihitung ulang oleh dokumen lain setelah baris ini disimpan. Simpan ulang jumlahnya, lalu posting lagi."]);
            }
            $deltas = $lines->mapWithKeys(fn ($l) => [$l->id => (int) $l->counted_qty_milli - (int) $l->system_qty_milli]);
            if (! DB::table('outlets')->where('id', $outlet->id)->value('allow_negative_stock')) {
                $short = $lines->filter(fn ($l) => $balances[(int) $l->product_id]->qty_milli + $deltas[$l->id] < 0)->values();
                if ($short->isNotEmpty()) {
                    $first = $short->first();
                    throw new ApiError('INSUFFICIENT_STOCK', ['produk' => $first->name, 'jumlah' => Qty::format(max(0, $balances[(int) $first->product_id]->qty_milli)).' '.$first->unit_code],
                        ['lines' => $short->map(fn ($l) => ['product_id' => (int) $l->product_id, 'produk' => $l->name, 'available_milli' => max(0, $balances[(int) $l->product_id]->qty_milli)])->all()]);
                }
            }

            $businessDate = BusinessTime::date();
            $adjusted = 0;
            foreach ($lines as $line) {
                $delta = $deltas[$line->id];
                $balance = $balances[(int) $line->product_id];
                $value = CountPosting::valueDelta($balance, $delta); // one valuation rule for every count (BR-15, BR-16)
                if ($delta !== 0) {
                    StockLedger::move($outlet->id, (int) $line->product_id, $balance, $delta, $value, [
                        'type' => 'COUNT', 'source_type' => 'stock_count_line', 'source_id' => (int) $line->id,
                        'document_number' => $document->number, 'user_id' => $user->id, 'business_date' => $businessDate,
                    ]);
                    $adjusted++;
                }
                DB::table('stock_count_lines')->where('id', $line->id)->update(['delta_qty_milli' => $delta, 'value_delta' => $value]);
            }
            DB::table('stock_documents')->where('id', $documentId)->update(['status' => 'POSTED', 'posted_by' => $user->id, 'posted_at' => now(), 'updated_at' => now()]);
            Audit::record('stock_count.posted', null, ['number' => $document->number, 'lines' => $lines->count(), 'adjusted' => $adjusted], $document->number, $outlet->id, $user);

            return new CommitResult(['document_id' => $documentId, 'number' => $document->number, 'adjusted' => $adjusted], 'stock_document', $documentId);
        }, $outlet->id);
    }

    /** C-09 */
    public static function cancel(User $user, Outlet $outlet, int $documentId, string $clientUuid): CommitResult
    {
        return Commit::run($user, 'stock.counts.cancel', $clientUuid, ['document_id' => $documentId], function () use ($user, $outlet, $documentId): CommitResult {
            $document = self::draft($outlet, $documentId, 'FOR UPDATE');
            DB::table('stock_documents')->where('id', $documentId)->update(['status' => 'CANCELLED', 'cancelled_by' => $user->id, 'cancelled_at' => now(), 'updated_at' => now()]);
            Audit::record('stock_count.cancelled', null, ['number' => $document->number], $document->number, $outlet->id, $user);

            return new CommitResult(['document_id' => $documentId, 'number' => $document->number, 'status' => 'CANCELLED'], 'stock_document', $documentId);
        }, $outlet->id);
    }

    /**
     * Whether the product got a COUNT movement (another count, a one-line correction or an opening count) after the
     * line's snapshot: after its basis movement, or for a line saved before the basis existed, after its counted_at.
     */
    private static function recounted(int $outletId, int $productId, object $line): bool
    {
        $q = DB::table('stock_movements')->where('outlet_id', $outletId)->where('product_id', $productId)->where('type', 'COUNT');

        return ($line->basis_movement_id === null ? $q->where('created_at', '>', $line->counted_at) : $q->where('id', '>', (int) $line->basis_movement_id))->exists();
    }

    /**
     * The same test as recounted() as an SQL expression over `stock_count_lines AS l`: the count sheet shows it
     * so the counter knows which lines to count again.
     */
    public const RECOUNTED_SQL = "EXISTS (SELECT 1 FROM stock_movements m JOIN stock_documents d0 ON d0.id = l.stock_document_id
        WHERE m.outlet_id = d0.outlet_id AND m.product_id = l.product_id AND m.type = 'COUNT'
        AND (CASE WHEN l.basis_movement_id IS NULL THEN m.created_at > l.counted_at ELSE m.id > l.basis_movement_id END))";

    /** The count document of this outlet, locked in `$mode`, which must still be a DRAFT. */
    private static function draft(Outlet $outlet, int $documentId, string $mode): object
    {
        $document = DB::selectOne("SELECT id, number, status FROM stock_documents WHERE id = ? AND outlet_id = ? AND type = 'SO' $mode", [$documentId, $outlet->id]);
        if ($document === null) {
            throw new ApiError('NOT_FOUND');
        }
        if ($document->status !== 'DRAFT') {
            throw new ApiError('DOCUMENT_STATE', ['status' => $document->status === 'POSTED' ? 'diposting' : 'dibatalkan']);
        }

        return $document;
    }

    private static function stale(int $documentId, int $productId): never
    {
        $name = DB::table('stock_count_lines as l')->join('users as u', 'u.id', '=', 'l.counted_by')
            ->where('l.stock_document_id', $documentId)->where('l.product_id', $productId)->value('u.name');

        throw new ApiError('STALE_VERSION', ['nama' => $name ?? 'pengguna lain']);
    }
}
