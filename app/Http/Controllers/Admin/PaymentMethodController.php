<?php

namespace App\Http\Controllers\Admin;

use App\Models\PaymentMethod;
use App\Support\Audit;
use App\Support\Commit;
use App\Support\CommitResult;
use App\Support\OptimisticLock;
use App\Support\Tx;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * SCR-ADMIN-PAY (PM-ADD, PM-EDIT, PM-TOGGLE): the one cash method is fixed (type cash, always active,
 * no reference number); every other method is non-cash and can be added, renamed, reordered and
 * deactivated. Deactivating hides a method from new sales; past payments keep their snapshot (BR-21).
 */
class PaymentMethodController
{
    public function index(): Response
    {
        return Inertia::render('admin/payment-methods', [
            'methods' => PaymentMethod::query()->orderBy('sort_order')->orderBy('id')->get()
                ->map(fn (PaymentMethod $m) => [
                    'id' => $m->id,
                    'name' => $m->name,
                    'isCash' => $m->kind === 'cash',
                    'requiresReference' => $m->requires_reference,
                    'sortOrder' => $m->sort_order,
                    'isActive' => $m->is_active,
                    'version' => $m->version,
                ])->all(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $request->merge(['name' => trim((string) $request->input('name'))]);
        $user = $request->user();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:40'],
            'requires_reference' => ['boolean'],
            'client_uuid' => ['required', 'uuid'],
        ], $this->messages());
        $reference = $request->boolean('requires_reference');

        $result = self::uniqueName(fn () => Commit::run($user, 'admin.payment-methods.store', $data['client_uuid'], ['name' => $data['name'], 'requires_reference' => $reference], function () use ($data, $reference, $user): CommitResult {
            // Checked after the key claim, so a resubmission after a lost response replays (docs/03 §6).
            $this->ensureUniqueName($data['name'], null);
            $method = PaymentMethod::query()->create([
                'name' => $data['name'],
                'kind' => 'noncash',
                'requires_reference' => $reference,
                'sort_order' => min(999, (int) PaymentMethod::query()->max('sort_order') + 1),
                'updated_by' => $user->id,
            ]);
            Audit::record('payment_method.created', $method, ['name' => $method->name, 'requires_reference' => $reference], $method->name);

            return new CommitResult(['payment_method_id' => $method->id], 'payment_method', $method->id);
        }));

        Inertia::flash('toast', ['type' => $result->replayed ? 'info' : 'success', 'message' => $result->replayed ? 'Metode ini sudah tersimpan sebelumnya.' : 'Metode pembayaran ditambahkan.']);

        return back();
    }

    public function update(Request $request, PaymentMethod $method): RedirectResponse
    {
        $request->merge(['name' => trim((string) $request->input('name'))]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:40'],
            'sort_order' => ['required', 'integer', 'min:0', 'max:999'],
            'requires_reference' => ['boolean'],
            'version' => ['required', 'integer', 'min:1'],
        ], $this->messages());
        $reference = $request->boolean('requires_reference');

        self::uniqueName(fn () => Tx::run(function () use ($method, $data, $reference, $request): void {
            $locked = OptimisticLock::check($method, (int) $data['version']);
            if ($locked->kind === 'cash' && $reference) {
                throw ValidationException::withMessages(['requires_reference' => 'Metode tunai tidak memakai nomor referensi.']);
            }
            $this->ensureUniqueName($data['name'], $locked->id);
            $next = ['name' => $data['name'], 'sort_order' => (int) $data['sort_order'], 'requires_reference' => $reference];
            $changes = [];
            foreach ($next as $field => $value) {
                if ($locked->getAttribute($field) !== $value) {
                    $changes[$field] = [$locked->getAttribute($field), $value];
                }
            }
            if ($changes === []) {
                return;
            }
            $locked->forceFill($next + ['updated_by' => $request->user()->id])->save();
            Audit::record('payment_method.updated', $locked, $changes, $locked->name);
        }));
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Metode pembayaran disimpan.']);

        return back();
    }

    public function toggle(Request $request, PaymentMethod $method): RedirectResponse
    {
        $locked = Tx::run(function () use ($method, $request): PaymentMethod {
            $locked = PaymentMethod::query()->whereKey($method->id)->lock('for no key update')->firstOrFail();
            if ($locked->kind === 'cash') {
                // The database refuses it too (payment_methods_cash_active_ck); this is the readable answer.
                throw ValidationException::withMessages(['form' => 'Metode tunai selalu aktif dan tidak bisa dinonaktifkan.']);
            }
            $locked->forceFill(['is_active' => ! $locked->is_active, 'updated_by' => $request->user()->id, 'version' => $locked->version + 1])->save();
            Audit::record('payment_method.toggled', $locked, ['is_active' => $locked->is_active], $locked->name);

            return $locked;
        });
        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $locked->is_active ? "{$locked->name} diaktifkan." : "{$locked->name} dinonaktifkan. Riwayat penjualan tidak berubah.",
            'undo' => ['url' => route('admin.payment-methods.toggle', $method), 'action' => 'PM-TOGGLE'],
        ]);

        return back();
    }

    /**
     * Two saves of one name with different keys race past the validation rule; the unique index
     * decides and the loser gets the same field error.
     *
     * @template T
     *
     * @param  \Closure(): T  $save
     * @return T
     */
    private static function uniqueName(\Closure $save): mixed
    {
        try {
            return $save();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => 'Nama metode sudah dipakai.']);
        }
    }

    private function ensureUniqueName(string $name, ?int $ignore): void
    {
        if (PaymentMethod::query()->whereRaw('lower(name) = lower(?)', [$name])->when($ignore, fn ($q) => $q->whereKeyNot($ignore))->exists()) {
            throw ValidationException::withMessages(['name' => 'Nama metode sudah dipakai.']);
        }
    }

    /** @return array<string, string> */
    private function messages(): array
    {
        return [
            'name.required' => 'Nama metode wajib diisi.',
            'name.max' => 'Nama metode maksimal 40 karakter.',
            'sort_order.required' => 'Isi urutan, misalnya 3.',
            'sort_order.integer' => 'Urutan harus berupa angka bulat.',
            'sort_order.min' => 'Urutan tidak boleh negatif.',
            'sort_order.max' => 'Urutan maksimal 999.',
        ];
    }
}
