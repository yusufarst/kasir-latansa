<?php

namespace App\Http\Controllers\Catalog;

use App\Models\Category;
use App\Support\Audit;
use App\Support\Catalog\CatalogVersion;
use App\Support\Commit;
use App\Support\CommitResult;
use App\Support\OptimisticLock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** SCR-CATEGORIES (CAT-*, PF-CATEGORY-NEW): add, rename and deactivate; names unique case-insensitively. */
class CategoryController
{
    public function index(): Response
    {
        $counts = DB::table('products')->whereNotNull('category_id')->groupBy('category_id')->pluck(DB::raw('count(*)'), 'category_id');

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
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60', $this->unique(null)],
            'client_uuid' => ['required', 'uuid'],
        ], $this->messages());
        $user = $request->user();

        $result = Commit::run($user, 'categories.store', $data['client_uuid'], ['name' => $data['name']], function () use ($data, $user): CommitResult {
            $category = Category::query()->create(['name' => $data['name'], 'updated_by' => $user->id]);
            Audit::record('category.created', $category, ['name' => $category->name], $category->name);
            CatalogVersion::bump();

            return new CommitResult(['category_id' => $category->id, 'name' => $category->name], 'category', $category->id);
        });

        Inertia::flash('toast', ['type' => $result->replayed ? 'info' : 'success', 'message' => $result->replayed ? 'Kategori ini sudah tersimpan sebelumnya.' : 'Kategori ditambahkan.']);
        Inertia::flash('createdCategory', ['id' => $result->resultId, 'name' => $data['name']]);

        return back();
    }

    public function update(Request $request, Category $category): RedirectResponse
    {
        $request->merge(['name' => trim((string) $request->input('name'))]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60', $this->unique($category->id)],
            'version' => ['required', 'integer', 'min:1'],
        ], $this->messages());

        DB::transaction(function () use ($category, $data, $request): void {
            $locked = OptimisticLock::check($category, (int) $data['version']);
            $old = $locked->name;
            $locked->forceFill(['name' => $data['name'], 'updated_by' => $request->user()->id])->save();
            if ($old !== $locked->name) {
                Audit::record('category.updated', $locked, ['name' => [$old, $locked->name]], $locked->name);
            }
            CatalogVersion::bump();
        });
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Kategori disimpan.']);

        return back();
    }

    public function toggle(Request $request, Category $category): RedirectResponse
    {
        $active = DB::transaction(function () use ($category, $request): bool {
            $locked = Category::query()->whereKey($category->id)->lockForUpdate()->firstOrFail();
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

    private function unique(?int $ignore): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) use ($ignore): void {
            $taken = Category::query()->whereRaw('lower(name) = lower(?)', [(string) $value])->when($ignore, fn ($q) => $q->whereKeyNot($ignore))->exists();
            if ($taken) {
                $fail('Nama kategori sudah dipakai.');
            }
        };
    }

    /** @return array<string, string> */
    private function messages(): array
    {
        return ['name.required' => 'Nama kategori wajib diisi.', 'name.max' => 'Nama kategori maksimal 60 karakter.'];
    }
}
