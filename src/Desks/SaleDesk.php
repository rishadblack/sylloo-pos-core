<?php

namespace Rishadblack\SyllooPosCore\Desks;

use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Rishadblack\SyllooPosCore\Actions\CompleteSale;
use Rishadblack\SyllooPosCore\Contracts\TillSettings;
use Rishadblack\SyllooPosCore\Models\AddonGroup;
use Rishadblack\SyllooPosCore\Models\Contact;
use Rishadblack\SyllooPosCore\Models\ContactGroup;
use Rishadblack\SyllooPosCore\Models\Order;
use Rishadblack\SyllooPosCore\Models\PaymentMethod;
use Rishadblack\SyllooPosCore\Models\Product;
use Rishadblack\SyllooPosCore\Models\User;
use Rishadblack\SyllooPosCore\Models\Vat;
use Rishadblack\SyllooPosCore\Services\AffiliateCode;
use Rishadblack\SyllooPosCore\Services\AuditTrail;
use Rishadblack\SyllooPosCore\Services\CashRounding;
use Rishadblack\SyllooPosCore\Services\CouponCode;
use Rishadblack\SyllooPosCore\Services\CustomerCredit;
use Rishadblack\SyllooPosCore\Services\ErpApiService;
use Rishadblack\SyllooPosCore\Services\OrderCalculator;
use Rishadblack\SyllooPosCore\Services\SaleDueDate;
use Rishadblack\SyllooPosCore\Services\SalePricing;
use Rishadblack\SyllooPosCore\Services\StaffDirectory;
use Rishadblack\SyllooPosCore\Services\StockAvailability;
use Rishadblack\SyllooPosCore\Services\UnitConversion;
use Rishadblack\SyllooPosCore\Support\RestaurantMode;
use Rishadblack\SyllooPosCore\Support\ScaleBarcode;
use Rishadblack\SyllooPosCore\Support\SerialNumbers;
use Rishadblack\SyllooPosCore\Support\TillNumbers;
use Rishadblack\SyllooPosCore\Support\VariantLabels;
use Throwable;

/**
 * The sale in progress, as plain values: the cart and a one-method payment, priced with the till's money rules and
 * saved by Actions\CompleteSale. The first desk of the shared core (android-on-core.md step 3), moved from the Android
 * till's T0; it names no screen and no platform, so every till's sale screen can drive it (the PC till's `Terminal`
 * moves to the desks later, one at a time).
 *
 * The money parts are the PC till's, line by line, with the Livewire state turned into plain values:
 * `WithTerminalItems::addItemRow()` (a tap adds one, a known line takes one more), `item_rows_computed()` (price per
 * line: SalePricing, the unit's ratio and price factor), `order_amounts()` (OrderCalculator), `Terminal::orderTotals()`
 * and `cashRoundingOf()`, `Terminal::payAndComplete()` (only cash can be more than is due).
 *
 * A sale names the walk-in customer, or a customer of the Customer desk ({@see self::forContact()}). A customer's sale
 * may be left owing, wholly or in part, as Baki ({@see self::completeOnBaki()}, owner decision 2026-11-18): the due
 * date fills itself ({@see SaleDueDate}) and the cashier may change it; over the customer's credit limit it needs the
 * `credit_limit` right (WithCustomerCredit); a manager's PIN for a cashier without it is the Approval desk's.
 *
 * The cart extras are WithTerminalItems' too (T4.2): a product with variations asks which variant
 * ({@see self::askedForVariant()}, {@see self::variantChoices()}, {@see self::addVariant()}); a shop scale's label adds
 * the weighed item on a line of its own (ScaleBarcode); a line's unit can be changed ({@see self::setUnit()}); a line
 * is removed with a reason ({@see self::removeWithReason()}) and takes a new price with a reason and the
 * `price_override` right ({@see self::priceChangeFor()}, {@see self::applyPriceChange()}), both in the audit trail;
 * the price check ({@see self::priceCheck()}); and each line's stock note with the warning when the cart takes more
 * than is left ({@see self::stockNote()}). A kit sells as one line, as on the PC: only its stock counts its parts.
 *
 * Serial numbers (T4.3, WithTerminalSerials): a serial-numbered product is sold unit by unit, its line holds one
 * serial number per unit (`is_serial`, `serials`, `serial_notes`) and its quantity follows them; adding the product
 * asks for its serials ({@see self::askedForSerials()}, {@see self::addSerials()}, {@see self::removeSerial()}); the
 * office check and the fix of a saved sale are the Serial desk's ({@see SerialDesk}). A scanned code the till does not
 * know may be a serial the office knows: its product is added with it.
 *
 * The order extras and payments (T4.4, the PC's Terminal, WithTerminalPayment and WithCustomerCredit): an order
 * discount, an amount (50) or a percent (10%), within the cashier's own limit or approved by a manager
 * ({@see self::setDiscount()}, kept in the audit trail as `order_discount`); an additional charge with what it is for
 * ({@see self::setCharge()}); the order note ({@see self::setNote()}). A face keeps them as {@see self::order()} and
 * hands them back with {@see self::withOrder()}. A sale may be paid in parts, by more than one method
 * ({@see self::addPayment()}; only cash may be more than is due), from the customer's store credit
 * ({@see self::useStoreCredit()}, asked of the office online; no cash rounding then), and the rest left on Baki. Over
 * the customer's credit limit a manager may approve it ({@see self::creditApprovalNeeded()}).
 *
 * An exchange (T4.5, WithTerminalReturn): the refund of a return pays the sale as a payment that stays on it
 * ({@see self::withExchange()}, the Return desk's {@see ReturnDesk::exchangeFor()}); the sale names that return
 * (`exchange_return_id`) and prints it on its receipt. Payments that already pay the whole sale complete it without
 * more money ({@see self::completePaid()}).
 *
 * Held orders (T4.6) are the Held orders desk's ({@see HeldOrdersDesk}), with {@see self::heldSale()}.
 *
 * Restaurant mode (T5.1, the PC's WithTerminalRestaurant, WithTerminalAddons and WithTerminalKitchen): a sale is
 * dine-in or takeaway, an open table's bill names its table and a paid share of a split bill names its bill
 * ({@see self::withRestaurant()}; the Tables, Split bill and Kitchen desks). A dish with add-on groups is added on a
 * line of its own and asks for its add-ons ({@see self::askedForAddons()}); a dish with add-ons or a note, and an
 * add-on, never join another line; add-ons follow their dish's quantity and go with it. What the kitchen already has
 * of a line is never taken off here: that is the Kitchen desk's, with the `void` right.
 *
 * A line: `row_id`, `product_id`, `quantity`, `code`, `name`, `unit_id`; `weighed` (true for a scale label's line)
 * and `price_change` (an approved new price: `type`, `unit_with_vat`, `server_with_vat`, `input`, `reason`,
 * `approved_by`) when it has them; on a restaurant's bill `kitchen_sent` (what the kitchen has), `kitchen_note`,
 * `parent_row_id` (an add-on's dish) and `addon_per` (the add-on's quantity per dish).
 */
class SaleDesk
{
    /**
     * Amounts below half a cent are rounding noise, not money the customer still owes (Terminal::MONEY_EPSILON).
     */
    public const MONEY_EPSILON = 0.005;

    /**
     * The most one amount can be, as on the PC till (WithTerminalPayment): a barcode scanned into the money box is not money.
     */
    public const MAX_AMOUNT = 9999999999;

    /**
     * What else the office takes in one sale (its PosOrderRules): a sale above these would never reach it.
     */
    public const MAX_QUANTITY = 9999999;

    public const MAX_LINES = 500;

    public const MAX_NOTE = 2000;

    /**
     * Why a line is removed (WithTerminalItems::VOID_REASONS): kept in the audit trail as written here, shown to the
     * cashier in their language ({@see self::voidReasons()}).
     *
     * @var list<string>
     */
    public const VOID_REASONS = ['Customer changed their mind', 'Wrong item scanned', 'Price check only', 'Damaged item', 'Other'];

    /**
     * The product with variations the last add asked about (its variant is picked next), or null.
     */
    protected ?string $askedVariantOf = null;

    /**
     * The serial-numbered line the last add was for (its serials are entered next), or null.
     */
    protected ?string $askedSerialsOf = null;

    /**
     * The dish the last add was for: its add-ons are picked next (the Kitchen desk), or null.
     */
    protected ?string $askedAddonsOf = null;

    /**
     * A restaurant's sale: dine-in or takeaway (null: takeaway on a restaurant's till, nothing on a shop's), the open
     * table whose bill this is, and the split bill a share comes from ({@see self::withRestaurant()}).
     *
     * @var array{sale_mode: ?string, table: ?array<string, mixed>, share: ?array<string, mixed>}
     */
    protected array $restaurant = ['sale_mode' => null, 'table' => null, 'share' => null];

    /**
     * The held order the cart came from ({@see self::withHeldOrder()}).
     */
    protected ?string $heldOrderId = null;

    /**
     * The order extras as a face keeps them: none at first.
     *
     * @var array{discount: ?string, discount_approved_for: ?string, discount_approved_by: ?string, discount_approved_percent: ?float, additional_charge: ?float, additional_charge_details: ?string, note: ?string}
     */
    public const NO_EXTRAS = [
        'discount' => null,
        'discount_approved_for' => null,
        'discount_approved_by' => null,
        'discount_approved_percent' => null,
        'additional_charge' => null,
        'additional_charge_details' => null,
        'note' => null,
        'affiliate_code' => null,
        // The coupon typed and the office's answer for it (CouponCode::check(); null: not checked, no discount).
        'coupon_code' => null,
        'coupon' => null,
    ];

    /**
     * The order's discount, its approval, the additional charge and the note ({@see self::NO_EXTRAS}).
     *
     * @var array<string, mixed>
     */
    protected array $order = self::NO_EXTRAS;

    /**
     * The return whose refund pays this sale (an exchange), or null.
     */
    protected ?string $exchangeReturnId = null;

    /**
     * @param  list<array{row_id: string, product_id: string, quantity: float|int|string, code: ?string, name: ?string, unit_id: ?string}>  $lines
     */
    public function __construct(protected array $lines = [], protected ?string $contactId = null, protected ?string $contactGroupId = null) {}

    /**
     * A desk for the walk-in customer, priced by their group (else the business's default group), as the PC till starts
     * every order (WithTerminalContact::useWalkIn(), applyDefaultContactGroup()).
     *
     * @param  list<array<string, mixed>>  $lines
     */
    public static function forWalkIn(array $lines = []): self
    {
        $walkIn = Contact::query()->walkIn()->first();
        $groupId = $walkIn?->getAttribute('contact_group_id') ?? ContactGroup::active()->default()->orderBy('sort')->orderBy('serial')->value('id');

        return new self($lines, $walkIn?->getKey() ? (string) $walkIn->getKey() : null, $groupId ? (string) $groupId : null);
    }

