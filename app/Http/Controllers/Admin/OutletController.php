<?php

namespace App\Http\Controllers\Admin;

use App\Support\Audit;
use App\Support\OptimisticLock;
use App\Support\OutletContext;
use App\Support\Tx;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * SCR-ADMIN-OUTLET (OUT-SAVE, OUT-TEST-RECEIPT): the active outlet's data, receipt text and negative-stock
 * policy (D-06). The outlet code is part of every document number (BR-22), so it is never accepted here.
 */
class OutletController
{
    public function edit(OutletContext $context): Response
    {
        $outlet = $context->current();
        abort_if($outlet === null, 404);

        return Inertia::render('admin/outlet', [
            'outlet' => [
                'code' => $outlet->code,
                'name' => $outlet->name,
                'address' => $outlet->address ?? '',
                'phone' => $outlet->phone ?? '',
                'receiptHeader' => $outlet->receipt_header ?? '',
                'receiptFooter' => $outlet->receipt_footer ?? '',
                'allowNegativeStock' => $outlet->allow_negative_stock,
                'version' => $outlet->version,
            ],
        ]);
    }

    public function update(Request $request, OutletContext $context): RedirectResponse
    {
        $outlet = $context->current();
        abort_if($outlet === null, 404);

        foreach (['name', 'address', 'phone', 'receipt_header', 'receipt_footer'] as $field) {
            if ($request->has($field)) {
                $request->merge([$field => trim((string) $request->input($field))]);
            }
        }
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'address' => ['nullable', 'string', 'max:200'],
            'phone' => ['nullable', 'string', 'max:30'],
            'receipt_header' => ['nullable', 'string', 'max:200'],
            'receipt_footer' => ['nullable', 'string', 'max:200'],
            'allow_negative_stock' => ['required', 'boolean'],
            'version' => ['required', 'integer', 'min:1'],
        ], [
            'name.required' => 'Nama outlet wajib diisi.',
            'name.max' => 'Nama outlet maksimal 80 karakter.',
            'address.max' => 'Alamat maksimal 200 karakter.',
            'phone.max' => 'Telepon maksimal 30 karakter.',
            'receipt_header.max' => 'Teks atas struk maksimal 200 karakter.',
            'receipt_footer.max' => 'Teks bawah struk maksimal 200 karakter.',
            'allow_negative_stock.required' => 'Pilih kebijakan stok minus.',
        ]);

        $next = [
            'name' => $data['name'],
            'address' => ($data['address'] ?? '') === '' ? null : $data['address'],
            'phone' => ($data['phone'] ?? '') === '' ? null : $data['phone'],
            'receipt_header' => ($data['receipt_header'] ?? '') === '' ? null : $data['receipt_header'],
            'receipt_footer' => ($data['receipt_footer'] ?? '') === '' ? null : $data['receipt_footer'],
            'allow_negative_stock' => (bool) $data['allow_negative_stock'],
        ];

        Tx::run(function () use ($outlet, $data, $next, $request): void {
            $locked = OptimisticLock::check($outlet, (int) $data['version']);
            $changes = [];
            foreach ($next as $field => $value) {
                if ($locked->getAttribute($field) !== $value) {
                    $changes[$field] = [$locked->getAttribute($field), $value];
                }
            }
            if ($changes === []) {
                return; // nothing to write: no version bump and no audit entry
            }
            $locked->forceFill($next + ['updated_by' => $request->user()->id])->save();
            Audit::record('outlet.updated', $locked, $changes, $locked->code, $locked->id);
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Pengaturan disimpan.']);

        return back();
    }
}
