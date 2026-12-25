<?php

use Rishadblack\SyllooPosCore\Desks\SettingsDesk;
use Rishadblack\SyllooPosCore\Models\Contact;
use Rishadblack\SyllooPosCore\Models\KitchenTicket;
use Rishadblack\SyllooPosCore\Models\Order;
use Rishadblack\SyllooPosCore\Models\User;
use Rishadblack\SyllooPosCore\Services\DueCollections;
use Rishadblack\SyllooPosCore\Services\KitchenTickets;
use Rishadblack\SyllooPosCore\Services\ReceiptDesign;
use Rishadblack\SyllooPosCore\Services\ReceiptPrintService;

/*
 * The ERP options the tills honour since RD5 (../sylloo-erp-docs/pos/receipt-design.md): the title, the line under the
 * address, the customer's mobile, the totals rows, the print time and the printed words, on the sale, return and
 * due-collection receipts, and the kitchen ticket's title. Checked in the HTML the printer gets and in its text lines
 * (SettingsDesk::textLines, what a screen without a page shows).
 */

beforeEach(function () {
    tillProfile([
        'business' => ['name' => 'Corner Store', 'vat_reg_no' => 'BIN-42'],
        'outlet' => ['name' => 'Corner Store', 'address' => 'Mirpur 10', 'mobile' => '01999888777'],
    ]);
});

/**
 * The sample order with a customer who has a mobile, a rounding, a charge and a due: every total row prints.
 */
function rd5Order(int $type = 1): Order
{
    $order = app(ReceiptPrintService::class)->sampleOrder(User::factory()->make(['name' => 'Rahim']));
    $order->type = $type;
    $order->net_amount = 462.5;
    $order->rounding_amount = 0.5;
    $order->due_amount = 10;
    $order->setRelation('contact', new Contact(['name' => 'Karim', 'mobile' => '01711000000', 'is_walk_in' => 0]));

    return $order;
}

/**
 * The receipt of the order as HTML and as its text lines (joined).
 *
 * @return array{0: string, 1: string}
 */
function rd5Print(Order $order): array
{
    $html = app(ReceiptPrintService::class)->render($order);

    return [$html, implode("\n", SettingsDesk::textLines($html))];
}

it('prints the ERP\'s title, header note, words, customer mobile and print time on a sale', function () {
    tillProfile(['receipt' => ['version' => 'v1', 'options' => [
        'title' => 'Cash memo', 'header_note' => 'Open 9 am to 9 pm', 'show_customer_mobile' => 'show', 'show_print_time' => 'show',
        'show_outlet' => 'show', 'label_outlet' => 'Branch',
        'label_no' => 'Memo no', 'label_date' => 'Dated', 'label_served_by' => 'Seller', 'label_customer' => 'Buyer',
        'label_mobile' => 'Phone', 'label_shop_vat' => 'BIN', 'label_total_subtotal' => 'Sub', 'label_total_vat' => 'Tax',
        'label_total_discount' => 'Less', 'label_total_charges' => 'Extra', 'label_total_rounding' => 'Round off',
        'label_total_due' => 'Owing', 'label_total' => 'Net payable',
    ]]]);
    tillProfile(['outlet' => ['name' => 'Gulshan', 'address' => 'Mirpur 10', 'mobile' => '01999888777']]);

    [$html, $text] = rd5Print(rd5Order());

    expect($html)->toContain('<div class="title">Cash memo</div>')
        ->toContain('<title>Cash memo POS1A2B3C4D</title>')
        ->toContain('Open 9 am to 9 pm')
        ->toContain('Printed ')
        ->not->toContain('Sales Receipt')
        ->not->toContain('Receipt No')
        ->not->toContain('Cashier')
        ->not->toContain('VAT/BIN');

    expect($text)->toContain("Cash memo\n")
        ->toContain('BIN BIN-42')
        ->toContain('Tel: 01999888777')
        ->toContain('Memo no : POS1A2B3C4D')
        ->toContain('Dated : ')
        ->toContain('Branch : Gulshan')
        ->toContain('Seller : Rahim')
        ->toContain('Buyer : Karim')
        ->toContain('Phone : 01711000000')
        ->toContain("Sub excl. VAT (4 items)\n450.00")
        ->toContain('Tax 22.50')
        ->toContain('Less -20.00')
        ->toContain('Extra 9.50')
        ->toContain('Round off 0.50')
        ->toContain('Net payable')
        ->toContain('Owing 10.00')
        ->toContain('Printed ');
});