    /**
     * A desk for the given customer, priced by their group (WithTerminalContact::updatedcontactMobile()); the walk-in
     * customer when none is given or the id is no active customer of this till.
     *
     * @param  list<array<string, mixed>>  $lines
     */
    public static function forContact(?string $contactId, array $lines = []): self
    {
        $contact = blank($contactId) ? null : Contact::query()->active()->find($contactId);

        if (! $contact) {
            return self::forWalkIn($lines);
        }

        $groupId = $contact->getAttribute('contact_group_id') ?? ContactGroup::active()->default()->orderBy('sort')->orderBy('serial')->value('id');

        return new self($lines, (string) $contact->getKey(), $groupId ? (string) $groupId : null);
    }

    public function contactId(): ?string
    {
        return $this->contactId;
    }

    /**
     * Whether the sale is for the walk-in customer (or names none yet).
     */
    public function isWalkIn(): bool
    {
        return $this->creditContact() === null;
    }

    /**
     * @return list<array{row_id: string, product_id: string, quantity: float|int|string, code: ?string, name: ?string, unit_id: ?string}>
     */
    public function lines(): array
    {
        return $this->lines;
    }

    public function contactGroupId(): ?string
    {
        return $this->contactGroupId;
    }

    public function isEmpty(): bool
    {
        return $this->lines === [];
    }

    /**
     * A product tile or a scan: one more of a product on sale. Answers why not (a sentence), or null when added.
     */
    public function add(string $productId): ?string
    {
        $product = Product::active()->find($productId);

        return $product ? $this->addProduct($product) : __('till.not_on_sale');
    }

    /**
     * A scanned or typed code: its product code or any of its barcodes (Product::findByScanCode()).
     */
    public function addByCode(string $code): ?string
    {
        $product = Product::findByScanCode($code);

        if (! $product && ($scale = ScaleBarcode::parse($code))) {
            return $this->addWeighed($scale, trim($code));
        }

        // Not a product code: it may be the serial number of a unit the office knows.
        if (! $product && $this->addScannedSerial(trim($code), $said)) {
            return $said;
        }

        return $product ? $this->addProduct($product) : __('till.no_product_with_code', ['code' => Str::limit(trim($code), 40)]);
    }

    /**
     * A code from a scanner (a typing scanner or the camera): barcode first, then product code
     * (Product::findByScannedBarcode()). An unknown code is said plainly, so the cashier checks the item.
     */
    public function addScanned(string $code): ?string
    {
        $code = trim($code);
        $product = $code === '' ? null : Product::findByScannedBarcode($code);

        // A label printed by the shop's scale: the item with its weight or price.
        if (! $product && $code !== '' && ($scale = ScaleBarcode::parse($code))) {
            return $this->addWeighed($scale, $code);
        }

        if (! $product && $code !== '' && $this->addScannedSerial($code, $said)) {
            return $said;
        }

        return $product ? $this->addProduct($product) : __('till.scan_unknown', ['code' => Str::limit($code, 40)]);
    }

    /**
     * The product with variations the last add was for: its variant is picked next ({@see self::variantChoices()}).
     * Null when the last add added a line or was refused.
     */
    public function askedForVariant(): ?string
    {
        return $this->askedVariantOf;
    }

    /**
     * The variants on sale of a product with variations (WithTerminalItems::variant_choices()): what tells them apart,
     * their price for this customer and their stock.
     *
     * @return list<array{id: string, label: string, code: string, price: float, stock: ?array{text: string, short: bool, low: bool}}>
     */
    public function variantChoices(string $parentId): array
    {
        $variants = Product::active()->where('parent_id', $parentId)->orderBy('code')->get()->keyBy('id');
        $prices = app(SalePricing::class)->prices($variants, $this->contactGroupId);
        $stock = app(StockAvailability::class)->forProducts($variants->values());
        $labels = app(VariantLabels::class);

        return $variants->map(fn (Product $variant) => [
            'id' => (string) $variant->id,
            'label' => $labels->for($variant),
            'code' => (string) $variant->code,
            'price' => round((float) ($prices[$variant->id]['unit_with_vat'] ?? $variant->net_sale_price), 2),
            'stock' => self::stockNote($stock[$variant->id] ?? null, 0),
        ])->values()->all();
    }

    /**
     * The variant picked for a product with variations (WithTerminalItems::pickVariant()): only a variant on sale of
     * that product is added.
     */
    public function addVariant(string $parentId, string $variantId): ?string
    {
        $variant = Product::active()->where('parent_id', $parentId)->find($variantId);

        return $variant ? $this->addProduct($variant) : __('till.not_on_sale');
    }

    protected function addProduct(Product $product): ?string
    {
        $this->askedVariantOf = null;
        $this->askedSerialsOf = null;
        $this->askedAddonsOf = null;

        // A product that comes in variations: the cashier picks the variant (a variant's own code adds it directly).
        if ($product->getAttribute('is_has_variation')) {
            if (! Product::active()->where('parent_id', $product->id)->exists()) {
                return __('till.no_variant_on_sale', ['name' => Str::limit((string) $product->getAttribute('name'), 40)]);
            }

            $this->askedVariantOf = (string) $product->id;

            return null;
        }

        // Sold unit by unit: the line takes serial numbers, and its quantity follows them.
        if ($product->isSerialTracked()) {
            $this->askedSerialsOf = $this->serialLineFor($product);

            return null;
        }

        // A restaurant's dish with add-on groups: a line of its own, and its add-ons are picked next.
        if (RestaurantMode::isOn() && AddonGroup::forProduct($product)->isNotEmpty()) {
            $rowId = (string) Str::ulid();
            $this->lines[] = $this->newLine($product, $rowId);
            $this->askedAddonsOf = $rowId;

            return null;
        }

        // A dish with add-ons or a note, and an add-on, keep their own lines.
        $key = collect($this->lines)->search(fn (array $line) => (string) $line['product_id'] === (string) $product->id && $this->mayJoinLine($line));

        // A weighed line is its own weighing: another scan of the item is a new line.
        $key = $key !== false && ! empty($this->lines[$key]['weighed']) ? false : $key;

        if ($key !== false) {
            // One more unit; a fractional quantity (2.5) keeps its fraction.
            $this->lines[$key]['quantity'] = round((float) $this->lines[$key]['quantity'] + 1, 6);

            return null;
        }

        $this->lines[] = $this->newLine($product, (string) Str::ulid());

        return null;
    }

    /**
     * A new line of one unit of the product.
     *
     * @return array{row_id: string, product_id: string, quantity: int, code: ?string, name: string, unit_id: ?string}
     */
    protected function newLine(Product $product, string $rowId): array
    {
        return [
            'row_id' => $rowId,
            'product_id' => (string) $product->id,
            'quantity' => 1,
            'code' => $product->getAttribute('code'),
            // A variant says which one it is ("Shirt · Colour: Red · Size: M").
            'name' => $product->getAttribute('parent_id') && $product->getAttribute('variant_items')
                ? $product->getAttribute('name').' · '.app(VariantLabels::class)->for($product)
                : (string) $product->getAttribute('name'),
            // The office's "Sell in" unit of the item, else its own unit.
            'unit_id' => app(UnitConversion::class)->defaultSaleUnitId($product),
        ];
    }

    /**
     * The dish the last add put on a line of its own: its add-ons are picked next (KitchenDesk::addonPicker()).
     */
    public function askedForAddons(): ?string
    {
        return $this->askedAddonsOf;
    }

    /**
     * Whether a line may take one more of the same item (WithTerminalAddons::mayJoinLine()): never a dish with add-ons
     * or a note, nor an add-on.
     *
     * @param  array<string, mixed>  $line
     */
    protected function mayJoinLine(array $line): bool
    {
        if (filled($line['parent_row_id'] ?? null) || filled($line['kitchen_note'] ?? null)) {
            return false;
        }

        return ! collect($this->lines)->contains(fn (array $other) => ($other['parent_row_id'] ?? null) === $line['row_id']);
    }

    /**
     * What the kitchen already has of a line (0 off a restaurant's bill).
     *
     * @param  array<string, mixed>  $line
     */
    public static function kitchenSentOf(array $line): float
    {
        return (float) ($line['kitchen_sent'] ?? 0);
    }

    /**
     * The same desk for a restaurant's sale: dine-in or takeaway, the open table whose bill it is (`bill_id`,
     * `table_id`, `name`, `opened_by`, `opened_at`, `guest_count`) and the split bill a share comes from (`source_id`,
     * `taken`, `bill_discount`, `bill_charge`, `group_id`, `table_name`). A table's bill and a share are dine-in.
     *
     * @param  array<string, mixed>|null  $table
     * @param  array<string, mixed>|null  $share
     */
    public function withRestaurant(?string $saleMode, ?array $table = null, ?array $share = null): self
    {
        $mode = in_array($saleMode, ['dine-in', 'takeaway'], true) ? $saleMode : null;

        $this->restaurant = [
            'sale_mode' => $table !== null || $share !== null ? 'dine-in' : $mode,
            'table' => $table,
            'share' => $share,
        ];

        return $this;
    }

    /**
     * The same desk for a resumed held order: completing it makes the held order itself the sale, with its number (the
     * kitchen's ticket and the receipt say the same one).
     */
    public function withHeldOrder(?string $heldOrderId): self
    {
        $this->heldOrderId = blank($heldOrderId) ? null : $heldOrderId;

        return $this;
    }

    /**
     * @return array{sale_mode: ?string, table: ?array<string, mixed>, share: ?array<string, mixed>}
     */
    public function restaurant(): array
    {
        return $this->restaurant;
    }

    /**
     * A scale label (WithTerminalItems::addWeighedLine()): a line of its own (every weighing is one) with the weight as
     * quantity, or the quantity the printed price buys at the customer's price.
     *
     * @param  array{item_code: string, quantity: ?float, price: ?float}  $scale
     */
    protected function addWeighed(array $scale, string $code): ?string
    {
        $this->askedVariantOf = null;
        $this->askedSerialsOf = null;
        $product = Product::active()->whereIn('products.code', ScaleBarcode::itemCodes($scale['item_code']))->first();

        if (! $product) {
            return __('till.scale_no_product', ['code' => $code, 'item' => $scale['item_code']]);
        }

        $name = Str::limit((string) $product->getAttribute('name'), 40);

        if ($product->getAttribute('is_has_variation') || $product->isSerialTracked()) {
            return __('till.scale_not_here', ['name' => $name]);
        }

        $quantity = $scale['quantity'];

        if ($quantity === null) {
            $unitPrice = (float) (app(SalePricing::class)->prices(collect([$product->id => $product]), $this->contactGroupId)[$product->id]['unit_with_vat'] ?? 0);

            if ($unitPrice <= 0) {
                return __('till.scale_no_price', ['name' => $name]);
            }

            $quantity = round((float) $scale['price'] / $unitPrice, 3);
        }

        $this->lines[] = [
            'row_id' => (string) Str::ulid(),
            'product_id' => (string) $product->id,
            'quantity' => $quantity,
            'code' => $product->getAttribute('code'),
            'name' => (string) $product->getAttribute('name'),
            'unit_id' => $product->unit_id ? (string) $product->unit_id : null,
            'weighed' => true,
        ];

        return null;
    }

