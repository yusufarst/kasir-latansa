<?php

namespace App\Support\Search;

use App\Models\Product;
use App\Models\User;
use App\Support\Permissions;
use Illuminate\Database\Eloquent\Builder;

/** Produk group of Pencarian Cepat (docs/04 §5.3): name, code or exact barcode; opens the product. */
final class ProductSearch implements SearchGroup
{
    public function allowed(User $user): bool
    {
        return Permissions::has($user, 'products.view');
    }

    public function search(User $user, string $q): array
    {
        $like = SearchRegistry::like($q);
        $query = Product::query()->where(fn (Builder $w) => $w
            ->whereRaw('lower(name) like lower(?)', [$like])
            ->orWhereRaw('lower(code) like lower(?)', [$like])
            ->orWhereHas('barcodes', fn ($b) => $b->where('code', $q)));
        $total = (clone $query)->count();
        $manage = Permissions::has($user, 'products.manage');

        $items = $query->orderByDesc('is_active')->orderByRaw('lower(name)')->limit(5)->get(['id', 'code', 'name', 'price', 'photo_sha256', 'is_active'])
            ->map(fn (Product $p) => [
                'id' => (string) $p->id,
                'title' => $p->name.($p->is_active ? '' : ' (nonaktif)'),
                'subtitle' => $p->code.' · '.($p->price > 0 ? 'Rp '.number_format($p->price, 0, ',', '.') : 'Belum ada harga'),
                'href' => $manage ? route('products.edit', $p) : route('products.index', ['q' => $p->code]),
                'thumb' => $p->photo_sha256 ? route('products.photo', $p->photo_sha256.'-thumb.webp') : null,
            ])->all();

        return [
            'key' => 'products',
            'label' => 'Produk',
            'total' => $total,
            'items' => $items,
            'more' => $total > 5 ? route('products.index', ['q' => $q]) : null,
            'moreLabel' => 'Produk',
        ];
    }
}
