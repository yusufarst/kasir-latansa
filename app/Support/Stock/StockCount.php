<?php

namespace App\Support\Stock;

use App\Models\Outlet;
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
 */
final class StockCount
{
    public const MAX_QTY_MILLI = 99_999_000;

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
            self::draft($outlet, $documentId, 'FOR SHARE');
            $product = DB::table('products as p')->join('units as u', 'u.id', '=', 'p.unit_id')->where('p.id', $payload['product_id'])->first(['p.id', 'p.track_stock', 'u.allows_decimal']);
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
            $system = (int) (DB::table('stock_balances')->where('outlet_id', $outlet->id)->where('product_id', $product->id)->value('qty_milli') ?? 0);
            $values = ['counted_qty_milli' => $qty, 'system_qty_milli' => $system, 'counted_by' => $user->id, 'counted_at' => now(), 'updated_at' => now()];

            $line = DB::selectOne('SELECT id, version, counted_by FROM stock_count_lines WHERE stock_document_id = ? AND product_id = ? FOR UPDATE', [$documentId, $product->id]);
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
                DB::table('stock_count_lines')->where('id', $id)->update($values + ['version' => $version]);
            }

            return new CommitResult([
                'line_id' => $id, 'product_id' => (int) $product->id, 'counted_qty_milli' => $qty, 'system_qty_milli' => $system, 'version' => $version,
            ], 'stock_count_line', $id);
        }, $outlet->id);
    }

    /** C-07: deletes a line of a draft (undo saves it again). */
    public static function remove(User $user, Outlet $outlet, int $documentId, int $lineId, string $clientUuid): CommitResult
    {
        return Commit::run($user, 'stock.counts.lines.destroy', $clientUuid, ['document_id' => $documentId, 'line_id' => $lineId], function () use ($outlet, $documentId, $lineId): CommitResult {
            self::draft($outlet, $documentId, 'FOR SHARE');
            $deleted = DB::table('stock_count_lines')->where('id', $lineId)->where('stock_document_id', $documentId)->delete();

            return new CommitResult(['line_id' => $lineId, 'deleted' => $deleted === 1], 'stock_count_line', $lineId);
        }, $outlet->id);
    }

    /** C-08 */
    public static function post(User $user, Outlet $outlet, int $documentId, string $clientUuid): CommitResult
    {
        return Commit::run($user, 'stock.counts.post', $clientUuid, ['document_id' => $documentId], function () use ($user, $outlet, $documentId): CommitResult {
            // (a) the document
            $document = self::draft($outlet, $documentId, 'FOR UPDATE');
            $lines = DB::table('stock_count_lines as l')->join('products as p', 'p.id', '=', 'l.product_id')->join('units as u', 'u.id', '=', 'p.unit_id')
                ->where('l.stock_document_id', $documentId)->orderBy('l.product_id')
                ->get(['l.id', 'l.product_id', 'l.counted_qty_milli', 'l.system_qty_milli', 'p.name', 'p.track_stock', 'u.code as unit_code']);
            if ($lines->isEmpty()) {
                throw ValidationException::withMessages(['lines' => 'Belum ada barang yang dihitung.']);
            }
            $untracked = $lines->firstWhere('track_stock', false);
            if ($untracked !== null) {
                throw ValidationException::withMessages(['lines' => "Stok {$untracked->name} tidak dicatat lagi. Hapus barisnya."]);
            }

            // (c) balances of the counted products, ascending
            $balances = StockLedger::lock($outlet->id, $lines->pluck('product_id')->map(fn ($id) => (int) $id)->all());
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
                $value = 0;
                if ($delta < 0) {
                    $value = -Valuation::removal($balance->qty_milli, $balance->value, $balance->last_cost_value, $balance->last_cost_qty_milli, -$delta)[0];
                } elseif ($delta > 0) {
                    $value = Valuation::receiving($balance->qty_milli, $balance->value, $balance->last_cost_value, $balance->last_cost_qty_milli, $delta, $delta, null)[0];
                }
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