    /**
     * The serial-numbered line the last add was for: its serial numbers are entered next. Null when the last add
     * was not for one.
     */
    public function askedForSerials(): ?string
    {
        return $this->askedSerialsOf;
    }

    /**
     * Whether a line is sold unit by unit with serial numbers.
     */
    public function isSerialLine(string $rowId): bool
    {
        return $this->serialKey($rowId) !== null;
    }

    /**
     * Add every serial of an entry (one scan, a typed number or a pasted list, split the PC's way) to a serial line
     * (WithTerminalSerials::addSerials()). Each new serial is checked with the office when online, else marked "Not
     * checked – offline". Answers why serials were not added (one sentence each: already on this sale, too long).
     *
     * @return list<string>
     */
    public function addSerials(string $rowId, string $input): array
    {
        $key = $this->serialKey($rowId);

        if ($key === null) {
            return [];
        }

        $refused = [];
        $desk = app(SerialDesk::class);

        foreach (SerialNumbers::split($input) as $serial) {
            if ($problem = $desk->problem($this->lines, (string) $this->lines[$key]['product_id'], $serial)) {
                $refused[] = $problem;

                continue;
            }

            $this->appendSerial($key, $serial, $desk->noteFor((string) $this->lines[$key]['product_id'], $serial));
        }

        return $refused;
    }

    /**
     * Take one serial (by its place on the line) off a serial line; the quantity follows.
     */
    public function removeSerial(string $rowId, int $index): void
    {
        $key = $this->serialKey($rowId);

        if ($key === null || ! isset($this->lines[$key]['serials'][$index])) {
            return;
        }

        $serials = $this->lines[$key]['serials'];
        $notes = $this->lines[$key]['serial_notes'] ?? [];
        array_splice($serials, $index, 1);
        array_splice($notes, $index, 1);

        $this->setLineSerials($key, $serials, $notes);
    }

    public function removeAllSerials(string $rowId): void
    {
        $key = $this->serialKey($rowId);

        if ($key !== null) {
            $this->setLineSerials($key, [], []);
        }
    }

    /**
     * The first serial line without one serial number per unit, with the sentence that stops the sale
     * (WithTerminalSerials::assertSerialsComplete()); null when every serial line is complete.
     *
     * @return array{row_id: string, message: string}|null
     */
    public function serialsMissing(): ?array
    {
        foreach ($this->lines as $line) {
            if (empty($line['is_serial'])) {
                continue;
            }

            $count = count($line['serials'] ?? []);

            if ($count === 0 || abs((float) $line['quantity'] - $count) > 0.000001) {
                return ['row_id' => (string) $line['row_id'], 'message' => __('till.serials_needed', ['name' => $line['name']])];
            }
        }

        return null;
    }

    /**
     * A scanned code the till does not know as a product, when the office says it is the serial of a serial-numbered
     * product on sale (WithTerminalSerials::addScannedSerial()): that product's line takes the serial and asks for the
     * rest. `$said` is why the serial was not added (already on this sale), else null. False when it is no serial.
     */
    protected function addScannedSerial(string $code, ?string &$said): bool
    {
        $said = null;
        $found = app(SerialDesk::class)->lookup($code);

        if ($found === null) {
            return false;
        }

        $this->askedVariantOf = null;
        $rowId = $this->serialLineFor($found['product']);
        $this->askedSerialsOf = $rowId;
        $said = app(SerialDesk::class)->problem($this->lines, (string) $found['product']->id, $code);

        if ($said === null) {
            $this->appendSerial((int) $this->serialKey($rowId), $code, $found['note']);
        }

        return true;
    }

    /**
     * The line of a serial-numbered product, added (without serials yet) when it is not on the cart
     * (WithTerminalSerials::serialRowFor()). Answers its row id.
     */
    protected function serialLineFor(Product $product): string
    {
        $line = collect($this->lines)->first(fn (array $line) => (string) $line['product_id'] === (string) $product->id);

        if ($line !== null) {
            return (string) $line['row_id'];
        }

        $rowId = (string) Str::ulid();

        $this->lines[] = [
            'row_id' => $rowId,
            'product_id' => (string) $product->id,
            'quantity' => 0,
            'code' => $product->getAttribute('code'),
            'name' => $product->getAttribute('parent_id') && $product->getAttribute('variant_items')
                ? $product->getAttribute('name').' · '.app(VariantLabels::class)->for($product)
                : (string) $product->getAttribute('name'),
            // Serial-numbered items sell only in their own unit.
            'unit_id' => $product->unit_id ? (string) $product->unit_id : null,
            'is_serial' => true,
            'serials' => [],
            'serial_notes' => [],
        ];

        return $rowId;
    }

    protected function serialKey(string $rowId): ?int
    {
        foreach ($this->lines as $key => $line) {
            if ($line['row_id'] === $rowId && ! empty($line['is_serial'])) {
                return $key;
            }
        }

        return null;
    }

    protected function appendSerial(int $key, string $serial, ?string $note): void
    {
        $this->setLineSerials(
            $key,
            [...($this->lines[$key]['serials'] ?? []), $serial],
            [...($this->lines[$key]['serial_notes'] ?? []), $note],
        );
    }

    /**
     * Keep the line's serials, their warnings and its quantity (one unit per serial) together.
     *
     * @param  list<string>  $serials
     * @param  list<?string>  $notes
     */
    protected function setLineSerials(int $key, array $serials, array $notes): void
    {
        $serials = array_values($serials);
        $this->lines[$key]['serials'] = $serials;
        $this->lines[$key]['serial_notes'] = array_pad(array_slice(array_values($notes), 0, count($serials)), count($serials), null);
        $this->lines[$key]['quantity'] = count($serials);
    }

    /**
     * A new quantity for a line; 0 or less removes it. A serial line's quantity follows its serials: it is never set.
     */
    public function setQuantity(string $rowId, float $quantity): void
    {
        $line = collect($this->lines)->firstWhere('row_id', $rowId);

        // Less than the kitchen already has: only the Kitchen desk takes it off, with a CANCEL ticket.
        if ($line !== null && $quantity < self::kitchenSentOf($line) - 0.000001) {
            return;
        }

        if ($quantity <= 0) {
            $this->remove($rowId);

            return;
        }

        foreach ($this->lines as $key => $line) {
            if ($line['row_id'] === $rowId && empty($line['is_serial'])) {
                $this->lines[$key]['quantity'] = round($quantity, 6);
            }
        }

        // A dish's add-ons follow its quantity (WithTerminalAddons::syncAddonQuantities()).
        foreach ($this->lines as $key => $line) {
            if (($line['parent_row_id'] ?? null) === $rowId) {
                $this->lines[$key]['quantity'] = round($quantity * (float) ($line['addon_per'] ?? 1), 6);
            }
        }
    }

    public function change(string $rowId, float $by): void
    {
        $line = collect($this->lines)->firstWhere('row_id', $rowId);

        if ($line !== null) {
            $this->setQuantity($rowId, (float) $line['quantity'] + $by);
        }
    }

    /**
     * Take a line off, with its add-ons. A line the kitchen already has stays: the Kitchen desk takes it off.
     */
    public function remove(string $rowId): void
    {
        $line = collect($this->lines)->firstWhere('row_id', $rowId);

        if ($line !== null && self::kitchenSentOf($line) > 0) {
            return;
        }

        $this->lines = array_values(array_filter($this->lines, fn (array $line) => $line['row_id'] !== $rowId && ($line['parent_row_id'] ?? null) !== $rowId));
    }

    /**
     * A quantity typed for a line (Bangla digits too; a weight keeps its fraction). Answers why not, or null when set
     * (WithTerminalItems::updatedItemRows(): a quantity must be more than 0; removing is {@see self::removeWithReason()}).
     */
    public function typeQuantity(string $rowId, string $typed): ?string
    {
        $typed = trim(numberBnToEn($typed));

        if (! is_numeric($typed) || (float) $typed <= 0) {
            return __('till.quantity_more_than_zero');
        }

        if ((float) $typed > self::MAX_QUANTITY) {
            return self::sizeProblem([$typed]);
        }

        $this->setQuantity($rowId, (float) $typed);

        return null;
    }

    /**
     * Sell a line in another unit (WithTerminalItems::keepSellableUnit()): a unit the item does not sell in goes back
     * to the item's own unit. A changed price was for the old unit, so the line goes back to its own price.
     */
    public function setUnit(string $rowId, ?string $unitId): void
    {
        foreach ($this->lines as $key => $line) {
            if ($line['row_id'] !== $rowId) {
                continue;
            }

            $product = Product::withTrashed()->find($line['product_id']);

            if (! $product) {
                return;
            }

            $this->lines[$key]['unit_id'] = blank($unitId) || $product->sellsInOwnUnitOnly() || app(UnitConversion::class)->ratio($product, (string) $unitId) === null
                ? ($product->unit_id ? (string) $product->unit_id : null)
                : (string) $unitId;
            unset($this->lines[$key]['price_change']);
        }
    }

    /**
     * The reasons a line can be removed, as kept in the audit trail, with the words the cashier sees.
     *
     * @return array<string, string>
     */
    public static function voidReasons(): array
    {
        $words = ['void_changed_mind', 'void_wrong_item', 'void_price_check', 'void_damaged', 'void_other'];

        return array_combine(self::VOID_REASONS, array_map(fn (string $key) => __('till.'.$key), $words));
    }

    /**
     * Remove a line with one of {@see self::VOID_REASONS} (WithTerminalItems::removeItemRow()), kept in the audit
     * trail (`void_line`) in the cashier's name. Answers why not, or null when removed.
     */
    public function removeWithReason(string $rowId, ?string $reason, ?string $cashierId = null): ?string
    {
        if (! in_array($reason, self::VOID_REASONS, true)) {
            return __('till.void_reason_needed');
        }

        $line = collect($this->lines)->firstWhere('row_id', $rowId);

        if ($line === null) {
            return null;
        }

        // The kitchen has it: a CANCEL ticket with the `void` right (KitchenDesk::takeOff()).
        if (self::kitchenSentOf($line) > 0) {
            return __('till.kitchen_void_needed');
        }

        AuditTrail::record('void_line', [
            'product_id' => $line['product_id'] ?? null,
            'product' => $line['name'] ?? null,
            'quantity' => $line['quantity'] ?? null,
        ], $reason, userId: blank($cashierId) ? null : $cashierId);

        $this->remove($rowId);

        return null;
    }

