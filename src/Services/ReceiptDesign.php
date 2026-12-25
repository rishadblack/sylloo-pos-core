<?php

namespace Rishadblack\SyllooPosCore\Services;

/**
 * The receipt design this till prints with: the ERP's, never one set on the till (../sylloo-erp-docs/pos/receipt-design.md).
 * It comes with the terminal profile ({@see TerminalProfile}) as `receipt: {version, options, return_options?,
 * kitchen_options?}` (one version covers all three), the option values as the
 * ERP stores them (`show` / `hide`, text) under the ERP's ids; {@see self::OPTIONS} maps them to the till's keys in one
 * place. An id the till does not know is ignored, an id the ERP did not send takes its default, and before the first
 * profile (or from an older ERP) the whole design is {@see self::DEFAULTS}: the ERP's shipped `pos_receipt.json`.
 */
class ReceiptDesign
{
    /**
     * The contract: till key => ERP option id (receipt-design.md "Option ids").
     *
     * @var array<string, string>
     */
    public const OPTIONS = [
        'show_logo' => 'show_logo',
        'show_slogan' => 'show_slogan',
        'show_outlet_name' => 'show_outlet',
        'show_address' => 'show_shop_address',
        'show_contact' => 'show_shop_mobile',
        'show_email' => 'show_shop_email',
        'show_website' => 'show_shop_website',
        'show_vat_no' => 'show_shop_vat',
        'show_cashier' => 'show_served_by',
        'show_customer' => 'show_customer',
        'show_note' => 'show_note',
        'show_barcode' => 'show_barcode',
        'show_code' => 'show_item_code',
        'show_unit' => 'show_item_unit',
        'show_line_discount' => 'show_item_discount',
        'show_line_vat' => 'show_item_vat',
        'show_serials' => 'show_serials',
        'show_warranty' => 'show_warranty',
        'show_amount_in_words' => 'show_amount_in_words',
        'reprint_mark' => 'reprint_mark',
        'header_text' => 'header_text',
        'footer_text' => 'footer_note',
        'layout' => 'layout',
        'font_size' => 'font_size',
        // How dark the text prints, for a thermal printer that prints the thin letters pale (owner 2026-12-25).
        'text_darkness' => 'text_darkness',
        // RD5: the ERP's other options, honoured by the tills too.
        'title' => 'title',
        'header_note' => 'header_note',
        'show_customer_mobile' => 'show_customer_mobile',
        'show_total_subtotal' => 'show_total_subtotal',
        'show_total_vat' => 'show_total_vat',
        'show_total_discount' => 'show_total_discount',
        'show_total_charges' => 'show_total_charges',
        'show_total_rounding' => 'show_total_rounding',
        'show_total_due' => 'show_total_due',
        // Previous due and total due after Due on a sale with a customer (owner 2026-12-10): show / not_zero / hide.
        'show_previous_due' => 'show_previous_due',
        'show_print_time' => 'show_print_time',
        'label_no' => 'label_no',
        'label_date' => 'label_date',
        'label_outlet' => 'label_outlet',
        'label_served_by' => 'label_served_by',
        'label_customer' => 'label_customer',
        'label_mobile' => 'label_mobile',
        'label_shop_vat' => 'label_shop_vat',
        'label_total_subtotal' => 'label_total_subtotal',
        'label_total_vat' => 'label_total_vat',
        'label_total_discount' => 'label_total_discount',
        'label_total_charges' => 'label_total_charges',
        'label_total_rounding' => 'label_total_rounding',
        'label_total_due' => 'label_total_due',
        'label_previous_due' => 'label_previous_due',
        'label_total_balance' => 'label_total_balance',
        'label_total' => 'label_total',
    ];

    /**
     * ERP ids of the sale and return receipt templates a till can not use, each with why. The fixture test
     * (tests/fixtures/erp) fails on an ERP id that is neither in {@see self::OPTIONS} nor here. None today.
     *
     * @var array<string, string>
     */
    public const IGNORED = [];

    /**
     * The design without the ERP's, by till key: the ERP's shipped defaults (`pos_receipt.json`), the VAT number shown
     * (it prints only when the business filled it in).
     *
     * @var array<string, bool|string|null>
     */
    public const DEFAULTS = [
        'show_logo' => true,
        'show_slogan' => false,
        'show_outlet_name' => false,
        'show_address' => true,
        'show_contact' => true,
        'show_email' => false,
        'show_website' => true,
        'show_vat_no' => true,
        'show_cashier' => true,
        'show_customer' => true,
        'show_note' => true,
        'show_barcode' => true,
        'show_code' => false,
        'show_unit' => true,
        'show_line_discount' => true,
        'show_line_vat' => false,
        'show_serials' => true,
        'show_warranty' => true,
        'show_amount_in_words' => false,
        'reprint_mark' => true,
        'header_text' => null,
        'footer_text' => 'Thank you for shopping with us!',
        'layout' => 'standard',
        'font_size' => 'normal',
        'text_darkness' => 'normal',
        'title' => 'Receipt',
        'header_note' => null,
        'show_customer_mobile' => false,
        'show_total_subtotal' => true,
        'show_total_vat' => true,
        'show_total_discount' => true,
        'show_total_charges' => true,
        'show_total_rounding' => true,
        'show_total_due' => true,
        'show_previous_due' => 'show',
        'show_print_time' => false,
        'label_no' => 'No.',
        'label_date' => 'Date',
        'label_outlet' => 'Outlet',
        'label_served_by' => 'Served by',
        'label_customer' => 'Customer',
        'label_mobile' => 'Mobile',
        'label_shop_vat' => 'VAT No.',
        'label_total_subtotal' => 'Subtotal',
        'label_total_vat' => 'VAT',
        'label_total_discount' => 'Discount',
        'label_total_charges' => 'Charges',
        'label_total_rounding' => 'Rounding',
        'label_total_due' => 'Due',
        'label_previous_due' => 'Previous due',
        'label_total_balance' => 'Total due',
        'label_total' => 'Total',
    ];

