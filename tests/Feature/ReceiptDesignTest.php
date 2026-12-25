<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Rishadblack\SyllooPosCore\Facades\Settings;
use Rishadblack\SyllooPosCore\Jobs\PullErpJob;
use Rishadblack\SyllooPosCore\Jobs\PullTerminalProfile;
use Rishadblack\SyllooPosCore\Jobs\SendHeartbeat;
use Rishadblack\SyllooPosCore\Models\KitchenStation;
use Rishadblack\SyllooPosCore\Models\Setting;
use Rishadblack\SyllooPosCore\Services\LocalDataReset;
use Rishadblack\SyllooPosCore\Services\ReceiptDesign;
use Rishadblack\SyllooPosCore\Services\ReceiptPrintService;
use Rishadblack\SyllooPosCore\Services\TerminalProfile;
use Rishadblack\SyllooPosCore\Support\KitchenStations;
use Rishadblack\SyllooPosCore\Support\ScaleBarcode;

/*
 * Shop rules from the ERP (../sylloo-erp-docs/pos/receipt-design.md, RD2): the receipt design, the kitchen stations and
 * the scale-barcode rules come with the terminal profile and the restaurant pull; a till keeps only its printers.
 */

/**
 * The ERP option ids of the contract (receipt-design.md "Option ids"), each with its till key.
 *
 * @return array<string, string>
 */
function receiptContract(): array
{
    return [
        'show_logo' => 'show_logo', 'show_slogan' => 'show_slogan', 'show_outlet' => 'show_outlet_name',
        'show_shop_address' => 'show_address', 'show_shop_mobile' => 'show_contact', 'show_shop_email' => 'show_email',
        'show_shop_website' => 'show_website', 'show_shop_vat' => 'show_vat_no', 'show_served_by' => 'show_cashier',
        'show_customer' => 'show_customer', 'show_note' => 'show_note', 'show_barcode' => 'show_barcode',
        'show_item_code' => 'show_code', 'show_item_unit' => 'show_unit', 'show_item_discount' => 'show_line_discount',
        'show_item_vat' => 'show_line_vat', 'show_serials' => 'show_serials', 'show_warranty' => 'show_warranty',
        'show_amount_in_words' => 'show_amount_in_words', 'reprint_mark' => 'reprint_mark', 'header_text' => 'header_text',
        'footer_note' => 'footer_text', 'layout' => 'layout', 'font_size' => 'font_size',
        'text_darkness' => 'text_darkness',
        // RD5 and the previous due (2026-12-10): the ERP's other options, same key on the till.
        ...collect([
            'title', 'header_note', 'show_customer_mobile', 'show_total_subtotal', 'show_total_vat', 'show_total_discount',
            'show_total_charges', 'show_total_rounding', 'show_total_due', 'show_previous_due', 'show_print_time', 'label_no', 'label_date',
            'label_outlet', 'label_served_by', 'label_customer', 'label_mobile', 'label_shop_vat', 'label_total_subtotal',
            'label_total_vat', 'label_total_discount', 'label_total_charges', 'label_total_rounding', 'label_total_due',
            'label_previous_due', 'label_total_balance', 'label_total',
        ])->mapWithKeys(fn (string $id) => [$id => $id])->all(),
    ];
}

it('maps every ERP id of the contract to a till key in one table, and every switch the layouts read', function () {
    expect(array_flip(ReceiptDesign::OPTIONS))->toBe(receiptContract())
        ->and(array_keys(ReceiptDesign::DEFAULTS))->toBe(array_keys(ReceiptDesign::OPTIONS))
        ->and(ReceiptDesign::switchKeys())->toEqualCanonicalizing(ReceiptPrintService::switchKeys());
});

it('falls back to the ERP\'s shipped defaults, the VAT number shown', function () {
    // pos_receipt.json of the ERP (ids it ships today), with show_shop_vat shown (owner 2026-11-20).
    $shipped = [
        'show_logo' => true, 'show_slogan' => false, 'show_shop_address' => true, 'show_shop_mobile' => true,
        'show_shop_email' => false, 'show_shop_vat' => true, 'show_outlet' => false, 'show_served_by' => true,
        'show_customer' => true, 'show_item_discount' => true, 'show_amount_in_words' => false, 'show_barcode' => true,
        'footer_note' => 'Thank you for shopping with us!',
    ];

    $design = app(ReceiptDesign::class);

    foreach ($shipped as $id => $value) {
        $key = array_search($id, ReceiptDesign::OPTIONS, true);

        expect($key)->not->toBeFalse()
            ->and(ReceiptDesign::DEFAULTS[$key])->toBe($value, $id);
    }

    expect($design->fromErp())->toBeFalse()
        ->and($design->version())->toBeNull()
        ->and($design->current())->toBe(ReceiptDesign::DEFAULTS)
        ->and(app(ReceiptPrintService::class)->settings())->toMatchArray(ReceiptDesign::DEFAULTS);
});