    /**
     * A new unit price (VAT included) for a line, with the reason (WithTerminalItems::changeLine()): the change to be
     * approved, for the line's product. It needs the `price_override` right or a manager's PIN (the Approval desk);
     * then {@see self::applyPriceChange()} keeps it. A line takes no manual discount (owner 2026-11-10).
     *
     * @return array{type: string, unit_with_vat: float, server_with_vat: float, input: string, reason: string}
     *
     * @throws SaleRefused
     */
    public function priceChangeFor(string $rowId, mixed $price, ?string $reason): array
    {
        $line = $this->pricedLine($rowId);

        if ($line === null) {
            throw new SaleRefused(__('till.line_gone'));
        }

        $price = is_string($price) ? trim(numberBnToEn($price)) : $price;

        if (! is_numeric($price) || (float) $price < 0) {
            throw new SaleRefused(__('till.price_change_number'));
        }

        if ((float) $price > self::MAX_AMOUNT) {
            throw new SaleRefused(__('till.amount_too_large'));
        }

        $reason = filled($reason) ? mb_substr(trim((string) $reason), 0, 191) : null;

        if ($reason === null) {
            throw new SaleRefused(__('till.price_change_reason'));
        }

        return ['type' => 'override', 'unit_with_vat' => round((float) $price, 6), 'server_with_vat' => (float) $line['server_price_with_vat'], 'input' => (string) $price, 'reason' => $reason];
    }

    /**
     * Keep an approved new price on its line (WithTerminalItems::doChangeLine()), with who approved it (null: the
     * cashier alone), in the audit trail too (`price_override`). It goes to the line it was asked for while that line
     * still holds the same product; a line removed since gets nothing. Answers whether it was kept.
     *
     * @param  array<string, mixed>  $change
     */
    public function applyPriceChange(string $rowId, string $productId, array $change, ?string $approvedBy, ?string $cashierId = null): bool
    {
        foreach ($this->lines as $key => $line) {
            if ($line['row_id'] !== $rowId || (string) $line['product_id'] !== $productId) {
                continue;
            }

            $change = [...$change, 'approved_by' => $approvedBy];
            $this->lines[$key]['price_change'] = $change;

            AuditTrail::record(($change['type'] ?? '') === 'discount' ? 'line_discount' : 'price_override', [
                'product_id' => $line['product_id'],
                'product' => $line['name'] ?? null,
                'from' => $change['server_with_vat'] ?? null,
                'to' => $change['unit_with_vat'] ?? null,
                'quantity' => $line['quantity'] ?? null,
                'input' => $change['input'] ?? null,
            ], $change['reason'] ?? null, approvedBy: $approvedBy, userId: blank($cashierId) ? null : $cashierId);

            return true;
        }

        return false;
    }

    /**
     * Put a line back at its own price.
     */
    public function forgetPriceChange(string $rowId): void
    {
        foreach ($this->lines as $key => $line) {
            if ($line['row_id'] === $rowId) {
                unset($this->lines[$key]['price_change']);
            }
        }
    }

    /**
     * One line as {@see self::pricedLines()} prices it, or null when the cart has no such line.
     *
     * @return array<string, mixed>|null
     */
    public function pricedLine(string $rowId): ?array
    {
        return collect($this->pricedLines())->firstWhere('row_id', $rowId);
    }

    /**
     * Price check (WithTerminalItems::checkPrice()): what a scanned or typed code costs this customer, the units it
     * sells in and what is left of it, without adding it. A scale label checks its item.
     *
     * @return array{product_id: string, name: string, code: string, price: float, unit: string, stock: ?array{text: string, short: bool, low: bool}, variation: bool, units: list<array{id: string, name: string, price: float}>}
     *
     * @throws SaleRefused
     */
    public function priceCheck(string $code): array
    {
        $code = trim($code);
        $scale = $code === '' ? null : ScaleBarcode::parse($code);
        $product = ($code === '' ? null : Product::findByScanCode($code))
            ?? ($scale ? Product::active()->whereIn('products.code', ScaleBarcode::itemCodes($scale['item_code']))->first() : null);

        if (! $product) {
            throw new SaleRefused(__('till.no_product_with_code', ['code' => Str::limit($code, 40)]));
        }

        return $this->priceCheckResult($product);
    }

    /**
     * Price check of a product tile.
     *
     * @return array{product_id: string, name: string, code: string, price: float, unit: string, stock: ?array{text: string, short: bool, low: bool}, variation: bool, units: list<array{id: string, name: string, price: float}>}
     *
     * @throws SaleRefused
     */
    public function priceCheckOf(string $productId): array
    {
        $product = Product::active()->find($productId);

        if (! $product) {
            throw new SaleRefused(__('till.not_on_sale'));
        }

        return $this->priceCheckResult($product);
    }

    /**
     * @return array{product_id: string, name: string, code: string, price: float, unit: string, stock: ?array{text: string, short: bool, low: bool}, variation: bool, units: list<array{id: string, name: string, price: float}>}
     */
    protected function priceCheckResult(Product $product): array
    {
        $price = app(SalePricing::class)->prices(collect([$product->id => $product]), $this->contactGroupId)[$product->id] ?? null;
        $unitWithVat = (float) ($price['unit_with_vat'] ?? $product->net_sale_price);
        $units = app(UnitConversion::class);

        // The other units it sells in, each at its own price (a box of 12 costs what the office set, else 12 pieces).
        $otherUnits = collect($units->choicesFor($product))
            ->reject(fn (array $choice) => $choice['id'] === (string) $product->unit_id)
            ->map(fn (array $choice) => [
                'id' => $choice['id'],
                'name' => $choice['name'],
                'price' => round($unitWithVat * ($units->priceFactor($product, $choice['id'], (float) ($price['sale_price'] ?? 0)) ?? $choice['ratio']), 2),
            ])->values()->all();

        return [
            'product_id' => (string) $product->id,
            'name' => (string) $product->getAttribute('name'),
            'code' => (string) $product->code,
            'price' => round($unitWithVat, 2),
            'unit' => $units->nameOf($product->unit_id ? (string) $product->unit_id : null),
            'stock' => self::stockNote(app(StockAvailability::class)->forProduct($product), 0),
            'variation' => (bool) $product->getAttribute('is_has_variation'),
            'units' => $otherUnits,
        ];
    }

    /**
     * What a line or a tile shows about stock (WithTerminalItems::stockNote()): `text` ("12 in stock", "Kit: 2 ready +
     * 3 from parts"), `short` when the cart takes more than is left of an item that may not be sold without stock (a
     * warning only: the office checks the sale), `low` at the low-stock level; null when its stock is not counted here.
     *
     * @param  array{available: float, ready: float, buildable: ?float, is_kit: bool, low: bool, sells_without_stock: bool}|null  $availability
     * @return array{text: string, short: bool, low: bool}|null
     */
    public static function stockNote(?array $availability, float $cartQuantity): ?array
    {
        if ($availability === null) {
            return null;
        }

        $available = $availability['available'];
        $text = $availability['is_kit']
            ? __('till.stock_kit', ['ready' => TillNumbers::digits(StockAvailability::quantityText($availability['ready'])), 'parts' => TillNumbers::digits(StockAvailability::quantityText((float) $availability['buildable']))])
            : ($available > 0 ? __('till.stock_in', ['count' => TillNumbers::digits(StockAvailability::quantityText($available))]) : __('till.stock_out'));

        return [
            'text' => $text,
            'short' => ! $availability['sells_without_stock'] && $cartQuantity > max(0.0, $available) + 0.000001,
            'low' => $availability['low'],
        ];
    }

    /**
     * The lines priced like the ERP prices the sale (WithTerminalItems::item_rows_computed()): `net_sale_price` one unit
     * with VAT (a new price when the line has one), `server_price_with_vat` its own price, `price` as the calculation
     * takes it, `with_vat_subtotal` the line as shown, `unit_choices` the units it sells in, `stock` the item's
     * availability and `stock_note` what the line shows about it (with the warning when the cart takes more).
     *
     * @return list<array<string, mixed>>
     */
    public function pricedLines(): array
    {
        $productIds = collect($this->lines)->pluck('product_id')->map(fn ($id) => (string) $id)->unique()->values()->all();
        $products = $productIds === [] ? collect() : Product::withTrashed()->whereIn('products.id', $productIds)->get()->keyBy('id');
        $prices = app(SalePricing::class)->prices($products, $this->contactGroupId);
        $units = app(UnitConversion::class);
        $stock = app(StockAvailability::class)->forProducts($products->values());

        $rows = collect($this->lines)->map(function (array $item) use ($prices, $products, $units, $stock) {
            $price = $prices[$item['product_id']] ?? ['unit_with_vat' => 0.0, 'price' => 0.0, 'vat_id' => null, 'vat_type' => null, 'vat_percentage' => 0.0];
            $quantity = is_numeric($item['quantity']) ? (float) $item['quantity'] : 0.0;
            $product = $products->get($item['product_id']);
            $unitId = filled($item['unit_id'] ?? null) ? (string) $item['unit_id'] : ($product?->unit_id ? (string) $product->unit_id : null);
            $ratio = $product ? $units->ratio($product, $unitId) : 1.0;

            // A unit that no longer converts (changed at the office since) falls back to the item's own unit.
            if ($ratio === null) {
                $unitId = $product->unit_id ? (string) $product->unit_id : null;
                $ratio = 1.0;
            }

            $isOtherUnit = $product && $unitId !== null && $unitId !== (string) $product->unit_id;
            $forQuantity = SalePricing::forQuantity($price, $quantity * $ratio);
            $priceFactor = $product && $isOtherUnit ? ($units->priceFactor($product, $unitId, (float) ($price['sale_price'] ?? 0)) ?? $ratio) : $ratio;
            $unitWithVat = round($forQuantity['unit_with_vat'] * $priceFactor, 6);
            $serverWithVat = $unitWithVat;
            $exPrice = round($forQuantity['price'] * $priceFactor, 6);
            $change = is_array($item['price_change'] ?? null) ? $item['price_change'] : null;

            // A line discount or price change (applyPriceChange()): the price as the ERP takes it moves with it. A
            // discount keeps its share off the line's current price, so it follows a change of customer group; a new
            // price stays.
            if ($change !== null && $serverWithVat > 0) {
                if (($change['type'] ?? '') === 'discount' && (float) ($change['server_with_vat'] ?? 0) > 0) {
                    $unitWithVat = round($serverWithVat * (float) $change['unit_with_vat'] / (float) $change['server_with_vat'], 6);
                    $change = [...$change, 'unit_with_vat' => $unitWithVat, 'server_with_vat' => $serverWithVat];
                } else {
                    $unitWithVat = round((float) $change['unit_with_vat'], 6);
                }

                $exPrice = round($exPrice * $unitWithVat / $serverWithVat, 6);
            } elseif ($change !== null && ($change['type'] ?? '') === 'override') {
                // An item without a price (0 at the office) takes the new price as it is; a rate added on top is taken
                // out of it the way the ERP adds it.
                $unitWithVat = round((float) $change['unit_with_vat'], 6);
                $exPrice = (int) $price['vat_type'] === Vat::EXCLUSIVE && (float) $price['vat_percentage'] > 0
                    ? round($unitWithVat / (1 + (float) $price['vat_percentage'] / 100), 6)
                    : $unitWithVat;
            }

            return array_merge($item, [
                'unit_id' => $unitId,
                'unit_ratio' => $ratio,
                'unit_label' => $isOtherUnit ? $units->nameOf($unitId) : '',
                'unit_choices' => $product ? $units->choicesFor($product) : [],
                'base_quantity' => round($quantity * $ratio, 6),
                'net_sale_price' => $unitWithVat,
                'server_price_with_vat' => $serverWithVat,
                'price_change' => $change,
                'price' => $exPrice,
                'vat_id' => $price['vat_id'],
                'vat_type' => $price['vat_type'],
                'vat_percentage' => $price['vat_percentage'],
                'with_vat_subtotal' => round($quantity * $unitWithVat, 2),
                'stock' => $stock[$item['product_id']] ?? null,
            ]);
        });

        // What the cart takes of each item, in its own unit, against what is left in stock.
        $cartQuantities = $rows->groupBy('product_id')->map(fn ($lines) => (float) $lines->sum('base_quantity'));

        return $rows->map(fn (array $item) => array_merge($item, [
            'stock_note' => self::stockNote($item['stock'], (float) ($cartQuantities[$item['product_id']] ?? 0)),
        ]))->values()->all();
    }