    /**
     * Where the return receipt's shipped defaults (`pos_return_receipt.json`) differ from the sale's.
     *
     * @var array<string, string>
     */
    public const RETURN_DEFAULTS = [
        'title' => 'Return Receipt',
        'footer_text' => 'Please keep this receipt for your records.',
    ];

    /**
     * Till keys a return receipt never takes from the sale's options when `return_options` lacks them (a sale's
     * title on a return would be wrong): they take the return defaults.
     *
     * @var list<string>
     */
    public const RETURN_OWN = ['title'];

    /**
     * The kitchen ticket's options (`receipt.kitchen_options`, the ERP's kitchen_ticket template): till key => ERP id.
     *
     * @var array<string, string>
     */
    public const KITCHEN_OPTIONS = [
        'title' => 'title',
        'text_darkness' => 'text_darkness',
        'show_cashier' => 'show_served_by',
        'label_served_by' => 'label_served_by',
    ];

    /**
     * The kitchen ticket's defaults once the ERP sends `kitchen_options` (its shipped `kitchen_ticket.json`).
     *
     * @var array<string, bool|string|null>
     */
    public const KITCHEN_DEFAULTS = [
        'title' => 'Kitchen Ticket',
        'text_darkness' => 'normal',
        'show_cashier' => true,
        'label_served_by' => 'Served by',
    ];

    /**
     * The kitchen ticket without `kitchen_options` (an older ERP): as before, no title line and the till's own words.
     *
     * @var array<string, bool|string|null>
     */
    public const KITCHEN_WITHOUT_OPTIONS = [
        'title' => null,
        'text_darkness' => 'normal',
        'show_cashier' => true,
        'label_served_by' => null,
    ];

    /**
     * The designs a till prints: the sale receipt (also the due collection), the return receipt, the kitchen ticket.
     *
     * @var list<string>
     */
    public const KINDS = ['sale', 'return', 'kitchen'];

    /** @var list<string> */
    public const FONT_SIZES = ['normal', 'large'];

    /**
     * The choices of `text_darkness`, each with the CSS it adds to the receipt's body: the letters are always black, but
     * Courier New is so thin that a thermal head prints it pale, so darker means thicker.
     *
     * @var array<string, string>
     */
    public const TEXT_DARKNESS = [
        'normal' => '',
        'dark' => 'font-weight: bold;',
        'extra_dark' => 'font-weight: bold; -webkit-text-stroke: 0.3px #000;',
    ];

    /**
     * The choices of `show_previous_due`: always, only when the customer owed something (or had an advance), never.
     *
     * @var list<string>
     */
    public const PREVIOUS_DUE_CHOICES = ['show', 'not_zero', 'hide'];

    /** The longest header line and footer printed (the ERP's own limits are the same or smaller). */
    public const MAX_HEADER = 100;

    public const MAX_FOOTER = 500;

    /** The longest title and printed word (`label_*`). */
    public const MAX_LABEL = 60;

    public function __construct(protected TerminalProfile $profile) {}

    /**
     * The design to print with, typed, by till key: the ERP's, else the defaults.
     *
     * - `sale`: `receipt.options` (the sale and the due-collection receipts).
     * - `return`: `receipt.return_options`; an id it lacks is taken from `options` (except {@see self::RETURN_OWN}),
     *   else the return defaults.
     * - `kitchen`: `receipt.kitchen_options` ({@see self::KITCHEN_OPTIONS}); without them the ticket prints as before.
     *
     * @return array<string, bool|string|null>
     */
    public function current(string $kind = 'sale'): array
    {
        $receipt = $this->profile->receipt() ?? [];
        $options = is_array($receipt['options'] ?? null) ? $receipt['options'] : [];

        return match ($kind) {
            'return' => self::forReturn(is_array($receipt['return_options'] ?? null) ? $receipt['return_options'] : null, $options),
            'kitchen' => self::forKitchen(is_array($receipt['kitchen_options'] ?? null) ? $receipt['kitchen_options'] : null),
            default => self::fromOptions($options),
        };
    }