it('prints the ERP\'s shipped wording by default, and the till\'s own for a blank one', function () {
    [$html, $text] = rd5Print(rd5Order());

    // No design from the ERP yet: the shipped defaults (pos_receipt.json).
    expect($text)->toContain("Receipt\n")
        ->toContain('No. : POS1A2B3C4D')
        ->toContain('Served by : Rahim')
        ->toContain('VAT No. BIN-42')
        ->not->toContain('01711000000')
        ->not->toContain('Printed ')
        ->and($html)->toContain('Powered by Sylloo');

    tillProfile(['receipt' => ['version' => 'v2', 'options' => ['title' => '', 'label_no' => ' ', 'label_served_by' => '', 'label_shop_vat' => '', 'label_total' => '']]]);

    [, $text] = rd5Print(rd5Order());

    expect($text)->toContain("Sales Receipt\n")
        ->toContain('Receipt No : POS1A2B3C4D')
        ->toContain('Cashier : Rahim')
        ->toContain('VAT/BIN: BIN-42')
        ->toContain('TOTAL');
});

it('hides each totals row the ERP hides', function () {
    $words = [
        'label_total_subtotal' => 'SubRow', 'label_total_vat' => 'VatRow', 'label_total_discount' => 'DiscountRow',
        'label_total_charges' => 'ChargeRow', 'label_total_rounding' => 'RoundRow', 'label_total_due' => 'DueRow',
    ];
    tillProfile(['receipt' => ['version' => 'v1', 'options' => $words]]);

    [$html, $text] = rd5Print(rd5Order());

    foreach ($words as $word) {
        expect($html)->toContain($word)->and($text)->toContain($word);
    }

    tillProfile(['receipt' => ['version' => 'v2', 'options' => [...$words,
        'show_total_subtotal' => 'hide', 'show_total_vat' => 'hide', 'show_total_discount' => 'hide',
        'show_total_charges' => 'hide', 'show_total_rounding' => 'hide', 'show_total_due' => 'hide',
    ]]]);

    [$html, $text] = rd5Print(rd5Order());

    foreach ($words as $word) {
        expect($html)->not->toContain($word)->and($text)->not->toContain($word);
    }

    // The total and the payments always print.
    expect($text)->toContain('Total')->toContain('Paid');
});

it('prints a return with the return design, each missing id from the sale\'s options, never the sale\'s title', function () {
    $sale = ['title' => 'Cash memo', 'label_no' => 'Memo no', 'footer_note' => 'Thanks!', 'show_print_time' => 'show'];

    // An ERP without return options: the sale's words, the return's own title.
    tillProfile(['receipt' => ['version' => 'v1', 'options' => $sale]]);

    [$html, $text] = rd5Print(rd5Order(type: 3));

    expect($html)->toContain('<div class="title">Return Receipt</div>')
        ->and($text)->toContain('Memo no : POS1A2B3C4D')
        ->toContain('Thanks!')
        ->toContain('Printed ')
        ->not->toContain('Cash memo');

    // With them: the return's own options win, the rest still from the sale's.
    tillProfile(['receipt' => ['version' => 'v2', 'options' => $sale, 'return_options' => [
        'title' => 'Refund slip', 'footer_note' => 'Kept on file', 'show_print_time' => 'hide', 'label_total' => 'Refund total',
    ]]]);

    [$html, $text] = rd5Print(rd5Order(type: 3));

    expect($html)->toContain('<div class="title">Refund slip</div>')
        ->and($text)->toContain('Memo no : POS1A2B3C4D')
        ->toContain('Kept on file')
        ->toContain('Refund total')
        ->toContain('Off the amount owed')
        ->not->toContain('Thanks!')
        ->not->toContain('Printed ');

    // A blank return title: the till's own.
    tillProfile(['receipt' => ['version' => 'v3', 'options' => $sale, 'return_options' => ['title' => '']]]);

    expect(rd5Print(rd5Order(type: 3))[1])->toContain('Refund Receipt')
        ->and(app(ReceiptDesign::class)->current('sale')['title'])->toBe('Cash memo');
});

it('prints the due-collection receipt with the sale design\'s words, header note, mobile and print time', function () {
    tillProfile(['receipt' => ['version' => 'v1', 'options' => [
        'header_note' => 'Open 9 am to 9 pm', 'label_no' => 'Memo no', 'label_customer' => 'Buyer', 'label_mobile' => 'Phone',
        'label_served_by' => 'Seller', 'show_customer_mobile' => 'show', 'show_print_time' => 'show',
    ]]]);

    [$html, $text] = rd5Print(rd5Order(type: DueCollections::TYPE));

    expect($html)->toContain('Payment received')
        ->and($text)->toContain('Open 9 am to 9 pm')
        ->toContain('Memo no POS1A2B3C4D')
        ->toContain('Buyer Karim')
        ->toContain('Phone 01711000000')
        ->toContain('Seller Rahim')
        ->toContain('Printed ');

    tillProfile(['receipt' => ['version' => 'v2', 'options' => ['show_served_by' => 'hide']]]);

    expect(rd5Print(rd5Order(type: DueCollections::TYPE))[1])->not->toContain('01711000000')
        ->not->toContain('Rahim')
        ->not->toContain('Printed ')
        ->toContain('No. POS1A2B3C4D');
});

