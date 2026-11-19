<?php

use Rishadblack\SyllooPosCore\Desks\CatalogueDesk;
use Rishadblack\SyllooPosCore\Models\Brand;
use Rishadblack\SyllooPosCore\Models\Category;

/*
 * The Catalogue desk (read only, every till): products found by search and narrowed to a category or a brand, with
 * their price; the categories and brands with their counts.
 */

beforeEach(function () {
    $this->desk = app(CatalogueDesk::class);
    $this->rice = Category::query()->create(['name' => ['en' => 'Rice', 'bn' => 'চাল'], 'status' => 1]);
    $this->brand = Brand::query()->create(['name' => ['en' => 'Pran', 'bn' => 'প্রাণ'], 'status' => 1]);
    tillProduct('Miniket rice', 80, attributes: ['code' => 'R1', 'category_ids' => [(string) $this->rice->id], 'brand_id' => $this->brand->id, 'barcodes' => ['8901']]);
    tillProduct('Mango juice', 30, attributes: ['code' => 'J1', 'brand_id' => $this->brand->id]);
});

it('lists products with their price and barcode, by search, category and brand', function () {
    $all = $this->desk->products();

    expect($all['rows'])->toHaveCount(2)
        ->and($all['more'])->toBeFalse()
        ->and($all['rows'][1])->toMatchArray(['code' => 'R1', 'barcode' => '8901', 'price' => 80.0, 'stock' => null, 'active' => true])
        ->and(collect($this->desk->products('mango')['rows'])->pluck('code')->all())->toBe(['J1'])
        ->and(collect($this->desk->products(categoryId: (string) $this->rice->id)['rows'])->pluck('code')->all())->toBe(['R1'])
        ->and($this->desk->products(brandId: (string) $this->brand->id)['rows'])->toHaveCount(2)
        ->and($this->desk->products(limit: 1)['more'])->toBeTrue();
});

it('counts the products of each category and brand', function () {
    expect($this->desk->categories())->toBe([['id' => (string) $this->rice->id, 'name' => 'Rice', 'products' => 1]])
        ->and($this->desk->brands())->toBe([['id' => (string) $this->brand->id, 'name' => 'Pran', 'products' => 2]])
        ->and($this->desk->nameOf('brand', (string) $this->brand->id))->toBe('Pran');
});