it('prints with the ERP\'s design: typed, unknown ids ignored, missing ids defaulted, printer choices kept', function () {
    Setting::put('receipt_printer', 'EPSON TM-T82');
    Setting::put('receipt_copies', 2);
    tillProfile(['receipt' => ['version' => 'abc', 'options' => [
        'show_logo' => 'hide',
        'show_slogan' => 'show',
        'show_shop_vat' => 'hide',
        'layout' => 'detailed',
        'font_size' => 'huge',
        'header_text' => '   ',
        'footer_note' => '',
        'label_total' => 'Grand total',
        'show_secret' => 'show',
    ]]]);

    $settings = app(ReceiptPrintService::class)->settings();

    expect(app(ReceiptDesign::class)->version())->toBe('abc')
        ->and($settings)->toMatchArray([
            'printer' => 'EPSON TM-T82', 'copies' => 2,
            'show_logo' => false, 'show_slogan' => true, 'show_vat_no' => false, 'show_cashier' => true,
            'layout' => 'detailed', 'font_size' => 'normal', 'header_text' => null, 'footer_text' => null,
        ])
        ->and($settings['label_total'])->toBe('Grand total')
        ->and($settings)->not->toHaveKeys(['show_secret', 'barcode_type']);
});

it('saves only the printer keys, never the design', function () {
    app(ReceiptPrintService::class)->saveSettings(['printer' => 'Kitchen 80', 'paper_width_setting' => '58', 'layout' => 'compact', 'show_logo' => false, 'footer_text' => 'Mine']);

    expect(Setting::valueOf('receipt_printer'))->toBe('Kitchen 80')
        ->and(Setting::valueOf('receipt_paper_width'))->toBe('58')
        ->and(Setting::query()->whereIn('parameter', ['receipt_layout', 'receipt_show_logo', 'receipt_footer_text'])->count())->toBe(0)
        ->and(app(ReceiptPrintService::class)->settings()['layout'])->toBe('standard')
        ->and(Setting::defaults())->not->toHaveKeys(['receipt_layout', 'receipt_barcode_type', 'scale_barcode_prefixes', 'kitchen_stations']);
});

it('takes the profile again when the heartbeat names another receipt version', function () {
    Queue::fake();
    config(['erp.base_url' => 'https://sylloo.app']);
    readyTill();
    Settings::set('activation_key', 'KEY-1');
    tillProfile(['updated_at' => now()->toIso8601String(), 'receipt' => ['version' => 'v1', 'options' => []]]);
    $profile = app(TerminalProfile::class);

    expect($profile->receiptVersionDiffers('v1'))->toBeFalse()
        ->and($profile->receiptVersionDiffers(null))->toBeFalse()
        ->and($profile->receiptVersionDiffers(''))->toBeFalse()
        ->and($profile->receiptVersionDiffers('v2'))->toBeTrue();

    Http::fake(['*/v1/health' => Http::sequence()
        ->push(['data' => ['outlet_ready' => false, 'receipt_version' => 'v1']])
        ->push(['data' => ['outlet_ready' => false]])
        ->push(['data' => ['outlet_ready' => false, 'receipt_version' => 'v2']]),
    ]);

    (new SendHeartbeat('interval'))->handle();
    (new SendHeartbeat('interval'))->handle();
    Queue::assertNotPushed(PullTerminalProfile::class);

    (new SendHeartbeat('interval'))->handle();
    Queue::assertPushed(PullTerminalProfile::class, 1);
});

it('keeps the receipt and scale blocks of a stored profile', function () {
    app(TerminalProfile::class)->store([
        'business' => ['name' => 'Shop'], 'outlet' => ['name' => 'Main'],
        'receipt' => ['version' => 'v9', 'options' => ['layout' => 'compact']],
        'scale_barcode' => ['prefixes' => '20,21', 'kind' => 'weight', 'item_digits' => 5, 'decimals' => 3],
    ]);

    expect(app(ReceiptDesign::class)->version())->toBe('v9')
        ->and(app(ReceiptDesign::class)->current()['layout'])->toBe('compact')
        ->and(ScaleBarcode::settings())->toBe(['prefixes' => ['20', '21'], 'kind' => 'weight', 'item_digits' => 5, 'decimals' => 3]);
});