    /**
     * The sale's amounts worked out exactly like the ERP ({@see OrderCalculator}), with the order discount (while it
     * is a valid amount or percent) and the additional charge (WithTerminalItems::order_amounts()).
     *
     * @param  list<array<string, mixed>>|null  $pricedLines
     * @return array{lines: array<int|string, array<string, mixed>>, subtotal: float, discount_amount: float, vat_amount: float, charges: float, charge_vat_amount: float, charge_vat_included: float, net_amount: float}
     */
    public function amounts(?array $pricedLines = null): array
    {
        $lines = collect($pricedLines ?? $this->pricedLines())->map(fn (array $item) => [
            'quantity' => is_numeric($item['quantity'] ?? null) ? (float) $item['quantity'] : 0.0,
            'price' => $item['price'],
            'vat_type' => $item['vat_type'],
            'vat_percentage' => $item['vat_percentage'],
        ])->all();

        $charges = is_numeric($this->order['additional_charge'] ?? null) ? (float) $this->order['additional_charge'] : 0.0;

        // The coupon's discount after the cashier's own, as the office works it out (CouponCode::amounts()).
        return CouponCode::amounts($lines, $this->validDiscount(), $charges, $this->couponCheck());
    }

    /**
     * The same desk with the order extras a face kept ({@see self::order()}); unknown keys are left out.
     *
     * @param  array<string, mixed>  $order
     */
    public function withOrder(array $order): self
    {
        $this->order = [...self::NO_EXTRAS, ...array_intersect_key($order, self::NO_EXTRAS)];

        return $this;
    }

    /**
     * The order extras, for the face to keep between taps.
     *
     * @return array{discount: ?string, discount_approved_for: ?string, discount_approved_by: ?string, discount_approved_percent: ?float, additional_charge: ?float, additional_charge_details: ?string, note: ?string}
     */
    public function order(): array
    {
        return $this->order;
    }

    /**
     * Why an order discount can not be used, leaving the cashier's limit aside (Terminal::discountError()): an amount
     * (50) between 0 and the subtotal without VAT, or a percent (10%) between 0 and 100. Null when it is fine or empty.
     */
    public function discountProblem(?string $discount): ?string
    {
        $discount = trim(numberBnToEn((string) $discount));

        if ($discount === '') {
            return null;
        }

        $isPercent = str_ends_with($discount, '%');
        $value = $isPercent ? rtrim($discount, '% ') : $discount;

        if (! is_numeric($value)) {
            return __('till.discount_format');
        }

        if ($isPercent && ((float) $value < 0 || (float) $value > 100)) {
            return __('till.discount_percent_range');
        }

        $subtotal = $this->amounts()['subtotal'];

        if (! $isPercent && ((float) $value < 0 || (float) $value > $subtotal)) {
            return __('till.discount_amount_range', ['subtotal' => numberFormat($subtotal, true)]);
        }

        return null;
    }

    /**
     * The order discount as a percent of the subtotal (Terminal::discountPercent()), or null when it is not a number.
     */
    public function discountPercent(?string $discount): ?float
    {
        $discount = trim(numberBnToEn((string) $discount));
        $isPercent = str_ends_with($discount, '%');
        $value = $isPercent ? rtrim($discount, '% ') : $discount;

        if (! is_numeric($value)) {
            return null;
        }

        $subtotal = $this->amounts()['subtotal'];

        return $isPercent ? (float) $value : ($subtotal > 0 ? (float) $value / $subtotal * 100 : 0.0);
    }

    /**
     * The percent a manager must approve when the discount is over the cashier's own limit and was not approved for
     * exactly this discount (Terminal::discountIsAllowed()); null when the cashier may give it.
     */
    public function discountNeedsApproval(?string $discount, ?string $cashierId): ?float
    {
        $discount = trim(numberBnToEn((string) $discount));

        if ($discount === '' || $this->discountIsApproved($discount)) {
            return null;
        }

        $percent = $this->discountPercent($discount);

        return $percent === null || $this->cashierMay(null, $cashierId, $percent) ? null : $percent;
    }

    /**
     * Why the discount can not be used, the cashier's limit included (Terminal::discountError()), or null.
     */
    public function discountError(?string $discount, ?string $cashierId): ?string
    {
        if ($problem = $this->discountProblem($discount)) {
            return $problem;
        }

        if ($this->discountNeedsApproval($discount, $cashierId) === null) {
            return null;
        }

        $limit = blank($cashierId) ? null : app(StaffDirectory::class)->discountLimit(User::query()->find($cashierId));

        return $limit > 0 ? __('till.discount_over_limit', ['limit' => $limit]) : __('till.discount_not_allowed');
    }

    /**
     * Give the order discount (empty takes it off): an amount (50) or a percent (10%), Bangla digits too. Over the
     * cashier's limit it needs `$approvedBy`, the manager the Approval desk accepted for its percent
     * (Terminal::doApproveOrderDiscount()); their approval is kept for exactly this discount, and in the audit trail
     * (`order_discount`).
     *
     * @throws SaleRefused
     */
    public function setDiscount(?string $discount, ?string $cashierId, ?string $approvedBy = null): void
    {
        $discount = trim(numberBnToEn((string) $discount));

        if ($problem = $this->discountProblem($discount)) {
            throw new SaleRefused($problem);
        }

        if ($discount === '') {
            $this->order = [...$this->order, 'discount' => null, 'discount_approved_for' => null, 'discount_approved_by' => null, 'discount_approved_percent' => null];

            return;
        }

        if (blank($approvedBy)) {
            if ($error = $this->discountError($discount, $cashierId)) {
                throw new SaleRefused($error);
            }

            $this->order['discount'] = $discount;

            return;
        }

        $percent = $this->discountPercent($discount);
        $this->order = [...$this->order, 'discount' => $discount, 'discount_approved_for' => $discount, 'discount_approved_by' => $approvedBy, 'discount_approved_percent' => $percent];

        AuditTrail::record('order_discount', ['discount' => $discount, 'percent' => $percent], approvedBy: $approvedBy, userId: blank($cashierId) ? null : $cashierId);
    }

    /**
     * The additional charge on the order (a delivery, a packing; empty for none) and what it is for
     * (Terminal::salesValidation(): an amount, not below 0).
     *
     * @throws SaleRefused
     */
    public function setCharge(mixed $amount, ?string $details = null): void
    {
        $amount = is_string($amount) ? trim(numberBnToEn($amount)) : $amount;

        if ($amount === null || $amount === '') {
            $amount = null;
        } elseif (! is_numeric($amount)) {
            throw new SaleRefused(__('till.charge_number'));
        } elseif ((float) $amount < 0) {
            throw new SaleRefused(__('till.charge_not_negative'));
        } elseif ((float) $amount > self::MAX_AMOUNT) {
            throw new SaleRefused(__('till.amount_too_large'));
        }

        $details = trim((string) $details);
        $this->order['additional_charge'] = $amount === null || (float) $amount == 0.0 ? null : round((float) $amount, 2);
        $this->order['additional_charge_details'] = $details === '' ? null : mb_substr($details, 0, 191);
    }

    /**
     * The order's note (on the receipt and at the office); empty for none.
     */
    public function setNote(?string $note): void
    {
        $note = trim((string) $note);
        $this->order['note'] = $note === '' ? null : mb_substr($note, 0, self::MAX_NOTE);
    }

    /**
     * The affiliate code the cashier typed (Services\AffiliateCode), normalised; empty for none. Optional and never a
     * reason to stop the sale: the office links the sale to the affiliate or answers a warning.
     */
    public function setAffiliateCode(?string $code): void
    {
        $this->order['affiliate_code'] = AffiliateCode::normalize($code);
    }

    /**
     * The coupon the cashier typed (Services\CouponCode) and the office's answer for it ({@see CouponCode::check()}),
     * or none. Only a `found` answer for this very code takes a discount off; without an answer (offline) the code is
     * kept and sent with the sale. Never a reason to stop the sale.
     *
     * @param  array<string, mixed>|null  $check
     */
    public function setCoupon(?string $code, ?array $check = null): void
    {
        $code = CouponCode::normalize($code);
        $this->order['coupon_code'] = $code;
        $answered = $check['coupon_code'] ?? null;
        $this->order['coupon'] = $code !== null && $check !== null && ($answered === null || mb_strtolower((string) $answered) === mb_strtolower($code)) ? $check : null;
    }

