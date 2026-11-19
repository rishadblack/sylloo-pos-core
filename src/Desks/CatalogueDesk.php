<?php

namespace Rishadblack\SyllooPosCore\Desks;

use Illuminate\Support\Collection;
use Rishadblack\SyllooPosCore\Models\Brand;
use Rishadblack\SyllooPosCore\Models\Category;
use Rishadblack\SyllooPosCore\Models\Product;
use Rishadblack\SyllooPosCore\Services\ProductSearchIndex;
use Rishadblack\SyllooPosCore\Services\SalePricing;
use Rishadblack\SyllooPosCore\Services\StockAvailability;

/**
 * The till's catalogue as the office sent it, read only (features.md §7, android-pos-plan.md §5.1): products with
 * their code, barcode, price and stock, found by search (name in English or Bangla, code, barcode) and narrowed to a
 * category or a brand; the categories and brands with how many products each holds. Plain values; it names no screen.
 */
class CatalogueDesk
{
    public const PAGE = 50;

    /**
     * A product row: `id`, `name`, `code`, `barcode`, `price`, `stock` (null when not counted), `low`, `active`.
     *
     * @return array{rows: list<array{id: string, name: string, code: string, barcode: string, price: float, stock: ?float, low: bool, active: bool}>, more: bool}
     */
    public function products(string $search = '', ?string $categoryId = null, ?string $brandId = null, int $limit = self::PAGE): array
    {
        $query = Product::query()->select('products.*');

        if (trim($search) !== '') {
            ProductSearchIndex::search($query, $search);
        }

        if ($categoryId !== null && $categoryId !== '') {
            $query->whereJsonContains('products.category_ids', $categoryId);
        }

        if ($brandId !== null && $brandId !== '') {
            $query->where('products.brand_id', $brandId);
        }

        /** @var Collection<string, Product> $products */
        $products = $query->orderBy('products.code')->limit($limit + 1)->get()->keyBy(fn (Product $product) => (string) $product->id);
        $more = $products->count() > $limit;
        $products = $products->take($limit);
        $prices = app(SalePricing::class)->prices($products, null);
        $stock = app(StockAvailability::class)->forProducts($products);

        return [
            'rows' => $products->map(fn (Product $product, string $id) => [
                'id' => $id,
                'name' => (string) $product->name,
                'code' => (string) $product->code,
                'barcode' => (string) (collect((array) $product->barcodes)->first() ?? ''),
                'price' => (float) SalePricing::forQuantity($prices[$id] ?? [], 1.0)['unit_with_vat'],
                'stock' => isset($stock[$id]) ? (float) $stock[$id]['available'] : null,
                'low' => (bool) ($stock[$id]['low'] ?? false),
                'active' => (int) $product->status === 1,
            ])->values()->all(),
            'more' => $more,
        ];
    }

    /**
     * @return list<array{id: string, name: string, products: int}>
     */
    public function categories(): array
    {
        $counts = $this->categoryCounts();

        return Category::query()->get()
            ->map(fn (Category $category) => ['id' => (string) $category->id, 'name' => (string) $category->name, 'products' => $counts[(string) $category->id] ?? 0])
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values()->all();
    }

    /**
     * @return list<array{id: string, name: string, products: int}>
     */
    public function brands(): array
    {
        $counts = Product::query()->whereNotNull('brand_id')->groupBy('brand_id')->selectRaw('brand_id, count(*) as total')->pluck('total', 'brand_id');

        return Brand::query()->get()
            ->map(fn (Brand $brand) => ['id' => (string) $brand->id, 'name' => (string) $brand->name, 'products' => (int) ($counts[(string) $brand->id] ?? 0)])
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values()->all();
    }

    /**
     * The name of a category or brand the list is narrowed to.
     */
    public function nameOf(string $kind, ?string $id): ?string
    {
        if ($id === null || $id === '') {
            return null;
        }

        $model = $kind === 'brand' ? Brand::query()->find($id) : Category::query()->find($id);

        return $model !== null ? (string) $model->name : null;
    }

    /**
     * Products per category (a product may be in several).
     *
     * @return array<string, int>
     */
    protected function categoryCounts(): array
    {
        $counts = [];

        Product::query()->whereNotNull('category_ids')->select(['id', 'category_ids'])->chunk(2000, function (Collection $products) use (&$counts): void {
            foreach ($products as $product) {
                foreach ((array) $product->category_ids as $categoryId) {
                    $counts[(string) $categoryId] = ($counts[(string) $categoryId] ?? 0) + 1;
                }
            }
        });

        return $counts;
    }
}
