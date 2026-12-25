{{--
    The receipt shared by every layout (ReceiptPrintService::LAYOUTS): header, sale details, totals, payments and
    footer. A layout fills in `items` and may hide the logo (`compact`). Every value is escaped: names and notes come
    from users. The ERP's title and words (`title`, `label_*`, ReceiptDesign) replace the till's own when set; a blank
    one prints the till's own. A return gets the return receipt's design (ReceiptPrintService::render). Thermal printers can't print to the paper's edges: 58 mm rolls print about 48 mm, 80 mm about 72 mm.
--}}
@php
    $narrow = $paperWidth === 58;
    $content = $narrow ? 48 : 72;
    $fontSize = ($narrow ? 10 : 11.5) * ($options['font_size'] === 'large' ? 1.2 : 1);
    $showLogo = ($options['show_logo'] ?? false) && ($layout ?? 'standard') !== 'compact' && filled($shop['logo'] ?? null);
    $contact = $order['contact'] ?? null;
    $isWalkIn = ! $contact || ! empty($contact['is_walk_in']);
    $isReturn = (bool) ($order['is_return'] ?? false);
    $word = fn (string $key, string $own): string => filled($options[$key] ?? null) ? (string) $options[$key] : $own;
    $shows = fn (string $key): bool => (bool) ($options[$key] ?? true);
    $title = $word('title', $isReturn ? 'Refund Receipt' : 'Sales Receipt');
    $previousDueChoice = (string) ($options['show_previous_due'] ?? 'show');
    $showsPreviousDue = ! $isReturn && ! $isWalkIn && ($order['previous_due'] ?? null) !== null && $previousDueChoice !== 'hide'
        && ($previousDueChoice !== 'not_zero' || (float) ($order['previous_due_value'] ?? 0) != 0);
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>{{ $title }} {{ $order['code'] }}</title>
    <style>
        @page { size: {{ $paperWidth }}mm auto; margin: 0; }
        * { box-sizing: border-box; }
        html, body { margin: 0; padding: 0; background: #fff; }
        body {
            width: {{ $content }}mm;
            margin: 0 auto;
            padding: 3mm 0 5mm;
            color: #000;
            font-family: "Courier New", Courier, monospace;
            font-size: {{ $fontSize }}px;
            line-height: 1.35;
            {{ \Rishadblack\SyllooPosCore\Services\ReceiptDesign::darknessCss($options) }}
        }
        .center { text-align: center; }
        .right { text-align: right; }
        .bold { font-weight: bold; }
        .muted { font-size: 0.9em; }
        .logo { display: block; max-width: 60%; max-height: 18mm; margin: 0 auto 2mm; }
        .shop-name { font-size: 1.45em; font-weight: bold; letter-spacing: 0.5px; }
        .title { margin: 2mm 0 1mm; font-size: 1.1em; font-weight: bold; letter-spacing: 1px; text-transform: uppercase; }
        .reprint { margin: 1mm 0; padding: 0.5mm 0; border: 1px solid #000; font-weight: bold; letter-spacing: 2px; }
        .rule { margin: 1.5mm 0; border: 0; border-top: 1px dashed #000; }
        .rule-double { margin: 1.5mm 0; border: 0; border-top: 3px double #000; }
        table { width: 100%; border-collapse: collapse; }
        td, th { padding: 0.4mm 0; vertical-align: top; }
        th { font-weight: bold; text-align: left; }
        .meta td:first-child { width: 38%; white-space: nowrap; }
        .items .qty { width: {{ $narrow ? 18 : 16 }}%; text-align: center; }
        .items .amount { width: {{ $narrow ? 30 : 26 }}%; text-align: right; white-space: nowrap; }
        .items .item-sub { font-size: 0.88em; }
        .totals td:last-child { text-align: right; white-space: nowrap; }
        .grand td { padding: 1mm 0; font-size: 1.25em; font-weight: bold; }
        .words { margin-top: 1mm; font-size: 0.85em; text-transform: capitalize; }
        .barcode { display: block; max-width: 90%; height: 12mm; margin: 2mm auto 0; }
        .footer { margin-top: 2mm; }
    </style>
</head>
<body>
    <div class="center">
        @if ($showLogo)
            <img class="logo" src="{{ $shop['logo'] }}" alt="">
        @endif
        @if (filled($shop['name'] ?? null))
            <div class="shop-name">{{ $shop['name'] }}</div>
        @endif
        @if (($options['show_slogan'] ?? false) && filled($shop['sologan'] ?? null))
            <div class="muted">{{ $shop['sologan'] }}</div>
        @endif
        @if (($options['show_address'] ?? false) && filled($shop['address'] ?? null))
            <div class="muted">{{ $shop['address'] }}</div>
        @endif
        @if (($options['show_contact'] ?? false) && filled($shop['mobile'] ?? $shop['phone'] ?? null))
            <div class="muted">Tel: {{ $shop['mobile'] ?? $shop['phone'] }}</div>
        @endif
        @if (($options['show_email'] ?? false) && filled($shop['email'] ?? null))
            <div class="muted">{{ $shop['email'] }}</div>
        @endif
        @if (($options['show_website'] ?? false) && filled($shop['website_address'] ?? null))
            <div class="muted">{{ $shop['website_address'] }}</div>
        @endif
        @if (($options['show_vat_no'] ?? false) && filled($shop['vat_reg_no'] ?? null))
            <div class="muted">{{ $word('label_shop_vat', 'VAT/BIN:') }} {{ $shop['vat_reg_no'] }}</div>
        @endif
        @if (filled($options['header_note'] ?? null))
            <div class="muted">{{ $options['header_note'] }}</div>
        @endif
        @if (filled($options['header_text'] ?? null))
            <div class="muted bold">{{ $options['header_text'] }}</div>
        @endif
        <div class="title">{{ $title }}</div>
        @if ($reprint)
            <div class="reprint">REPRINT</div>
        @endif
    </div>

    <hr class="rule">

    <table class="meta">
        <tr><td>{{ $word('label_no', 'Receipt No') }}</td><td>: <span class="bold">{{ $order['code'] }}</span></td></tr>
        <tr><td>{{ $word('label_date', 'Date') }}</td><td>: {{ $order['order_date'] }}</td></tr>
        @if (($options['show_outlet_name'] ?? false) && filled($shop['outlet_name'] ?? null) && ($shop['outlet_name'] ?? null) !== ($shop['name'] ?? null))
            <tr><td>{{ $word('label_outlet', 'Outlet') }}</td><td>: {{ $shop['outlet_name'] }}</td></tr>
        @endif
        @if (filled($order['table_name'] ?? null))
            <tr><td>Table</td><td>: {{ $order['table_name'] }}</td></tr>
        @endif
        @if (filled($order['return_of_code'] ?? null))
            <tr><td>Return of</td><td>: {{ $order['return_of_code'] }}</td></tr>
        @endif
        @if (($order['is_return'] ?? false) && filled($order['refund_reason'] ?? null))
            <tr><td>Reason</td><td>: {{ $order['refund_reason'] }}</td></tr>
        @endif
        @if (($options['show_cashier'] ?? false) && filled($order['order_by'] ?? null))
            <tr><td>{{ $word('label_served_by', 'Cashier') }}</td><td>: {{ $order['order_by'] }}</td></tr>
        @endif
        @if (($options['show_customer'] ?? false) && ! $isWalkIn)
            <tr><td>{{ $word('label_customer', 'Customer') }}</td><td>: {{ $contact['name'] }}</td></tr>
        @endif
        @if (($options['show_customer_mobile'] ?? false) && ! $isWalkIn && filled($contact['mobile'] ?? null))
            <tr><td>{{ $word('label_mobile', 'Mobile') }}</td><td>: {{ $contact['mobile'] }}</td></tr>
        @endif
    </table>

    <hr class="rule">

    @yield('items')

    <hr class="rule">

    <table class="totals">
        @if ($shows('show_total_subtotal'))
            <tr>
                <td>{{ $word('label_total_subtotal', 'Subtotal') }}{{ (float) $order['vat_amount'] > 0 ? ' excl. VAT' : '' }} ({{ $order['total_qty'] + 0 }} {{ $order['total_qty'] == 1 ? 'item' : 'items' }})</td>
                <td>{{ $order['subtotal'] }}</td>
            </tr>
        @endif
        @if ($shows('show_total_discount') && (float) $order['discount_amount'] > 0)
            <tr><td>{{ $word('label_total_discount', 'Discount') }}</td><td>-{{ $order['discount_amount'] }}</td></tr>
        @endif
        @if ($shows('show_total_vat') && (float) $order['vat_amount'] > 0)
            <tr><td>{{ $word('label_total_vat', 'VAT') }}</td><td>{{ $order['vat_amount'] }}</td></tr>
        @endif
        @if ($shows('show_total_charges') && (float) $order['shipping_charge'] > 0)
            <tr><td>Delivery charge</td><td>{{ $order['shipping_charge'] }}</td></tr>
        @endif
        @if ($shows('show_total_charges') && (float) $order['additional_charge'] > 0)
            <tr><td>{{ $order['additional_charge_details'] ?: $word('label_total_charges', 'Additional charge') }}</td><td>{{ $order['additional_charge'] }}</td></tr>
        @endif
        @if ($shows('show_total_rounding') && (float) ($order['rounding_amount'] ?? 0) != 0)
            <tr><td>{{ $word('label_total_rounding', 'Rounding') }}</td><td>{{ $order['rounding_amount'] }}</td></tr>
        @endif
    </table>

    @if (! empty($order['exchange']))
        <hr class="rule">
        <div class="bold">Exchange: returned ({{ $order['exchange']['code'] }})</div>
        <table class="totals">
            @foreach ($order['exchange']['items'] as $returned)
                <tr><td>{{ $returned['name'] }} × {{ $returned['quantity'] + 0 }}</td><td>-{{ $returned['amount'] }}</td></tr>
            @endforeach
        </table>
    @endif

    <hr class="rule-double">

    <table class="totals grand">
        <tr><td>{{ $word('label_total', $isReturn ? 'REFUND' : 'TOTAL') }}</td><td>{{ numberFormat($order['net_amount'], true) }}</td></tr>
    </table>

    <hr class="rule">

    <table class="totals">
        @foreach ($order['transactions'] as $transaction)
            <tr><td>{{ $transaction['payment_method'] ?: 'Payment' }}{{ filled($transaction['card_last4'] ?? null) ? ' ****'.$transaction['card_last4'] : '' }}{{ filled($transaction['ref'] ?? null) ? ' · '.$transaction['ref'] : '' }}</td><td>{{ $transaction['amount'] }}</td></tr>
        @endforeach
        <tr class="bold"><td>{{ ($order['is_return'] ?? false) ? 'Refunded' : 'Paid' }}</td><td>{{ $order['paid_amount'] }}</td></tr>
        @if ((float) $order['pay_change_amount'] > 0)
            <tr><td>Change</td><td>{{ $order['pay_change_amount'] }}</td></tr>
        @endif
        @if ($shows('show_total_due') && (float) $order['due_amount'] > 0)
            {{-- A return's due is taken off what is owed: its own words, never the sale's Due. --}}
            <tr class="bold"><td>{{ $isReturn ? 'Off the amount owed' : $word('label_total_due', 'Due') }}</td><td>{{ $order['due_amount'] }}</td></tr>
            @if (filled($order['due_date'] ?? null))
                <tr><td>Due date</td><td>{{ $order['due_date'] }}</td></tr>
            @endif
        @endif
        {{-- What the customer owed before this sale and owes with it, as at the sale (option show / not_zero / hide, as the ERP's receipt). --}}
        @if ($showsPreviousDue)
            <tr><td>{{ $word('label_previous_due', 'Previous due') }}</td><td>{{ $order['previous_due'] }}</td></tr>
            <tr class="bold"><td>{{ $word('label_total_balance', 'Total due') }}</td><td>{{ $order['total_due'] }}</td></tr>
        @endif
    </table>

    @if ($amountInWords !== '')
        <div class="words">In words: {{ Str::ucfirst(Str::lower($amountInWords)) }}</div>
    @endif

    @if (($options['show_note'] ?? false) && filled($order['note'] ?? null))
        <hr class="rule">
        <div class="muted">Note: {{ $order['note'] }}</div>
    @endif

    <hr class="rule">

    <div class="center footer">
        @foreach ($footerLines as $line)
            <div @class(['bold' => $loop->first])>{{ $line }}</div>
        @endforeach
        @if (($options['show_barcode'] ?? false) && filled($order['barcode'] ?? null))
            <img class="barcode" src="{{ $order['barcode'] }}" alt="{{ $order['code'] }}">
            <div class="muted">{{ $order['code'] }}</div>
        @endif
        @if ($options['show_print_time'] ?? false)
            <div class="muted print-time" style="margin-top: 2mm;">Printed {{ now()->format('d M Y h:i A') }}</div>
        @endif
        <div class="muted" @style(['margin-top: 2mm' => ! ($options['show_print_time'] ?? false)])>Powered by Sylloo</div>
        {{-- The partner who brought the business in (client-branding.md). --}}
        @if (filled($shop['partner_name'] ?? null))
            <div class="muted">Partner: {{ $shop['partner_name'] }}</div>
        @endif
    </div>
</body>
</html>
