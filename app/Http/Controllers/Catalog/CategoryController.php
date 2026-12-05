<?php

namespace App\Http\Controllers\Catalog;

use App\Models\Category;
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

/** SCR-CATEGORIES (CAT-*, PF-CATEGORY-NEW): add, rename and deactivate; names unique case-insensitively. */
class CategoryController
{
    public function index(): Response
    {
        $counts = DB::table('products')->whereNotNull('category_id')->groupBy('category_id')->selectRaw('category_id, count(*) AS n')->pluck('n', 'category_id');

        return Inertia::render('categories/index', [
            'categories' => Category::query()->orderByDesc('is_active')->orderByRaw('lower(name)')->get()
                ->map(fn (Category $c) => [
                    'id' => $c->id,
                    'name' => $c->name,
                    'isActive' => $c->is_active,
                    'products' => (int) ($counts[$c->id] ?? 0),
                    'version' => $c->version,
                ])->all(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $request->merge(['name' => trim((string) $request->input('name'))]);
        $user = $request->user();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'client_uuid' => ['required', 'uuid'],
        ], $this->messages());

        $result = self::uniqueName(fn () => Commit::run($user, 'categories.store', $data['client_uuid'], ['name' => $data['name']], function () use ($data, $user): CommitResult {
            // Checked after the key claim, so a resubmission after a lost response replays instead
            // of failing as a taken name (docs/03 §6).
            $this->ensureUniqueName($data['name'], null);
            $category = Category::query()->create(['name' => $data['name'], 'updated_by' => $user->id]);
            Audit::record('category.created', $category, ['name' => $category->name], $category->name);
            CatalogVersion::bump();

            return new CommitResult(['category_id' => $category->id, 'name' => $category->name], 'category', $category->id);
        }));

        Inertia::flash('toast', ['type' => $result->replayed ? 'info' : 'success', 'message' => $result->replayed ? 'Kategori ini sudah tersimpan sebelumnya.' : 'Kategori ditambahkan.']);
        Inertia::flash('createdCategory', ['id' => $result->resultId, 'name' => $data['name']]);

        return back();
    }

    public function update(Request $request, Category $category): RedirectResponse
    {
        $request->merge(['name' => trim((string) $request->input('name'))]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'version' => ['required', 'integer', 'min:1'],
        ], $this->messages());

        self::uniqueName(fn () => Tx::run(function () use ($category, $data, $request): void {
            $locked = OptimisticLock::check($category, (int) $data['version']);
            $this->ensureUniqueName($data['name'], $locked->id);
            $old = $locked->name;
            $locked->forceFill(['name' => $data['name'], 'updated_by' => $request->user()->id])->save();
            if ($old !== $locked->name) {
                Audit::record('category.updated', $locked, ['name' => [$old, $locked->name]], $locked->name);
            }
            CatalogVersion::bump();
        }));
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Kategori disimpan.']);

        return back();
    }

    public function toggle(Request $request, Category $category): RedirectResponse
    {
        $active = Tx::run(function () use ($category, $request): bool {
            $locked = Category::query()->whereKey($category->id)->lock('for no key update')->firstOrFail();
            $locked->forceFill(['is_active' => ! $locked->is_active, 'updated_by' => $request->user()->id, 'version' => $locked->version + 1])->save();
            Audit::record($locked->is_active ? 'category.activated' : 'category.deactivated', $locked, [], $locked->name);
            CatalogVersion::bump();

            return $locked->is_active;
        });
        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $active ? "Kategori {$category->name} diaktifkan." : "Kategori {$category->name} dinonaktifkan. Produknya tetap memakai kategori ini.",
            'undo' => ['url' => route('categories.toggle', $category), 'action' => 'CAT-TOGGLE'],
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
            throw ValidationException::withMessages(['name' => 'Nama kategori sudah dipakai.']);
        }
    }

    private function ensureUniqueName(string $name, ?int $ignore): void
    {
        if (Category::query()->whereRaw('lower(name) = lower(?)', [$name])->when($ignore, fn ($q) => $q->whereKeyNot($ignore))->exists()) {
            throw ValidationException::withMessages(['name' => 'Nama kategori sudah dipakai.']);
        }
    }

    /** @return array<string, string> */
    private function messages(): array
    {
        return ['name.required' => 'Nama kategori wajib diisi.', 'name.max' => 'Nama kategori maksimal 60 karakter.'];
    }
}