it('heads the kitchen ticket with the ERP\'s kitchen title, as before without kitchen options', function () {
    $this->actingAs(User::factory()->create(['name' => 'Rahim']));
    $ticket = new KitchenTicket(['kind' => KitchenTicket::KIND_NEW, 'number' => 7, 'station' => 'Grill', 'lines' => [['name' => 'Fried rice', 'quantity' => 2]]]);
    $render = function () use ($ticket): array {
        $html = app(KitchenTickets::class)->render($ticket);

        return [$html, implode("\n", SettingsDesk::textLines($html))];
    };

    [$html, $text] = $render();

    expect($html)->not->toContain('class="title"')
        ->and($text)->toContain('By Rahim')
        ->and(app(ReceiptDesign::class)->current('kitchen'))->toBe(ReceiptDesign::KITCHEN_WITHOUT_OPTIONS);

    tillProfile(['receipt' => ['version' => 'v1', 'options' => ['title' => 'Cash memo'], 'kitchen_options' => ['title' => 'KOT', 'label_served_by' => 'Waiter']]]);

    [$html, $text] = $render();

    expect($html)->toContain('<div class="title">KOT</div>')
        ->and($text)->toContain("KOT\n")
        ->toContain('Waiter Rahim')
        ->not->toContain('Cash memo');

    tillProfile(['receipt' => ['version' => 'v2', 'options' => [], 'kitchen_options' => ['show_served_by' => 'hide']]]);

    [$html, $text] = $render();

    expect($text)->toContain('Kitchen Ticket')
        ->not->toContain('Rahim');
});

it('lists the title, header note and the ERP\'s words on the read-only design card', function () {
    tillProfile(['receipt' => ['version' => 'v1', 'options' => ['title' => 'Cash memo', 'header_note' => 'Open late', 'label_no' => 'Memo no', 'label_date' => '']]]);

    $card = app(SettingsDesk::class)->receipt();

    expect($card['title'])->toBe('Cash memo')
        ->and($card['header_note'])->toBe('Open late')
        ->and($card['labels'])->toMatchArray(['label_no' => 'Memo no', 'label_total' => 'Total'])
        ->and($card['labels'])->not->toHaveKey('label_date')
        ->and($card['switches'])->toHaveKeys(['show_customer_mobile', 'show_total_due', 'show_print_time'])
        ->and(app(SettingsDesk::class)->switchGroups())->toHaveCount(5);
});

it('prints the receipt text darker when the ERP asks for it, and as before without a known choice', function (mixed $choice, string $css) {
    tillProfile(['receipt' => ['version' => 'v1', 'options' => ['text_darkness' => $choice]]]);

    [$html] = rd5Print(rd5Order());

    expect($html)->toContain('.shop-name');

    $body = str($html)->betweenFirst("body {\n", '}')->value();

    $css === ''
        ? expect($body)->not->toContain('font-weight')->not->toContain('text-stroke')
        : expect($body)->toContain($css);
})->with([
    'normal' => ['normal', ''],
    'dark' => ['dark', 'font-weight: bold;'],
    'extra dark' => ['extra_dark', 'font-weight: bold; -webkit-text-stroke: 0.3px #000;'],
    'unknown' => ['red;} body {display:none', ''],
    'not text' => [['dark'], ''],
]);

it('takes the return receipt\'s and the kitchen ticket\'s own darkness', function () {
    expect(ReceiptDesign::forReturn(['text_darkness' => 'dark'], ['text_darkness' => 'extra_dark'])['text_darkness'])->toBe('dark')
        ->and(ReceiptDesign::forReturn(null, ['text_darkness' => 'extra_dark'])['text_darkness'])->toBe('extra_dark')
        ->and(ReceiptDesign::forKitchen(['text_darkness' => 'dark'])['text_darkness'])->toBe('dark')
        ->and(ReceiptDesign::forKitchen([])['text_darkness'])->toBe('normal')
        ->and(ReceiptDesign::darknessCss(ReceiptDesign::forKitchen(null)))->toBe('');
});