    /**
     * The office's answer for the coupon typed, or null (no coupon, or not checked).
     *
     * @return array<string, mixed>|null
     */
    public function couponCheck(): ?array
    {
        return filled($this->order['coupon_code'] ?? null) && is_array($this->order['coupon'] ?? null) ? $this->order['coupon'] : null;
    }

    /**
     * The line the sale screen shows for the coupon ({@see CouponCode::message()}), or null without a coupon.
     *
     * @return array{tone: string, text: string}|null
     */
    public function couponMessage(): ?array
    {
        if (blank($this->order['coupon_code'] ?? null)) {
            return null;
        }

        return CouponCode::message($this->couponCheck() ?? ['code' => CouponCode::UNCHECKED, 'coupon_code' => $this->order['coupon_code']], $this->amounts());
    }

    /**
     * The discount as given, or none while it is not a valid amount or percent (WithTerminalItems::validDiscount()).
     */
    protected function validDiscount(): ?string
    {
        $discount = trim((string) ($this->order['discount'] ?? ''));

        if ($discount === '') {
            return null;
        }

        $value = str_ends_with($discount, '%') ? rtrim($discount, '% ') : $discount;

        return is_numeric($value) ? $discount : null;
    }

    /**
     * Whether a manager approved exactly this discount, and it is still no larger a share of the subtotal than when
     * they approved it (an amount discount on a cart that shrank since needs approval again).
     */
    protected function discountIsApproved(string $discount): bool
    {
        if (($this->order['discount_approved_for'] ?? null) === null || $this->order['discount_approved_for'] !== $discount) {
            return false;
        }

        $percent = $this->discountPercent($discount);
        $approved = $this->order['discount_approved_percent'] ?? null;

        return $percent !== null && $approved !== null && $percent <= (float) $approved + 0.0001;
    }

    /**
     * The sale is an exchange: the refund of this return pays it (its payment row from ReturnDesk::exchangeFor()).
     */
    public function withExchange(?string $returnId): self
    {
        $this->exchangeReturnId = blank($returnId) ? null : $returnId;

        return $this;
    }

    public function exchangeReturnId(): ?string
    {
        return $this->exchangeReturnId;
    }

    /**
     * Take a payment off (one added by mistake; WithTerminalPayment::removePaymentRow()). The exchange credit stays: it
     * is the refund of a return already made.
     *
     * @param  list<array<string, mixed>>  $payments
     * @return list<array<string, mixed>>
     *
     * @throws SaleRefused
     */
    public static function withoutPayment(array $payments, int $index): array
    {
        if (! empty($payments[$index]['exchange'])) {
            throw new SaleRefused(__('till.exchange_credit_stays'));
        }

        unset($payments[$index]);

        return array_values($payments);
    }

    /**
     * A part payment with a method (WithTerminalPayment::addPaymentRow()), added to the payments taken so far: more
     * than 0, and only cash may be more than is still due. Answers the payments with it.
     *
     * @param  list<array<string, mixed>>  $payments
     * @return list<array<string, mixed>>
     *
     * @throws SaleRefused
     */
    public function addPayment(array $payments, PaymentMethod $method, float $amount, ?string $ref = null, ?string $cardLast4 = null): array
    {
        if ($this->isEmpty()) {
            throw new SaleRefused(__('till.cart_empty'));
        }

        if (round($amount, 2) <= 0) {
            throw new SaleRefused(__('till.amount_more_than_zero'));
        }

        if ($amount > self::MAX_AMOUNT) {
            throw new SaleRefused(__('till.amount_too_large'));
        }

        $totalDue = $this->totals($payments, (string) $method->id)['total_due'];

        if ($totalDue <= 0) {
            throw new SaleRefused(__('till.nothing_left_to_pay'));
        }

        if (! $method->isCash() && round($amount, 2) - $totalDue > self::MONEY_EPSILON) {
            throw new SaleRefused(__('till.only_cash_more', ['method' => $method->getAttribute('name'), 'amount' => numberFormat($totalDue, true)]));
        }

        return [...array_values($payments), self::paymentRow($method, $amount, $ref, $cardLast4)];
    }

    /**
     * Pay what is still due, up to the customer's balance, from their store credit: their advance with the business
     * (WithTerminalPayment::useStoreCredit()). The office is asked online (it checks it again); no money moves, and
     * the sale is not cash rounded then. Answers the payments with it.
     *
     * @param  list<array<string, mixed>>  $payments
     * @return list<array<string, mixed>>
     *
     * @throws SaleRefused
     */
    public function useStoreCredit(array $payments): array
    {
        $contact = $this->creditContact();

        if ($contact === null) {
            throw new SaleRefused(__('till.store_credit_needs_customer'));
        }

        try {
            $response = (new ErpApiService)->customerCredit((string) $contact->getKey());
        } catch (Throwable) {
            $response = null;
        }

        if (! $response?->successful()) {
            throw new SaleRefused(__('till.store_credit_offline'));
        }

        // The same answer brings the customer's figures for the card and the credit limit.
        app(CustomerCredit::class)->remember($contact, $response);

        $available = round((float) $response->json('data.available'), 2);
        $used = round((float) collect($payments)->where('store_credit', true)->sum(fn (array $row) => (float) $row['amount']), 2);
        $amount = round(min(max(0.0, $available - $used), $this->totals($payments, null, paymentsOnly: true)['total_due']), 2);

        if ($amount <= 0) {
            throw new SaleRefused($available <= 0 ? __('till.store_credit_none') : __('till.store_credit_nothing_left'));
        }

        return [...array_values($payments), [
            'payment_method_id' => null,
            'ref' => 'Store credit',
            'card_last4' => null,
            'amount' => numberFormat($amount),
            'charge' => null,
            'charge_amount' => 0,
            'net_amount' => numberFormat($amount),
            'store_credit' => true,
        ]];
    }

    /**
     * The payments as the Pay screen lists them: each with its method's name ("Store credit" for store credit).
     *
     * @param  list<array<string, mixed>>  $payments
     * @return list<array{name: string, amount: float, store_credit: bool}>
     */
    public static function paymentList(array $payments): array
    {
        $names = PaymentMethod::query()->whereIn('id', collect($payments)->pluck('payment_method_id')->filter()->unique()->all())
            ->pluck('name', 'id');

        return array_values(array_map(fn (array $row) => [
            'name' => ! empty($row['exchange']) ? __('till.exchange_credit') : (! empty($row['store_credit']) ? __('till.store_credit') : (string) ($names[(string) ($row['payment_method_id'] ?? '')] ?? __('till.payment'))),
            'amount' => round((float) $row['amount'], 2),
            'store_credit' => ! empty($row['store_credit']),
        ], $payments));
    }

    /**
     * The order totals (Terminal::orderTotals()): the payments taken, and the method the cashier is about to pay with
     * for the cash rounding of what is still due (none with $paymentsOnly).
     *
     * A payment: `payment_method_id`, `amount`, and `charge_amount` and `store_credit` when it has them.
     *
     * @param  list<array<string, mixed>>  $payments
     * @param  list<array<string, mixed>>|null  $pricedLines  the lines of pricedLines(), when already worked out
     * @return array{total_quantity: int, total_subtotal: float, total_with_vat_subtotal: float, total_discount: float, total_additional_charge: float, total_charge_shown: float, total_vat_amount: float, total_rounding: float, total_net_price: float, total_paid: float, total_charge: float, total_due: float, total_pay_change: float}
     */
    public function totals(array $payments = [], ?string $pendingMethodId = null, bool $paymentsOnly = false, ?array $pricedLines = null): array
    {
        $pricedLines ??= $this->pricedLines();
        $itemRows = collect($pricedLines);
        $paymentRows = collect($payments);
        $amounts = $this->amounts($pricedLines);
        $total_paid = round($paymentRows->sum(fn ($row) => (float) $row['amount']), 2);
        $total_charge = round($paymentRows->sum(fn ($row) => (float) ($row['charge_amount'] ?? 0)), 2);
        $total_net_price = round($itemRows->sum(fn ($row) => (float) $row['with_vat_subtotal']), 2);

        $total_discount = $amounts['discount_amount'];
        $total_additional_charge = $amounts['charges'];
        $total_charge_shown = round($amounts['charges'] - $amounts['charge_vat_included'], 2);
        $total_rounding = $this->cashRoundingOf($amounts['net_amount'], $paymentRows, $total_paid, $paymentsOnly ? null : $pendingMethodId);
        $total_with_vat_subtotal = round($amounts['net_amount'] + $total_rounding, 2);
        $total_quantity = $itemRows->sum(fn ($row) => (int) $row['quantity']);
        $total_subtotal = $amounts['subtotal'];
        $total_vat_amount = $amounts['vat_amount'];

        $total_due = round($total_with_vat_subtotal - $total_paid, 2);

        if ($total_due < self::MONEY_EPSILON) {
            $total_due = 0.0;
        }

        $total_pay_change = round($total_paid - $total_with_vat_subtotal, 2);

        if ($total_pay_change < self::MONEY_EPSILON) {
            $total_pay_change = 0.0;
        }

        return compact(
            'total_quantity',
            'total_subtotal',
            'total_with_vat_subtotal',
            'total_discount',
            'total_additional_charge',
            'total_charge_shown',
            'total_vat_amount',
            'total_rounding',
            'total_net_price',
            'total_paid',
            'total_charge',
            'total_due',
            'total_pay_change'
        );
    }

    /**
     * The cash rounding of the total (Terminal::cashRoundingOf()): only while the business rounds, and only when every
     * payment, and the method about to pay what is still due, rounds cash and none is store credit.
     *
     * @param  Collection<int, array<string, mixed>>  $paymentRows
     */
    protected function cashRoundingOf(float $netAmount, Collection $paymentRows, float $paid, ?string $pendingMethodId): float
    {
        $step = CashRounding::step();

        if ($step <= 0 || $netAmount <= 0 || $paymentRows->contains(fn (array $row) => ! empty($row['store_credit']))) {
            return 0.0;
        }

        $rounding = CashRounding::amountFor($netAmount, $step);
        $methodIds = $paymentRows->map(fn (array $row) => (string) ($row['payment_method_id'] ?? ''));

        if (round($netAmount + $rounding - $paid, 2) > self::MONEY_EPSILON) {
            if (blank($pendingMethodId)) {
                return 0.0;
            }

            $methodIds->push((string) $pendingMethodId);
        }

        $methodIds = $methodIds->unique()->values();

        if ($methodIds->isEmpty() || $methodIds->contains('')) {
            return 0.0;
        }

        $methods = PaymentMethod::whereIn('id', $methodIds->all())->get();

        if ($methods->count() !== $methodIds->count() || ! $methods->every(fn (PaymentMethod $method) => $method->roundsCash())) {
            return 0.0;
        }

        return $rounding;
    }

