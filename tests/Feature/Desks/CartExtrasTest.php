<?php

use Illuminate\Support\Facades\Queue;
use Rishadblack\SyllooPosCore\Desks\SaleDesk;
use Rishadblack\SyllooPosCore\Desks\SaleRefused;
use Rishadblack\SyllooPosCore\Models\AuditLog;
use Rishadblack\SyllooPosCore\Models\OrderItem;
use Rishadblack\SyllooPosCore\Models\Product;
use Rishadblack\SyllooPosCore\Models\Setting;
use Rishadblack\SyllooPosCore\Models\StockLevel;
use Rishadblack\SyllooPosCore\Models\Unit;
use Rishadblack\SyllooPosCore\Models\VariantTemplate;
use Rishadblack\SyllooPosCore\Models\VariantTemplateItem;
use Rishadblack\SyllooPosCore\Models\Vat;
use Rishadblack\SyllooPosCore\Support\ScaleBarcode;

/*
 * The cart extras of the sale desk (T4.2), WithTerminalItems' rules: variants, scale labels, units chosen by hand,
 * remove with a reason, a new price with a reason, price check and the stock warning.
 */

beforeEach(function () {
    Queue::fake();
    readyTill();
});

/**
 * An EAN-13 of the given 12 digits with its check digit.
 */
function scaleEan13(string $twelve): string
{
    $sum = 0;

    foreach (str_split($twelve) as $index => $digit) {
        $sum += (int) $digit * ($index % 2 === 0 ? 1 : 3);
    }

    return $twelve.((10 - $sum % 10) % 10);
}

function stockOf(Product $product, float $available): void
{
    StockLevel::query()->create(['id' => $product->id, 'product_id' => $product->id, 'on_hand' => $available, 'reserved' => 0, 'available' => $available]);
}

describe('variants', function () {
    beforeEach(function () {
        $colour = VariantTemplate::query()->create(['name' => ['en' => 'Colour']]);
        $size = VariantTemplate::query()->create(['name' => ['en' => 'Size']]);
        $red = VariantTemplateItem::query()->create(['variant_template_id' => $colour->id, 'name' => ['en' => 'Red']]);
        $blue = VariantTemplateItem::query()->create(['variant_template_id' => $colour->id, 'name' => ['en' => 'Blue']]);
        $medium = VariantTemplateItem::query()->create(['variant_template_id' => $size->id, 'name' => ['en' => 'M']]);

        $this->shirt = tillProduct('Shirt', 500.0, attributes: ['code' => 'SHIRT', 'is_has_variation' => 1]);
        $this->red = tillProduct('Shirt', 500.0, attributes: ['code' => 'SHIRT-1', 'parent_id' => $this->shirt->id, 'variant_items' => [$red->id, $medium->id]]);
        $this->blue = tillProduct('Shirt', 550.0, attributes: ['code' => 'SHIRT-2', 'parent_id' => $this->shirt->id, 'variant_items' => [$blue->id, $medium->id]]);
    });

    it('asks which variant, lists them, and adds the one picked with what tells it apart', function () {
        $desk = SaleDesk::forWalkIn();

        expect($desk->addByCode('SHIRT'))->toBeNull()
            ->and($desk->isEmpty())->toBeTrue()
            ->and($desk->askedForVariant())->toBe((string) $this->shirt->id);

        $choices = $desk->variantChoices((string) $this->shirt->id);

        expect(array_column($choices, 'label'))->toBe(['Colour: Red · Size: M', 'Colour: Blue · Size: M'])
            ->and($choices[1]['price'])->toEqual(550.0)
            ->and($desk->addVariant((string) $this->shirt->id, (string) $this->blue->id))->toBeNull()
            ->and($desk->askedForVariant())->toBeNull()
            ->and($desk->lines()[0]['product_id'])->toBe((string) $this->blue->id)
            ->and($desk->lines()[0]['name'])->toBe('Shirt · Colour: Blue · Size: M');
    });

    it('adds a variant by its own code, and picks only a variant of that product', function () {
        $tea = tillProduct('Tea', 50.0);
        $desk = SaleDesk::forWalkIn();

        expect($desk->addByCode('SHIRT-1'))->toBeNull()
            ->and($desk->lines()[0]['product_id'])->toBe((string) $this->red->id)
            ->and($desk->addVariant((string) $this->shirt->id, (string) $tea->id))->toBe('This product is not on sale.')
            ->and($desk->lines())->toHaveCount(1);
    });

    it('says so when no variant is on sale', function () {
        $this->red->update(['status' => 0]);
        $this->blue->update(['status' => 0]);

        $desk = SaleDesk::forWalkIn();

        expect($desk->add((string) $this->shirt->id))->toBe('Shirt has no variant on sale.')
            ->and($desk->askedForVariant())->toBeNull();
    });
});

