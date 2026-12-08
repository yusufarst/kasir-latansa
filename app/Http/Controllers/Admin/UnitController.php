<?php

namespace App\Http\Controllers\Admin;

use App\Models\Unit;
use App\Support\Audit;
use App\Support\Catalog\CatalogVersion;
use App\Support\Commit;
use App\Support\CommitResult;
use App\Support\OptimisticLock;
use App\Support\Tx;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * SCR-ADMIN-UNITS (UNIT-ADD, UNIT-EDIT): add and rename units. Whether a unit allows decimals decides how
 * stock quantities of its products read, so it is fixed once any product uses the unit. Units are never
 * deleted or deactivated.
 */
class UnitController
{
    public function index(): Response
    {
        $uses = DB::table('products')->groupBy('unit_id')->selectRaw('unit_id, count(*) AS n')->pluck('n', 'unit_id');

        return Inertia::render('admin/units', [
            'units' => Unit::query()->orderBy('id')->get()
                ->map(fn (Unit $u) => [
                    'id' => $u->id,
                    'code' => $u->code,
                    'name' => $u->name,
                    'allowsDecimal' => $u->allows_decimal,
                    'products' => (int) ($uses[$u->id] ?? 0),
                    'version' => $u->version,
                ])->all(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->trim($request);
        $user = $request->user();
        $data = $request->validate($this->rules() + ['client_uuid' => ['required', 'uuid']], $this->messages());
        $decimal = $request->boolean('allows_decimal');

        $result = self::uniqueCode(fn () => Commit::run($user, 'admin.units.store', $data['client_uuid'], ['code' => $data['code'], 'name' => $data['name'], 'allows_decimal' => $decimal], function () use ($data, $decimal, $user): CommitResult {
            // Checked after the key claim, so a resubmission after a lost response replays (docs/03 §6).
            $this->ensureUniqueCode($data['code'], null);
            $unit = Unit::query()->create(['code' => $data['code'], 'name' => $data['name'], 'allows_decimal' => $decimal, 'updated_by' => $user->id]);
            Audit::record('unit.created', $unit, ['code' => $unit->code, 'name' => $unit->name, 'allows_decimal' => $decimal], $unit->code);

            return new CommitResult(['unit_id' => $unit->id], 'unit', $unit->id);
        }));

        Inertia::flash('toast', ['type' => $result->replayed ? 'info' : 'success', 'message' => $result->replayed ? 'Satuan ini sudah tersimpan sebelumnya.' : 'Satuan ditambahkan.']);

        return back();
    }

    public function update(Request $request, Unit $unit): RedirectResponse
    {
        $this->trim($request);
        $data = $request->validate($this->rules() + ['version' => ['required', 'integer', 'min:1']], $this->messages());
        $decimal = $request->boolean('allows_decimal');

        self::uniqueCode(fn () => Tx::run(function () use ($unit, $data, $decimal, $request): void {
            // Flipping the flag locks the row FOR UPDATE, which waits for product inserts (their foreign key
            // takes KEY SHARE), so "no product uses it" cannot change between the count and the commit.
            if ($decimal !== (bool) Unit::query()->whereKey($unit->id)->value('allows_decimal')) {
                Unit::query()->whereKey($unit->id)->lock('for update')->firstOrFail();
            }
            $locked = OptimisticLock::check($unit, (int) $data['version']);
            if ($decimal !== $locked->allows_decimal) {
                $using = DB::table('products')->where('unit_id', $locked->id)->count();
                if ($using > 0) {
                    throw ValidationException::withMessages(['allows_decimal' => "Satuan ini dipakai {$using} produk, jadi pilihan desimalnya tidak bisa diubah."]);
                }
            }
            $this->ensureUniqueCode($data['code'], $locked->id);
            $next = ['code' => $data['code'], 'name' => $data['name'], 'allows_decimal' => $decimal];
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
            Audit::record('unit.updated', $locked, $changes, $locked->code);
            if (isset($changes['code'])) {
                CatalogVersion::bump(); // the catalog the screens preload carries the unit code
            }
        }));
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Satuan disimpan.']);

        return back();
    }

    private function trim(Request $request): void
    {
        $request->merge(['code' => trim((string) $request->input('code')), 'name' => trim((string) $request->input('name'))]);
    }

    /** @return array<string, list<string>> */
    private function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:10', 'regex:/^\S+$/u'],
            'name' => ['required', 'string', 'max:30'],
            'allows_decimal' => ['boolean'],
        ];
    }

    /**
     * Two saves of one code with different keys race past the validation rule; the unique index decides.
     *
     * @template T
     *
     * @param  \Closure(): T  $save
     * @return T
     */
    private static function uniqueCode(\Closure $save): mixed
    {
        try {
            return $save();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['code' => 'Kode satuan sudah dipakai.']);
        }
    }

    private function ensureUniqueCode(string $code, ?int $ignore): void
    {
        if (Unit::query()->whereRaw('lower(code) = lower(?)', [$code])->when($ignore, fn ($q) => $q->whereKeyNot($ignore))->exists()) {
            throw ValidationException::withMessages(['code' => 'Kode satuan sudah dipakai.']);
        }
    }

    /** @return array<string, string> */
    private function messages(): array
    {
        return [
            'code.required' => 'Kode satuan wajib diisi.',
            'code.max' => 'Kode satuan maksimal 10 karakter.',
            'code.regex' => 'Kode satuan tanpa spasi.',
            'name.required' => 'Nama satuan wajib diisi.',
            'name.max' => 'Nama satuan maksimal 30 karakter.',
        ];
    }
}