    /**
     * Pay with one method and save the sale (Terminal::payAndComplete() then salesStore()): `$given` is what the
     * customer handed over; only cash may be more than is due (the change). `$cashierId` is the signed-in cashier's
     * user id (the sale's `created_by`). `$ref` is the payment's transaction ID or slip number and `$cardLast4` the
     * card's last four digits (both optional, as on the PC till; only four digits are kept, and only for a card).
     * `$payments` are the part payments taken before ({@see self::addPayment()}, {@see self::useStoreCredit()}): this
     * payment pays what they left. Actions\CompleteSale saves it in one transaction; a failed save charges nothing:
     * the exception goes up and the cart stays as it was.
     *
     * @param  list<array<string, mixed>>  $payments
     *
     * @throws SaleRefused when the cart is empty, a quantity is wrong or the money does not cover the sale
     */
    public function complete(PaymentMethod $method, float $given, ?string $cashierId = null, ?string $ref = null, ?string $cardLast4 = null, array $payments = []): Order
    {
        $this->assertSellable($cashierId, requireContact: true);

        $pricedLines = $this->pricedLines();
        $totalDue = $this->totals($payments, (string) $method->id, pricedLines: $pricedLines)['total_due'];

        if ($given <= 0) {
            throw new SaleRefused(__('till.amount_more_than_zero'));
        }

        // Only cash can be handed back as change: a card or mobile payment is never more than is due.
        if (! $method->isCash() && round($given, 2) - $totalDue > self::MONEY_EPSILON) {
            throw new SaleRefused(__('till.only_cash_more', ['method' => $method->getAttribute('name'), 'amount' => numberFormat($totalDue, true)]));
        }

        $payments = [...array_values($payments), self::paymentRow($method, $given, $ref, $cardLast4)];

        // Only the payments taken count once saved: a sale left due is never rounded.
        $totals = $this->totals($payments, null, paymentsOnly: true, pricedLines: $pricedLines);

        // A sale left owing is Baki (completeOnBaki()): it needs a customer and a due date.
        if ($totals['total_due'] > 0) {
            throw new SaleRefused(__('till.not_enough', ['amount' => numberFormat($totals['total_due'], true)]));
        }

        return $this->save($payments, $totals, $pricedLines, $cashierId);
    }

    /**
     * Save the sale when the payments taken already pay all of it (an exchange credit or store credit that covers
     * it): no more money is taken; change goes back only in cash.
     *
     * @param  list<array<string, mixed>>  $payments
     *
     * @throws SaleRefused
     */
    public function completePaid(?string $cashierId, array $payments): Order
    {
        $this->assertSellable($cashierId, requireContact: true);

        if ($payments === []) {
            throw new SaleRefused(__('till.amount_more_than_zero'));
        }

        $pricedLines = $this->pricedLines();
        $totals = $this->totals($payments, null, paymentsOnly: true, pricedLines: $pricedLines);

        if ($totals['total_due'] > 0) {
            throw new SaleRefused(__('till.not_enough', ['amount' => numberFormat($totals['total_due'], true)]));
        }

        return $this->save($payments, $totals, $pricedLines, $cashierId);
    }

    /**
     * The Baki figures of the sale with `$paidNow` paid in cash now and the part payments taken before: the total,
     * what is paid, what is left owing, what the customer owes before and after it, their credit limit, whether it
     * goes over, and the due date the sale gets by itself.
     *
     * @param  list<array<string, mixed>>|null  $pricedLines
     * @param  list<array<string, mixed>>  $payments
     * @return array{total: float, paid: float, due: float, owes_now: float, will_owe: float, limit: float, over_limit: bool, due_date: ?string}
     */
    public function bakiFigures(float $paidNow = 0.0, ?array $pricedLines = null, array $payments = []): array
    {
        $totals = $this->totals($payments, null, paymentsOnly: true, pricedLines: $pricedLines);
        $total = $totals['total_with_vat_subtotal'];
        $paid = round(max(0.0, $paidNow) + $totals['total_paid'], 2);
        $due = round(max(0.0, $total - $paid), 2);
        $due = $due < self::MONEY_EPSILON ? 0.0 : $due;
        $contact = $this->creditContact();
        $credit = app(CustomerCredit::class);
        $owesNow = $contact ? $credit->owed($contact) : 0.0;

        return [
            'total' => round($total, 2),
            'paid' => $paid,
            'due' => $due,
            'owes_now' => $owesNow,
            'will_owe' => round($owesNow + $due, 2),
            'limit' => $contact ? $credit->limit($contact) : 0.0,
            'over_limit' => $contact !== null && $credit->wouldExceed($contact, $due),
            // The customer's credit term when the office sends one (it does not yet), else 30 days.
            'due_date' => SaleDueDate::for($due, null, now()),
        ];
    }

    /**
     * Why the sale can not be left owing this much, or null: a customer is needed (not the walk-in customer), and over
     * the customer's credit limit the cashier needs the `credit_limit` right or a manager's approval (`$approvedBy`).
     */
    public function bakiProblem(float $due, ?string $cashierId = null, ?string $approvedBy = null): ?string
    {
        $contact = $this->creditContact();

        if ($contact === null) {
            return __('till.baki_needs_customer');
        }

        if ($this->creditApprovalNeeded($due, $cashierId) && blank($approvedBy)) {
            $credit = app(CustomerCredit::class);

            return __('till.baki_over_limit', [
                'name' => $contact->getAttribute('name'),
                'owed' => numberFormat($credit->owed($contact), true),
                'limit' => numberFormat($credit->limit($contact), true),
            ]);
        }

        return null;
    }

    /**
     * Whether leaving this much owing takes the customer over their credit limit while the cashier lacks the
     * `credit_limit` right: a manager approves it then (WithCustomerCredit::creditLimitAllows()).
     */
    public function creditApprovalNeeded(float $due, ?string $cashierId): bool
    {
        $contact = $this->creditContact();

        return $contact !== null && app(CustomerCredit::class)->wouldExceed($contact, $due) && ! $this->cashierMay(ApprovalDesk::CREDIT_LIMIT, $cashierId);
    }

    /**
     * What the manager is asked to approve: leaving this much owing over the customer's credit limit.
     */
    public function creditApprovalTitle(float $due): string
    {
        $contact = $this->creditContact();
        $credit = app(CustomerCredit::class);

        return __('till.approve_credit_limit', [
            'amount' => numberFormat($due, true),
            'name' => $contact?->getAttribute('name') ?? '',
            'owed' => numberFormat($contact ? $credit->owed($contact) : 0.0, true),
            'limit' => numberFormat($contact ? $credit->limit($contact) : 0.0, true),
        ]);
    }

    /**
     * Save the sale as Baki (a due sale): `$paidNow` paid in cash now (0 for nothing) after the part payments taken
     * before, the rest owed by the customer until `$dueDate` (`Y-m-d`, today or later). The cash part is a payment like
     * {@see self::complete()}'s; a sale paid in full is not Baki. Over the customer's credit limit it needs the
     * cashier's `credit_limit` right or `$creditApprovedBy`, the manager who approved it; either way the audit trail
     * keeps it (`credit_limit_over`).
     *
     * @param  list<array<string, mixed>>  $payments
     *
     * @throws SaleRefused
     */
    public function completeOnBaki(?PaymentMethod $cash, float $paidNow, ?string $dueDate, ?string $cashierId = null, array $payments = [], ?string $creditApprovedBy = null): Order
    {
        $this->assertSellable($cashierId, requireContact: false);

        if ($paidNow < 0) {
            throw new SaleRefused(__('till.amount_not_negative'));
        }

        if ($paidNow > 0 && $cash === null) {
            throw new SaleRefused(__('till.no_cash_method'));
        }

        $pricedLines = $this->pricedLines();
        $payments = [...array_values($payments), ...($paidNow > 0 ? [self::paymentRow($cash, $paidNow)] : [])];
        $totals = $this->totals($payments, null, paymentsOnly: true, pricedLines: $pricedLines);

        if ($totals['total_due'] <= 0) {
            throw new SaleRefused(__('till.baki_nothing_owed'));
        }

        if ($problem = $this->bakiProblem($totals['total_due'], $cashierId, $creditApprovedBy)) {
            throw new SaleRefused($problem);
        }

        $date = self::dueDateOf($dueDate);

        if ($date === null) {
            throw new SaleRefused(__('till.baki_due_date_required', ['amount' => numberFormat($totals['total_due'], true)]));
        }

        if ($date < now()->toDateString()) {
            throw new SaleRefused(__('till.baki_due_date_past'));
        }

        /** @var Contact $contact */
        $contact = $this->creditContact();
        $credit = app(CustomerCredit::class);
        $overLimit = $credit->wouldExceed($contact, $totals['total_due']);
        $owed = $credit->owed($contact);

        $order = $this->save($payments, $totals, $pricedLines, $cashierId, $date);

        // Over the limit by the cashier's own right or a manager's approval: kept in the audit trail, as
        // WithCustomerCredit does.
        if ($overLimit) {
            AuditTrail::record('credit_limit_over', [
                'due' => $totals['total_due'],
                'owed' => $owed,
                'limit' => $credit->limit($contact),
            ], orderCode: (string) $order->getAttribute('code'), approvedBy: blank($creditApprovedBy) ? null : $creditApprovedBy, userId: blank($cashierId) ? null : $cashierId);
        }

        return $order;
    }

    /**
     * What every sale needs before it is paid: lines, the till's number, a customer (the walk-in one at least), one
     * serial per unit of a serial line, quantities above 0, and a good order discount and charge.
     *
     * @throws SaleRefused
     */
    protected function assertSellable(?string $cashierId, bool $requireContact): void
    {
        if ($this->isEmpty()) {
            throw new SaleRefused(__('till.cart_empty'));
        }

        // Every sale names its till (the activation keeps it), so the ERP knows where it was made.
        if (blank(app(TillSettings::class)->get('desktop_pos_id'))) {
            throw new SaleRefused(__('till.no_terminal'));
        }

        // Every till sale names a customer; a shop sale names the walk-in customer the ERP sends with the pull.
        if ($requireContact && $this->contactId === null) {
            throw new SaleRefused(__('till.no_walk_in'));
        }

        // Every serial-numbered line needs one serial number per unit before the customer can pay.
        if ($missing = $this->serialsMissing()) {
            throw new SaleRefused($missing['message']);
        }

        foreach ($this->lines as $line) {
            if (! is_numeric($line['quantity']) || (float) $line['quantity'] <= 0) {
                throw new SaleRefused(__('till.quantity_more_than_zero'));
            }
        }

        if ($problem = self::sizeProblem(array_column($this->lines, 'quantity'), (float) $this->amounts()['net_amount'])) {
            throw new SaleRefused($problem);
        }

        // The order discount as the cashier may give it (or a manager approved), and the charge (Terminal::salesValidation()).
        if ($error = $this->discountError($this->order['discount'] ?? null, $cashierId)) {
            throw new SaleRefused($error);
        }

        $charge = $this->order['additional_charge'] ?? null;

        if ($charge !== null && (! is_numeric($charge) || (float) $charge < 0)) {
            throw new SaleRefused(__('till.charge_not_negative'));
        }
    }