describe('scale labels', function () {
    beforeEach(function () {
        $this->apples = tillProduct('Apples', 200.0, attributes: ['code' => '123']);
    });

    it('adds the weighed item, each weighing on its own line, and a tap on a line of its own too', function () {
        Setting::put(ScaleBarcode::PREFIXES, '21,22');
        $desk = SaleDesk::forWalkIn();

        expect($desk->addScanned(scaleEan13('210012301250')))->toBeNull()
            ->and($desk->addByCode(scaleEan13('210012300500')))->toBeNull()
            ->and($desk->add((string) $this->apples->id))->toBeNull()
            ->and(array_column($desk->lines(), 'quantity'))->toEqual([1.25, 0.5, 1])
            ->and($desk->lines()[0]['weighed'])->toBeTrue()
            ->and($desk->totals()['total_with_vat_subtotal'])->toEqual(550.0);
    });

    it('adds the quantity a price label buys', function () {
        Setting::put(ScaleBarcode::PREFIXES, '23');
        Setting::put(ScaleBarcode::KIND, 'price');
        Setting::put(ScaleBarcode::DECIMALS, 2);
        $desk = SaleDesk::forWalkIn();

        expect($desk->addScanned(scaleEan13('230012305000')))->toBeNull()
            ->and($desk->lines()[0]['quantity'])->toEqual(0.25);
    });

    it('says which item code a label names when no product has it', function () {
        Setting::put(ScaleBarcode::PREFIXES, '21');
        $code = scaleEan13('210099901250');

        expect(SaleDesk::forWalkIn()->addScanned($code))->toBe("Scale label {$code}: no product has the code 00999.");
    });
});

describe('units', function () {
    beforeEach(function () {
        $this->piece = Unit::query()->create(['name' => ['en' => 'Piece'], 'factor' => 1, 'status' => 1]);
        $this->box = Unit::query()->create(['name' => ['en' => 'Box'], 'factor' => 1, 'status' => 1]);
        $this->kilo = Unit::query()->create(['name' => ['en' => 'Kg'], 'factor' => 1, 'status' => 1]);
        $this->tea = tillProduct('Tea', 10.0, attributes: ['unit_id' => $this->piece->id, 'units' => [['unit_id' => $this->box->id, 'factor' => 12, 'sale_price' => 110, 'is_default_sale' => false]]]);
    });

    it('sells a line in another unit at that unit\'s price, and back in its own unit for a unit it does not sell in', function () {
        $desk = SaleDesk::forWalkIn();
        $desk->add((string) $this->tea->id);
        $row = $desk->lines()[0]['row_id'];

        expect(array_column($desk->pricedLines()[0]['unit_choices'], 'name'))->toBe(['Piece', 'Box']);

        $desk->setUnit($row, (string) $this->box->id);
        $line = $desk->pricedLines()[0];

        expect($line['unit_label'])->toBe('Box')
            ->and($line['net_sale_price'])->toEqual(110.0)
            ->and($line['base_quantity'])->toEqual(12.0);

        $desk->setUnit($row, (string) $this->kilo->id);

        expect($desk->lines()[0]['unit_id'])->toBe((string) $this->piece->id);
    });
});

