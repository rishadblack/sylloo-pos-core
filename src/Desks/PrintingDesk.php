<?php

namespace Rishadblack\SyllooPosCore\Desks;

use Rishadblack\SyllooPosCore\Models\Order;
use Rishadblack\SyllooPosCore\Models\Setting;
use Rishadblack\SyllooPosCore\Services\CashDrawer;
use Rishadblack\SyllooPosCore\Services\ReceiptPrintService;

/**
 * The till's printer choices as plain values (the Android Printer screen; the PC keeps them on its Settings page): the
 * receipt printer, the paper width, the copies, what happens after a sale (ask, print at once, never) and when the
 * cash drawer opens. After a sale it says whether to print at once and whether to open the drawer. The printer is
 * whatever text the till's ReceiptPrinter understands (a Windows printer name, or a phone target such as `bt:MAC`);
 * this desk never talks to a printer.
 */
class PrintingDesk
{
    /** @var list<string> */
    public const PAPERS = ['outlet', '58', '80'];

    /** @var list<string> */
    public const AFTER_SALE = ['ask', 'always', 'never'];

    public const MAX_COPIES = 3;

    public function __construct(protected ReceiptPrintService $receipts) {}

    /**
     * @return array{printer: ?string, paper: string, paper_width: int, copies: int, after_sale: string, drawer: string}
     */
    public function choices(): array
    {
        $settings = $this->receipts->settings();

        return [
            'printer' => $settings['printer'],
            'paper' => (string) $settings['paper_width_setting'],
            'paper_width' => (int) $settings['paper_width'],
            'copies' => min(self::MAX_COPIES, (int) $settings['copies']),
            'after_sale' => in_array($settings['auto_print'], self::AFTER_SALE, true) ? (string) $settings['auto_print'] : 'ask',
            'drawer' => CashDrawer::mode(),
        ];
    }

    /**
     * Keep the receipt printer; null or blank forgets it.
     */
    public function choosePrinter(?string $printer): void
    {
        Setting::put('receipt_printer', filled($printer) ? trim((string) $printer) : null);
    }

    /**
     * Keep one choice. An unknown value is ignored, so a bad tap never breaks the receipt.
     */
    public function choose(string $choice, string|int $value): bool
    {
        $value = (string) $value;

        [$parameter, $allowed] = match ($choice) {
            'paper' => ['receipt_paper_width', self::PAPERS],
            'after_sale' => ['receipt_auto_print', self::AFTER_SALE],
            'drawer' => [CashDrawer::SETTING, array_keys(CashDrawer::MODES)],
            'copies' => ['receipt_copies', array_map('strval', range(1, self::MAX_COPIES))],
            default => [null, []],
        };

        if ($parameter === null || ! in_array($value, $allowed, true)) {
            return false;
        }

        Setting::put($parameter, $value);

        return true;
    }

    /**
     * What a saved sale asks of the printer: print at once (the "always" choice with a printer chosen), and open the
     * drawer (CashDrawer::opensFor).
     *
     * @return array{print: bool, ask: bool, drawer: bool}
     */
    public function afterSale(Order $order): array
    {
        $choices = $this->choices();
        $hasPrinter = filled($choices['printer']);

        return [
            'print' => $hasPrinter && $choices['after_sale'] === 'always',
            'ask' => $choices['after_sale'] === 'ask',
            'drawer' => $hasPrinter && app(CashDrawer::class)->opensFor($order),
        ];
    }

    /**
     * Open the drawer now (a test, or after a sale); whether the printer took the kick.
     */
    public function openDrawer(): bool
    {
        return app(CashDrawer::class)->open();
    }
}