    /**
     * Whether the ERP sent a design (the till prints its own defaults otherwise).
     */
    public function fromErp(): bool
    {
        return is_array($this->profile->receipt()['options'] ?? null);
    }

    /**
     * The version of the stored design (the ERP's hash of its values); null before one arrived.
     */
    public function version(): ?string
    {
        $version = $this->profile->receipt()['version'] ?? null;

        return is_scalar($version) && (string) $version !== '' ? (string) $version : null;
    }

    /**
     * The ERP's option values (by ERP id) as the till's typed design (by till key).
     *
     * @param  array<string, mixed>  $options
     * @return array<string, bool|string|null>
     */
    public static function fromOptions(array $options): array
    {
        $design = [];

        foreach (self::OPTIONS as $key => $id) {
            $value = $options[$id] ?? null;
            $design[$key] = $value === null ? self::DEFAULTS[$key] : self::typed($key, $value);
        }

        return $design;
    }

    /**
     * The return receipt's design: its own options, else the sale's for each id they lack, else the return defaults.
     *
     * @param  array<string, mixed>|null  $returnOptions
     * @param  array<string, mixed>  $saleOptions
     * @return array<string, bool|string|null>
     */
    public static function forReturn(?array $returnOptions, array $saleOptions): array
    {
        $returnOptions ??= [];
        $defaults = [...self::DEFAULTS, ...self::RETURN_DEFAULTS];
        $design = [];

        foreach (self::OPTIONS as $key => $id) {
            $value = match (true) {
                array_key_exists($id, $returnOptions) => $returnOptions[$id],
                ! in_array($key, self::RETURN_OWN, true) => $saleOptions[$id] ?? null,
                default => null,
            };
            $design[$key] = $value === null ? $defaults[$key] : self::typed($key, $value, $defaults[$key]);
        }

        return $design;
    }

    /**
     * The kitchen ticket's design: the ERP's kitchen options typed, or as before when it sent none.
     *
     * @param  array<string, mixed>|null  $options
     * @return array<string, bool|string|null>
     */
    public static function forKitchen(?array $options): array
    {
        if ($options === null) {
            return self::KITCHEN_WITHOUT_OPTIONS;
        }

        $design = [];

        foreach (self::KITCHEN_OPTIONS as $key => $id) {
            $value = $options[$id] ?? null;
            $design[$key] = $value === null ? self::KITCHEN_DEFAULTS[$key] : self::typed($key, $value, self::KITCHEN_DEFAULTS[$key]);
        }

        return $design;
    }

    /**
     * The CSS of a design's text darkness for the receipt's body; none for normal or an unknown choice.
     *
     * @param  array<string, mixed>  $design
     */
    public static function darknessCss(array $design): string
    {
        return self::TEXT_DARKNESS[$design['text_darkness'] ?? 'normal'] ?? '';
    }

    /**
     * The printed words (`label_*`), by till key.
     *
     * @return list<string>
     */
    public static function labelKeys(): array
    {
        return array_values(array_filter(array_keys(self::DEFAULTS), fn (string $key) => str_starts_with($key, 'label_')));
    }

    /**
     * Every switch the design has (show / hide), by till key.
     *
     * @return list<string>
     */
    public static function switchKeys(): array
    {
        return array_keys(array_filter(self::DEFAULTS, 'is_bool'));
    }

    /**
     * One ERP value as the till keeps it; a value the till can not use takes the default.
     */
    protected static function typed(string $key, mixed $value, bool|string|null $default = null): bool|string|null
    {
        $default ??= self::DEFAULTS[$key] ?? null;

        if (is_bool($default)) {
            return self::onOff($value) ?? $default;
        }

        return match ($key) {
            'layout' => is_string($value) && array_key_exists($value, ReceiptPrintService::LAYOUTS) ? $value : $default,
            'font_size' => is_string($value) && in_array($value, self::FONT_SIZES, true) ? $value : $default,
            'text_darkness' => is_string($value) && array_key_exists($value, self::TEXT_DARKNESS) ? $value : $default,
            'show_previous_due' => is_string($value) && in_array($value, self::PREVIOUS_DUE_CHOICES, true) ? $value : $default,
            'header_text' => self::text($value, self::MAX_HEADER),
            'footer_text' => self::text($value, self::MAX_FOOTER),
            'header_note' => self::text($value, self::MAX_HEADER),
            // A blank title or word prints the till's own (the layouts' fallback).
            'title' => self::text($value, self::MAX_LABEL),
            default => str_starts_with($key, 'label_') ? self::text($value, self::MAX_LABEL) : $default,
        };
    }

    protected static function onOff(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return match (is_scalar($value) ? strtolower(trim((string) $value)) : null) {
            'show', '1', 'yes', 'on', 'true' => true,
            'hide', '0', 'no', 'off', 'false' => false,
            default => null,
        };
    }

    /**
     * A text option: trimmed, at most $max characters; blank is none.
     */
    protected static function text(mixed $value, int $max): ?string
    {
        $text = is_scalar($value) ? trim((string) $value) : '';

        return $text === '' ? null : mb_substr($text, 0, $max);
    }
}