describe('remove with a reason', function () {
    it('needs one of the reasons and keeps the removal in the audit trail', function () {
        $tea = tillProduct('Tea', 50.0);
        $desk = SaleDesk::forWalkIn();
        $desk->add((string) $tea->id);
        $row = $desk->lines()[0]['row_id'];

        expect($desk->removeWithReason($row, 'Because'))->toBe('Choose why the item comes off the sale.')
            ->and($desk->lines())->toHaveCount(1)
            ->and($desk->removeWithReason($row, 'Wrong item scanned', '501'))->toBeNull()
            ->and($desk->isEmpty())->toBeTrue();

        $entry = AuditLog::query()->sole();

        expect($entry->action)->toBe('void_line')
            ->and($entry->reason)->toBe('Wrong item scanned')
            ->and($entry->user_id)->toBe('501')
            ->and($entry->details)->toMatchArray(['product_id' => (string) $tea->id, 'product' => 'Tea', 'quantity' => 1])
            ->and(SaleDesk::voidReasons())->toHaveCount(5);
    });
});

describe('a new price', function () {
    it('needs a number and a reason', function () {
        $desk = SaleDesk::forWalkIn();
        $desk->add((string) tillProduct('Tea', 50.0)->id);
        $row = $desk->lines()[0]['row_id'];

        expect(fn () => $desk->priceChangeFor($row, 'abc', 'Old stock'))->toThrow(SaleRefused::class, 'Enter the new price as a number.')
            ->and(fn () => $desk->priceChangeFor($row, '40', '  '))->toThrow(SaleRefused::class, 'Say why the price changes.')
            ->and(fn () => $desk->priceChangeFor('gone', '40', 'Old stock'))->toThrow(SaleRefused::class, 'This item is no longer in the cart.');
    });

    it('prices the line, keeps who approved it in the audit trail and on the saved line, and goes with a unit change', function () {
        $vat = tillVat(15, Vat::EXCLUSIVE);
        $oil = tillProduct('Oil', 230.0, $vat);
        $desk = SaleDesk::forWalkIn();
        $desk->add((string) $oil->id);
        $desk->change($desk->lines()[0]['row_id'], 1);
        $row = $desk->lines()[0]['row_id'];

        $change = $desk->priceChangeFor($row, '১১৫', 'Old stock');

        expect($change)->toMatchArray(['type' => 'override', 'unit_with_vat' => 115.0, 'server_with_vat' => 230.0, 'reason' => 'Old stock'])
            ->and($desk->applyPriceChange($row, 'other-product', $change, null))->toBeFalse()
            ->and($desk->applyPriceChange($row, (string) $oil->id, $change, 'mgr-1', '501'))->toBeTrue();

        $line = $desk->pricedLines()[0];

        expect($line['net_sale_price'])->toEqual(115.0)
            ->and($line['server_price_with_vat'])->toEqual(230.0)
            ->and($line['price'])->toEqual(100.0)
            ->and($line['price_change']['approved_by'])->toBe('mgr-1')
            ->and($desk->totals()['total_with_vat_subtotal'])->toEqual(230.0);

        $entry = AuditLog::query()->sole();

        expect($entry->action)->toBe('price_override')
            ->and($entry->approved_by)->toBe('mgr-1')
            ->and($entry->user_id)->toBe('501')
            ->and($entry->details)->toMatchArray(['from' => 230, 'to' => 115, 'quantity' => 2]);

        $desk->complete(tillCash(), 230.0);

        expect(OrderItem::query()->sole()->price_change)->toMatchArray(['unit_with_vat' => 115, 'approved_by' => 'mgr-1', 'reason' => 'Old stock']);

        $desk->setUnit($row, null);

        expect($desk->pricedLines()[0]['net_sale_price'])->toEqual(230.0);
    });

    it('goes back to its own price', function () {
        $desk = SaleDesk::forWalkIn();
        $desk->add((string) tillProduct('Tea', 50.0)->id);
        $line = $desk->lines()[0];
        $desk->applyPriceChange($line['row_id'], $line['product_id'], $desk->priceChangeFor($line['row_id'], 45, 'Regular'), null);

        expect($desk->pricedLines()[0]['net_sale_price'])->toEqual(45.0);

        $desk->forgetPriceChange($line['row_id']);

        expect($desk->pricedLines()[0]['net_sale_price'])->toEqual(50.0)
            ->and($desk->pricedLines()[0]['price_change'])->toBeNull();
    });
});