    /**
     * Why a sale is too big for the office, or null: a barcode scanned into the quantity box makes a sale the office
     * refuses for ever. The PC till asks the same (Terminal::salesValidation()).
     *
     * @param  array<int, mixed>  $quantities  one per line
     */
    public static function sizeProblem(array $quantities, float $netAmount = 0.0): ?string
    {
        if (count($quantities) > self::MAX_LINES) {
            return __('till.too_many_lines', ['max' => self::MAX_LINES]);
        }

        foreach ($quantities as $quantity) {
            if ((float) $quantity > self::MAX_QUANTITY) {
                return __('till.quantity_too_large', ['max' => number_format(self::MAX_QUANTITY)]);
            }
        }

        return $netAmount > self::MAX_AMOUNT ? __('till.total_too_large') : null;
    }

    /**
     * Save the checked sale (Actions\CompleteSale) with its order extras. Every payment is more than 0, and change is
     * handed back only when cash was taken.
     *
     * @param  list<array<string, mixed>>  $payments
     * @param  array<string, mixed>  $totals
     * @param  list<array<string, mixed>>  $pricedLines
     *
     * @throws SaleRefused
     */
    protected function save(array $payments, array $totals, array $pricedLines, ?string $cashierId, ?string $dueDate = null): Order
    {
        foreach ($payments as $payment) {
            if ((float) ($payment['amount'] ?? 0) <= 0) {
                throw new SaleRefused(__('till.amount_more_than_zero'));
            }

            if ((float) $payment['amount'] > self::MAX_AMOUNT) {
                throw new SaleRefused(__('till.amount_too_large'));
            }
        }

        if ($totals['total_pay_change'] > 0 && ! $this->takesCash($payments)) {
            throw new SaleRefused(__('till.change_only_cash'));
        }

        $discount = $this->validDiscount();

        return app(CompleteSale::class)->handle([
            'desktop_pos_id' => (string) app(TillSettings::class)->get('desktop_pos_id'),
            'contact_id' => (string) $this->contactId,
            'cashier_id' => blank($cashierId) ? null : $cashierId,
            'totals' => $totals,
            'lines' => $this->saleLines($pricedLines),
            'payments' => array_values($payments),
            'due_date' => $dueDate,
            'discount' => $discount,
            // A manager who approved the order discount; the ERP checks the discount against their limit.
            'discount_approved_by' => $discount !== null && $this->discountIsApproved($discount) ? $this->order['discount_approved_by'] : null,
            'additional_charge_details' => $this->order['additional_charge_details'] ?? null,
            'note' => $this->order['note'] ?? null,
            'affiliate_code' => $this->order['affiliate_code'] ?? null,
            'coupon_code' => $this->order['coupon_code'] ?? null,
            'coupon_discount' => $this->amounts($pricedLines)['coupon_discount'] ?? 0.0,
            // An exchange: the return whose refund is one of the payments.
            'exchange_return_id' => collect($payments)->contains(fn (array $payment) => ! empty($payment['exchange'])) ? $this->exchangeReturnId : null,
            // A restaurant's sale: its mode, the table whose bill it pays, the split bill a share leaves.
            ...$this->restaurant,
            'held_order_id' => $this->heldOrderId,
        ]);
    }

    /**
     * The order as it is held (Desks\HeldOrdersDesk::hold(), Actions\CompleteSale::hold()): the lines priced now, the
     * totals with the part payments taken, and the order extras as given (Terminal::persistOrder()).
     *
     * @param  list<array<string, mixed>>  $payments
     * @return array{desktop_pos_id: string, contact_id: string, cashier_id: ?string, totals: array<string, float|int>, lines: list<array<string, mixed>>, payments: list<array<string, mixed>>, discount: ?string, discount_approved_by: ?string, additional_charge_details: ?string, note: ?string}
     */
    public function heldSale(array $payments, ?string $cashierId): array
    {
        $pricedLines = $this->pricedLines();
        $discount = filled($this->order['discount'] ?? null) ? trim((string) $this->order['discount']) : null;

        return [
            'desktop_pos_id' => (string) app(TillSettings::class)->get('desktop_pos_id'),
            'contact_id' => (string) $this->contactId,
            'cashier_id' => blank($cashierId) ? null : $cashierId,
            'totals' => $this->totals($payments, null, paymentsOnly: true, pricedLines: $pricedLines),
            'lines' => $this->saleLines($pricedLines),
            'payments' => array_values($payments),
            'discount' => $discount,
            'discount_approved_by' => $discount !== null && $this->discountIsApproved($discount) ? $this->order['discount_approved_by'] : null,
            'additional_charge_details' => $this->order['additional_charge_details'] ?? null,
            'note' => $this->order['note'] ?? null,
            'affiliate_code' => $this->order['affiliate_code'] ?? null,
            'coupon_code' => $this->order['coupon_code'] ?? null,
            'coupon_discount' => $this->amounts($pricedLines)['coupon_discount'] ?? 0.0,
            'sale_mode' => $this->restaurant['sale_mode'],
            'table' => $this->restaurant['table'],
        ];
    }

    /**
     * Whether a cash payment is among the payments (only cash is handed back as change).
     *
     * @param  list<array<string, mixed>>  $payments
     */
    protected function takesCash(array $payments): bool
    {
        $ids = collect($payments)->pluck('payment_method_id')->filter()->map(fn ($id) => (string) $id)->unique()->all();

        return $ids !== [] && PaymentMethod::query()->whereIn('id', $ids)->get()->contains(fn (PaymentMethod $method) => $method->isCash());
    }

    /**
     * A due date as `Y-m-d`, or null when it is empty or not a date.
     */
    public static function dueDateOf(?string $typed): ?string
    {
        $typed = trim((string) $typed);

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $typed) !== 1) {
            return null;
        }

        [$year, $month, $day] = array_map('intval', explode('-', $typed));

        return checkdate($month, $day, $year) ? $typed : null;
    }

    /**
     * One payment with a method (WithTerminalPayment::payment_calculate()): the reference trimmed to 100 characters
     * (empty → null) and the card's last four digits only when they are four digits of a card payment.
     *
     * @return array<string, mixed>
     */
    protected static function paymentRow(PaymentMethod $method, float $given, ?string $ref = null, ?string $cardLast4 = null): array
    {
        $ref = trim((string) $ref);
        $cardLast4 = trim(numberBnToEn((string) $cardLast4));

        $paidAmount = round($given, 2);
        $chargeRule = $method->chargeRule();
        $chargeAmount = 0.0;

        if (is_string($chargeRule) && str_contains($chargeRule, '%')) {
            $chargeAmount = $paidAmount * ((float) str_replace('%', '', $chargeRule)) / 100;
        } elseif (is_numeric($chargeRule)) {
            $chargeAmount = (float) $chargeRule;
        }

        $netPaid = $paidAmount + $chargeAmount;

        return [
            'payment_method_id' => (string) $method->id,
            'ref' => $ref === '' ? null : mb_substr($ref, 0, 100),
            'card_last4' => $method->isCard() && preg_match('/^\d{4}$/', $cardLast4) === 1 ? $cardLast4 : null,
            'amount' => $paidAmount > 0 ? numberFormat($paidAmount) : 0,
            'charge' => $chargeRule,
            'charge_amount' => $chargeAmount > 0 ? numberFormat($chargeAmount) : 0,
            'net_amount' => $netPaid > 0 ? numberFormat($netPaid) : 0,
            'store_credit' => false,
        ];
    }

    /**
     * The sale's customer whose credit is checked: an active customer, not the walk-in customer.
     */
    protected function creditContact(): ?Contact
    {
        if ($this->contactId === null) {
            return null;
        }

        $contact = Contact::query()->find($this->contactId);

        return $contact && ! $contact->getAttribute('is_walk_in') ? $contact : null;
    }

    /**
     * Whether the cashier may do it alone: the right, or with $discountPercent a discount that large (their limit).
     */
    protected function cashierMay(?string $permission, ?string $cashierId, ?float $discountPercent = null): bool
    {
        $cashier = blank($cashierId) ? null : User::query()->find($cashierId);

        return $cashier !== null && app(StaffDirectory::class)->cashierMay($permission, $discountPercent, $cashier);
    }

    /**
     * The lines as Actions\CompleteSale stores them (WithTerminalItems::itemStore()).
     *
     * @param  list<array<string, mixed>>  $pricedLines
     * @return list<array<string, mixed>>
     */
    protected function saleLines(array $pricedLines): array
    {
        $amountLines = $this->amounts($pricedLines)['lines'];

        return array_map(fn (int $key, array $line) => [
            'product_id' => $line['product_id'],
            'name' => $line['name'],
            'quantity' => $line['quantity'],
            'unit_id' => $line['unit_id'] ?? null,
            // The serial numbers sold on the line, one per unit (sent to the ERP as `serials`).
            'serials' => ! empty($line['is_serial']) ? array_values($line['serials'] ?? []) : null,
            // The unit price with VAT the till showed: the ERP compares it with its own price.
            'amount' => $line['net_sale_price'],
            'vat' => $line['vat_id'] ? self::percentText((float) $line['vat_percentage']) : null,
            'vat_amount' => $amountLines[$key]['vat_amount'] ?? 0,
            // A new price made here, with who approved it (sent to the ERP as `price_change`).
            'price_change' => $line['price_change'] ?? null,
            'subtotal' => $amountLines[$key]['ex_vat_subtotal'] ?? 0,
            // A restaurant's line: what the kitchen has, the cook's note and the add-on's dish (by its row).
            'row_id' => (string) $line['row_id'],
            'parent_row_id' => filled($line['parent_row_id'] ?? null) ? (string) $line['parent_row_id'] : null,
            'kitchen_sent_quantity' => self::kitchenSentOf($line),
            'kitchen_note' => filled($line['kitchen_note'] ?? null) ? mb_substr(trim((string) $line['kitchen_note']), 0, 191) : null,
        ], array_keys($pricedLines), $pricedLines);
    }

    /**
     * A VAT rate as stored on a line, e.g. "7.5%" (WithTerminalItems::percentText()).
     */
    public static function percentText(float $percentage): string
    {
        return rtrim(rtrim(number_format($percentage, 6, '.', ''), '0'), '.').'%';
    }
}
