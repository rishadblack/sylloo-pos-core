<?php

use Rishadblack\SyllooPosCore\Services\ReceiptDesign;

/*
 * The ERP's shipped receipt options (tests/fixtures/erp, copied from the ERP) against ReceiptDesign, so the ERP and the
 * tills cannot drift (../sylloo-erp-docs/pos/receipt-design.md, RD5): every ERP id is mapped (or listed in
 * ReceiptDesign::IGNORED with why), every mapped id is one the ERP ships, and the defaults are the ERP's.
 */

/**
 * One shipped options file of the ERP as id => default.
 *
 * @return array<string, mixed>
 */
function erpShippedOptions(string $file): array
{
    $json = json_decode((string) file_get_contents(__DIR__.'/../fixtures/erp/'.$file), true, flags: JSON_THROW_ON_ERROR);

    return collect($json['settings'])->mapWithKeys(fn (array $setting) => [$setting['id'] => $setting['default']])->all();
}

dataset('erp receipt files', ['pos_receipt.json', 'pos_return_receipt.json']);

it('maps every option id the ERP ships, or ignores it on purpose', function (string $file) {
    $shipped = array_keys(erpShippedOptions($file));
    $known = [...array_values(ReceiptDesign::OPTIONS), ...array_keys(ReceiptDesign::IGNORED)];

    expect(array_values(array_diff($shipped, $known)))->toBe([], "{$file}: ERP ids the till does not know")
        ->and(array_values(array_diff(array_values(ReceiptDesign::OPTIONS), $shipped)))->toBe([], "{$file}: till ids the ERP does not ship")
        ->and(array_intersect(array_keys(ReceiptDesign::IGNORED), array_values(ReceiptDesign::OPTIONS)))->toBe([]);
})->with('erp receipt files');

it('has the ERP\'s shipped sale defaults', function () {
    expect(ReceiptDesign::fromOptions(erpShippedOptions('pos_receipt.json')))->toBe(ReceiptDesign::DEFAULTS);
});

it('has the ERP\'s shipped return defaults', function () {
    $shipped = erpShippedOptions('pos_return_receipt.json');

    expect(ReceiptDesign::forReturn($shipped, []))->toBe(ReceiptDesign::forReturn(null, []))
        ->and(ReceiptDesign::forReturn(null, [])['title'])->toBe($shipped['title'])
        ->and(ReceiptDesign::forReturn(null, [])['footer_text'])->toBe($shipped['footer_note']);
});