describe('quantity', function () {
    it('takes a typed quantity, Bangla digits and a fraction too, and refuses zero', function () {
        $desk = SaleDesk::forWalkIn();
        $desk->add((string) tillProduct('Sugar', 95.0)->id);
        $row = $desk->lines()[0]['row_id'];

        expect($desk->typeQuantity($row, '২.৫'))->toBeNull()
            ->and($desk->lines()[0]['quantity'])->toEqual(2.5)
            ->and($desk->typeQuantity($row, '0'))->toBe('Every quantity must be more than zero.')
            ->and($desk->lines()[0]['quantity'])->toEqual(2.5);
    });
});

describe('price check and stock', function () {
    it('shows the price, units and stock of a code without adding it', function () {
        $piece = Unit::query()->create(['name' => ['en' => 'Piece'], 'factor' => 1, 'status' => 1]);
        $box = Unit::query()->create(['name' => ['en' => 'Box'], 'factor' => 1, 'status' => 1]);
        $tea = tillProduct('Green Tea', 10.0, attributes: ['code' => 'TEA', 'unit_id' => $piece->id, 'units' => [['unit_id' => $box->id, 'factor' => 12, 'sale_price' => null]]]);
        stockOf($tea, 30);

        $desk = SaleDesk::forWalkIn();
        $check = $desk->priceCheck('TEA');

        expect($desk->isEmpty())->toBeTrue()
            ->and($check)->toMatchArray(['name' => 'Green Tea', 'code' => 'TEA', 'price' => 10.0, 'unit' => 'Piece', 'variation' => false])
            ->and($check['stock']['text'])->toBe('30 in stock')
            ->and($check['units'])->toBe([['id' => (string) $box->id, 'name' => 'Box', 'price' => 120.0]])
            ->and(fn () => $desk->priceCheck('nope'))->toThrow(SaleRefused::class, 'No product has the code nope.');
    });

    it('warns when the cart takes more than is left, unless the item sells without stock, and counts a kit from its parts', function () {
        $rice = tillProduct('Rice', 100.0);
        $free = tillProduct('Bags', 5.0, attributes: ['is_out_of_stock_sale' => 1]);
        $kit = tillProduct('Gift box', 500.0, attributes: ['is_kit' => 1, 'kit_components' => [['product_id' => $rice->id, 'quantity' => 2]]]);
        stockOf($rice, 2);
        stockOf($free, 0);
        stockOf($kit, 1);

        $desk = SaleDesk::forWalkIn();
        $desk->add((string) $rice->id);
        $desk->add((string) $free->id);
        $desk->add((string) $kit->id);

        $notes = array_column($desk->pricedLines(), 'stock_note');

        expect($notes[0])->toBe(['text' => '2 in stock', 'short' => false, 'low' => false])
            ->and($notes[1])->toMatchArray(['text' => 'Out of stock', 'short' => false])
            ->and($notes[2]['text'])->toBe('Kit: 1 ready + 1 from parts');

        $desk->setQuantity($desk->lines()[0]['row_id'], 3);

        expect($desk->pricedLines()[0]['stock_note']['short'])->toBeTrue();

        app()->setLocale('bn');

        expect(SaleDesk::stockNote(['available' => 0.0, 'ready' => 0.0, 'buildable' => null, 'is_kit' => false, 'low' => false, 'sells_without_stock' => false], 0))->toMatchArray(['text' => 'স্টকে নেই']);
    });
});