it('reads the scale rules from the profile, off without them', function () {
    expect(ScaleBarcode::settings())->toBe(ScaleBarcode::DEFAULTS)
        ->and(ScaleBarcode::parse('2100123012504'))->toBeNull();

    tillProfile(['scale_barcode' => ['prefixes' => '21, x, 1234', 'kind' => 'price', 'item_digits' => 9, 'decimals' => 2]]);

    expect(ScaleBarcode::settings())->toBe(['prefixes' => ['21'], 'kind' => 'price', 'item_digits' => 7, 'decimals' => 2]);
});

it('keeps the stations the restaurant pull sends, with this till\'s printers', function () {
    $job = new PullErpJob('pull', 'PosKitchenStation');
    $save = fn (array $records) => (fn () => $this->saveModelData('PosKitchenStation', $records))->call($job);

    $save([
        ['id' => '01JSTATIONGRILL0000000000A', 'name' => 'Grill', 'default' => true, 'sort' => 0, 'category_ids' => ['c1']],
        ['id' => '01JSTATIONBAR000000000000B', 'name' => 'Bar', 'default' => false, 'sort' => 1, 'category_ids' => ['c2', 'c3'], 'outlet_id' => 'o1'],
    ]);
    KitchenStations::setPrinter('01JSTATIONBAR000000000000B', 'net:192.168.1.60');

    expect(in_array('PosKitchenStation', PullErpJob::RESTAURANT_MODELS, true))->toBeTrue()
        ->and(KitchenStations::all())->toBe([
            ['id' => '01JSTATIONGRILL0000000000A', 'name' => 'Grill', 'printer' => null, 'categories' => ['c1'], 'default' => true, 'sort' => 0],
            ['id' => '01JSTATIONBAR000000000000B', 'name' => 'Bar', 'printer' => 'net:192.168.1.60', 'categories' => ['c2', 'c3'], 'default' => false, 'sort' => 1],
        ])
        ->and(KitchenStations::printerOf('Bar'))->toBe('net:192.168.1.60')
        ->and(KitchenStations::printerOf('Grill'))->toBeNull();

    // Removed in the ERP: gone here too.
    $save([['id' => '01JSTATIONBAR000000000000B', 'deleted_at' => now()->toIso8601String()]]);

    expect(array_column(KitchenStations::all(), 'name'))->toBe(['Grill'])
        ->and(KitchenStation::query()->count())->toBe(1);
});

it('keeps the printer choices and station printers when the till is released, never the ERP\'s rules', function () {
    Setting::put('receipt_printer', 'EPSON TM-T82');
    Setting::put('receipt_paper_width', '58');
    Setting::put('cash_drawer', 'cash');
    $station = kitchenStation('Grill', default: true, printer: 'usb:04b8:0202');
    KitchenStations::setFallbackToReceipt(false);
    tillProfile(['receipt' => ['version' => 'v1', 'options' => ['layout' => 'compact']], 'scale_barcode' => ['prefixes' => '21']]);

    app(LocalDataReset::class)->handle(keepComputerSettings: true);

    expect(Setting::valueOf('receipt_printer'))->toBe('EPSON TM-T82')
        ->and(Setting::valueOf('receipt_paper_width'))->toBe('58')
        ->and(Setting::valueOf('cash_drawer'))->toBe('cash')
        ->and(json_decode((string) Setting::valueOf(KitchenStations::PRINTERS), true))->toBe([(string) $station->id => 'usb:04b8:0202'])
        ->and(KitchenStations::fallbackToReceipt())->toBeFalse()
        ->and(app(TerminalProfile::class)->current())->toBeNull()
        ->and(KitchenStation::query()->count())->toBe(0)
        ->and(ScaleBarcode::settings()['prefixes'])->toBe([]);
});

it('deletes the old design, stations and scale rows, and keeps the printer rows', function () {
    $old = [
        'receipt_layout' => 'detailed', 'receipt_show_logo' => '0', 'receipt_header_text' => 'Mushak 6.3',
        'receipt_footer_text' => 'Bye', 'receipt_barcode_type' => 'C39', 'kitchen_stations' => '[]',
        'scale_barcode_prefixes' => '21', 'scale_barcode_kind' => 'price', 'scale_barcode_item_digits' => '5', 'scale_barcode_decimals' => '3',
        'receipt_printer' => 'EPSON', 'receipt_copies' => '2', 'kitchen_fallback_to_receipt' => '0',
    ];

    foreach ($old as $parameter => $value) {
        Setting::put($parameter, $value);
    }

    $migration = require __DIR__.'/../../database/migrations/2026_11_20_180000_receipt_design_and_stations_from_the_erp.php';
    $migration->up();

    expect(DB::table('settings')->whereIn('parameter', array_keys($old))->pluck('value', 'parameter')->all())
        ->toEqualCanonicalizing(['receipt_printer' => 'EPSON', 'receipt_copies' => '2', 'kitchen_fallback_to_receipt' => '0']);
});
