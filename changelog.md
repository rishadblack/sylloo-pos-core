# Changelog

All notable changes to `rishadblack/sylloo-pos-core` are documented in this file.

## 1.7.1 - 2026-12-30

- A till closed or restarted while a background job ran (push, heartbeat, remote config, member PINs, diagnosis) no
  longer reports "attempted too many times": the job is run again by the next worker (`$tries = 3`), and a real error
  still ends it at once (`$maxExceptions = 1`).

## 1.7.0 - 2026-12-29

- **Hold and send to kitchen** (`KitchenDesk::holdAndSend()`, `takeOffHeld()`): a counter order is held and its kitchen
  tickets are made before it is paid; later only what is new goes. A sent line taken off, or a held order discarded
  (`cancelBill()` before `HeldOrdersDesk::discard()`), makes a CANCEL ticket. A held order comes back with its dine-in or
  takeaway (`sale_mode`), and the list says which the kitchen has (`in_kitchen`).
- A resumed held order becomes the sale itself and keeps its number (`SaleDesk::withHeldOrder()`), as on the PC till.
- What the kitchen has of a held order counts against the stock shown, like a table's.

## 1.6.0 - 2026-12-26

- Text `device.opened_in_app` (en, bn): the PC till's sign-in page opened in Sylloo App.

- **A sale whose upload was cut goes up by itself** (`SendHeartbeat`): when the app closed in the middle of an upload, the
  sale waited for the next sale or Sync now; the heartbeat now sends it once the upload is ten minutes old.

- **A customer is found by their mobile number however the office keeps it** (`CustomerDesk::find()`, `add()`,
  `OrdersDesk::today()`): with a dash or a space, the till did not find them and made a second customer.

- **Bangla in Bangla**: stock quantities (`SaleDesk::stockNote()`) in Bangla digits, and a card's last four digits may be
  typed in Bangla. The time of the last copy (`SettingsDesk::backups()`) is the shop's time, not UTC.

- **A refund without a receipt has a maximum** (`SaleReturns::create()`): the office refused a larger one for ever; a line
  below 0 is refused instead of left out of the refund the manager approved.

- **Small till fixes**: a payment or cash move that rounds to 0.00 is refused; an order search by words no longer lists
  every customer with a mobile number (`OrdersDesk::today()`); the discount message names the limit that is really
  checked (`StaffDirectory::discountLimit()`).

- **"Sync now" dials at once** (`SyncDesk::syncNow()`): it did nothing for up to 10 minutes after failed connections,
  because it obeyed the wait of the background calls, even with the internet back.

- **The dues book keeps a customer whose sale was just sent** (`CustomerDesk::duesBook()`): once the Baki sale reached the
  office, the customer left the list (and the total) until the next pull brought newer figures.

- **Amounts have a maximum** (`SaleDesk::MAX_AMOUNT`, 9,999,999,999 as on the PC till): a payment, an extra charge or a
  changed price above it is refused; the cash box took any number, such as a scanned barcode, and gave it back as change.

- **A sale the office can never take is refused at the till** (`SaleDesk::sizeProblem()`, for both tills): a quantity above
  9,999,999, a total above 9,999,999,999 or more than 500 lines was saved and then refused by the ERP on every upload.
  The sale's note is kept to the 2,000 characters the ERP takes.

- **Text darkness** (owner 2026-12-25, `../sylloo-erp-docs/pos/receipt-design.md`): the ERP's receipt option
  `text_darkness` (normal / dark / extra_dark, default normal: prints as before) makes the text bold, or bold and
  thicker, for thermal printers that print Courier New pale. Sale and return receipts and the kitchen ticket each have
  their own; the due collection and the shift report follow the sale receipt.

- **Image downloads** go on after the till was closed or restarted in the middle of one (`CacheErpImages`: 5 tries, one
  exception); before, the job was reported as "attempted too many times".

- **Manager approval** (`../sylloo-erp-docs/pos/speed-security-updates-plan.md` 3.2): `StaffDirectory::approverForPin()`
  needs the chosen staff member; without one it answers `approval_choose_name` and tries the PIN on nobody. Wrong PINs
  count per staff member (5) and per till (10) in the new `ApprovalLockout`, kept in the cache over a restart; the wait
  grows (1, 5, 15, then 60 minutes for a person; 1, then 5 for the till, so nobody can keep the managers out). An
  approval that goes through clears both; a person's own sign-in clears theirs. The `pos-approval-pin` rate limiter
  is gone. New text `approval_wait_minutes`, new words for `approval_choose_name` (en, bn).
- **Faster settings** (1.3): `Setting::valueOf()` and `valuesOf()` read all settings once per request or job
  (`Support\SettingValues`), and again after any write, at the start of a queue job and when another process wrote.
- **Indexes** (2.6): `products` (tiles, brand), `transactions.order_id` and `audit_logs` (user and time). The migration
  only adds.
- **Stock left** (`StockAvailability`): the database adds up the sales that wait for the office, one row per item and unit;
  before, every waiting line was read several times per saved sale (257 -> 150 ms with 1,000 lines waiting).
- **Shift figures**: `ShiftRegister::summary()` reads the same totals in 6 queries at most (14 before).
- **Pulls**: `PullUpdateEvent` goes out at most every 3 seconds while pages come in, and always when the pull ends, fails
  or is cancelled (`Support\PullUpdates`).
- **Logs** (3.4): the sync logs status, code, model and record id in short (`Support\LogText`), never an ERP answer, a
  whole record, a customer or the values of a failed query; the same for what a failed pull or push leaves in
  `failed_jobs`. The support file's logs and sync errors go through `TillDiagnosis::scrub()` too.
- **Signed ERP commands** (3.7): the ERP hands the till a command secret in the heartbeat reply (`data.command_signing`);
  from then on `ErpCommands` runs only commands signed with it, for this terminal, in time and not seen before
  (`Services\CommandTrust`, `Support\CommandSignature`). An ERP that hands out none works as before. The secret is kept
  encrypted in the till's settings and goes with a reset, a release or a new activation.

## 1.5.0 - 2026-12-25

Needs `rishadblack/sylloo-app-base` ^1.3 and, for Send diagnosis, ERP 2.8.6. An older ERP still gets the plain test.

- **Till diagnosis** (`../sylloo-erp-docs/erp/device-api.md` "Connection test"): `device_test` with `diagnose` sends the
  report of the new `TillDiagnosis` (app, till, sync, network, printing, settings without secrets, last steps, last 50
  different warnings and errors; private data taken out); `print_test` prints two test slips per printer. It runs in the
  queue (`DiagnosisRun`, `Jobs\RunDiagnosis`). New contract `PrinterDiagnosis` (default `WindowsPrinterDiagnosis`; the
  phone answers its own). Texts `diagnosis_*` (en, bn).
- **Last steps**: `StepRecorder` keeps the last 100 steps of the till (names and outcomes only, never typed text) in
  `storage/app/till-steps.log`; `LocalDataReset` removes it.
- **Printing without the driver**: new `Printing\EscPos` (raster bytes of a picture, needs gd only when used),
  `Printing\WindowsRawPrinter` (RAW job, virtual printers refused) and `Printing\NetworkPrinter` (`net:ip:port`, private
  addresses only). `print_mode` may be `direct` or `browser`; `ReceiptPrintService::sendHtml()` (kitchen) keeps `direct`
  and is silent for every other mode. `ReceiptPrintService::$problem` holds the reason of a refused print. The drawer
  kick takes a network printer.

## 1.4.0 - 2026-12-13

Refused cash handover on the till. Needs ERP 2.7.43 for `register/sessions` (works without: handovers stay "in transit"
on the till, asked again every 6 hours).

- **Refused cash handover** (owner 2026-12-10, `../sylloo-erp-docs/pos/features.md` "Shifts and cash"): new migration
  `shifts.handover_status` (1 in transit, 2 accepted, 3 refused), `handover_refused_at`, `handover_refuse_reason`, kept
  from the close answer (`RegisterSync::handoverAnswer()`); handovers in transit asked again with
  `POST v1/register/sessions` (`ErpApiService::registerSessions()`, `RegisterSync::checkHandovers()`), at most every
  5 minutes from the heartbeat (`RegisterSync::hasHandoversToCheck()`, not part of `hasWork()`).
- `Shift::HANDOVER_*`, `handoverRefused()`, `cashForNextShift()` (closing float + refused handover once);
  `ShiftDesk::lastClosingFloat()` uses it. `ShiftRegister::handoverRefusedSentence()`; `previousShiftNotice()` says
  "Refused ... Reason: ..." first, and an accepted handover. Texts `shift.handover_refused`, `_no_reason`, `_label`,
  `handover_accepted` (en, bn).

## 1.3.0 - 2026-12-10

Previous due on the sale receipt. Needs ERP 2.7.41 for the option names (works without: the rows show by default).

- **Previous due on the sale receipt** (owner 2026-12-10, `../sylloo-erp-docs/pos/receipt-design.md` "Previous due"): a
  completed sale to a named customer keeps `orders.previous_due` (new migration; set once by `Order`'s `saving` hook,
  `CustomerCredit::previousDueOf()`, local only: `PushErpJob::LOCAL_ONLY_FIELDS`); `CustomerCredit::totalDueOf()`;
  receipt data `previous_due`, `total_due` (+ `_value`); `document.blade.php` prints both after Due. New ERP options
  `show_previous_due` (show / not_zero / hide), `label_previous_due`, `label_total_balance` in `ReceiptDesign`;
  `SettingsDesk::receipt()['previous_due']`, `previousDueLabel()`; texts `till.receipt_switch_show_previous_due*`.
- `CustomerCredit::owed()` counts store credit (advance) used on sales the office did not have yet.

## 1.2.0 - 2026-11-22

Shop rules from the ERP, RD2 (`../sylloo-erp-docs/pos/receipt-design.md`). Needs the ERP's RD1; works with an older ERP
(shipped defaults, no stations, scale barcodes off). **Breaking for the till screens** (PC and Android adapt in RD3/RD4).

- **Receipt design from the ERP:** new `Services\ReceiptDesign`: the terminal profile's `receipt: {version, options}`
  (ERP ids, `show` / `hide` and text) mapped to the till's keys in one table (`ReceiptDesign::OPTIONS`), typed; an
  unknown id is ignored, a missing one takes its default; without an ERP design `ReceiptDesign::DEFAULTS` (the ERP's
  shipped `pos_receipt.json`; the VAT number now shows by default, slogan, outlet name and amount in words are hidden
  by default). `ReceiptPrintService::settings()` = this till's printer keys + the design; `saveSettings()` saves only
  `ReceiptPrintService::PRINTER_KEYS`; new `design()`.
- `Setting::RECEIPT_DEFAULTS` holds only the printer keys (printer, paper width, print mode, copies, margins, offset,
  scale, after sale). `receipt_barcode_type` is gone: receipts always print Code 128.
- **Heartbeat:** a `receipt_version` other than the stored `receipt.version` pulls the profile again
  (`TerminalProfile::receiptVersionDiffers()`); new `TerminalProfile::receipt()`, `scaleBarcode()`.
- **Scale barcodes from the ERP:** `ScaleBarcode::settings()` reads the profile's `scale_barcode` block (off without
  it); the four `scale_barcode_*` settings and the constants `PREFIXES`, `KIND`, `ITEM_DIGITS`, `DECIMALS` are gone.
  New `ScaleBarcode::DEFAULTS`, `fromRules()`.
- **Kitchen stations from the ERP:** new model `Models\KitchenStation` (table `kitchen_stations`), pulled as
  `PosKitchenStation` with the restaurant models (`{id, name, default, sort, category_ids[]}`). Each till keeps only
  the printer of each station (`kitchen_station_printers`, station id => printer) and the fallback switch.
  `KitchenStations::all()` now gives `{id, name, printer, categories, default, sort}`; new `printers()`, `setPrinter()`,
  `setFallbackToReceipt()`; `save()`, `clean()` and `SETTING` are gone. A station without a printer here prints on the
  receipt printer; without stations every ticket goes to the receipt printer headed "Kitchen".
  `KitchenDesk::setStationPrinter()` and `testPrint()` take the station id; `addStation()`, `removeStation()`,
  `toggleStationCategory()`, `makeDefaultStation()` are gone.
- **Settings desk:** the receipt is read-only (`receipt()` adds `from_erp`); `chooseReceipt()`, `switchReceipt()`,
  `setReceiptTexts()`, `exportSettings()`, `settingsFiles()`, `readImport()`, `importSettings()` and the constants
  `MAX_HEADER`, `MAX_FOOTER`, `MAX_FILE_BYTES`, `FONT_SIZES` are gone. `Services\SettingsTransfer` is deleted: the
  settings file (Export / Copy / Import) is no longer made or read; old `sylloo-pos-settings-*.json` files stay untouched.
- **Migration** `2026_11_20_180000_receipt_design_and_stations_from_the_erp`: creates `kitchen_stations` and deletes
  the till's own design rows (`receipt_layout`, `receipt_font_size`, `receipt_show_*`, `receipt_reprint_mark`,
  `receipt_header_text`, `receipt_footer_text`, `receipt_barcode_type`), `kitchen_stations` and `scale_barcode_*`.
  Effect on a live shop: a header line (e.g. "Mushak 6.3"), footer lines or switches set on a till are gone until set in
  the ERP (Settings › Invoice setting › POS receipt); stations must be entered in the ERP and a printer picked again on
  each till; scale prefixes must be entered in the ERP. Printer settings are kept.
- `LocalDataReset`: `COMPUTER_SETTINGS` no longer holds the scale keys; a release keeps the printer keys, the station
  printers and the kitchen fallback.
- Texts: `till.settings_unknown_choice`, `settings_header_long`, `settings_footer_long`, `settings_not_exported`,
  `settings_file_*`, `station_name_needed`, `station_name_taken`, `station_max` are gone; new
  `till.receipt_design_from_erp`, `receipt_design_defaults`, `stations_from_erp` (en, bn).

RD5: the tills honour the ERP's other receipt options. Works with an older ERP (shipped defaults; no return or kitchen
options: as below).

- **More options from the ERP** (`ReceiptDesign::OPTIONS`, same key on the till as the ERP id): `title`, `header_note`
  (line under the address), `show_customer_mobile`, `show_total_subtotal|vat|discount|charges|rounding|due`,
  `show_print_time` and the words `label_no`, `label_date`, `label_outlet`, `label_served_by`, `label_customer`,
  `label_mobile`, `label_shop_vat`, `label_total_subtotal|vat|discount|charges|rounding|due`, `label_total`. Defaults =
  the ERP's shipped `pos_receipt.json`. A word or title is printed as the ERP sends it; a blank one prints the till's own
  ("Sales Receipt", "Receipt No", "Cashier", "VAT/BIN:", "TOTAL"…).
- **Visible changes with the defaults** (matching the ERP's print): title "Receipt", "No.", "Served by", "VAT No.",
  "Total"; the customer's mobile is hidden unless `show_customer_mobile`; the print time is hidden unless
  `show_print_time` (Powered by Sylloo always prints); the outlet name prints as an "Outlet" row under the date, not
  under the shop name.
- **Return receipt design:** optional profile field `receipt.return_options` (same shape as `options`). A return
  prints with it; an id it lacks comes from `options`, except the title (`ReceiptDesign::RETURN_OWN`), then the
  return defaults (`ReceiptDesign::RETURN_DEFAULTS`: "Return Receipt", "Please keep this receipt for your records.").
  New `ReceiptDesign::current('sale'|'return'|'kitchen')`, `forReturn()`, `ReceiptPrintService::returnDesign()`.
- **Kitchen ticket:** optional `receipt.kitchen_options` (`ReceiptDesign::KITCHEN_OPTIONS`: `title`, `show_served_by`,
  `label_served_by`); without it the ticket prints as before (no title, "By"). New `forKitchen()`,
  `ReceiptPrintService::kitchenDesign()`. `receipt.version` covers all three.
- **Due-collection receipt** uses the sale design's words, header note, customer mobile, served-by switch and print time.
- `ReceiptPrintService::SWITCHES` gains `show_customer_mobile`, a "Totals" group and `show_print_time`;
  `SettingsDesk::receipt()` adds `title`, `header_note`, `labels` (the words set); new `SettingsDesk::textLines()`.
- **Shared fixture:** `tests/fixtures/erp/pos_receipt.json`, `pos_return_receipt.json` (copied from the ERP); a test
  fails when an ERP id is neither mapped nor in `ReceiptDesign::IGNORED`, or a default differs.
- Texts: new `till.receipt_group_totals`, `receipt_switch_show_customer_mobile`, `receipt_switch_show_total_*`,
  `receipt_switch_show_print_time`, `receipt_title`, `receipt_header_note`, `receipt_labels` (en, bn).

## 1.1.0 - 2026-11-18

- **"Use another code" is the full release** (base: This device, 2026-11-18): `TillScreens` no longer says `released`
  itself on "Use another code"; the base's release does it after the sales were sent and the till was wiped
  (`TerminalReleaseSteps`).

Gap #1 steps 1–3 (`../sylloo-erp-docs/pos/android-on-core.md`).

- **Payment reference on a desk sale:** `SaleDesk::complete()` takes `$ref` (transaction ID or slip number, trimmed to
  100 characters) and `$cardLast4` (kept only when it is four digits and the method is a card); before, both were always
  empty. New `PaymentMethod::isCard()` (kind `card`, or a name with "card" from an ERP that sends no kind). The Android
  till's Pay asks for both, as the PC till does.

- **Barcode without gd:** `milon/barcode` leaves `composer.json` (it needs `ext-gd`, which the Android till's PHP lacks).
  Receipts print Code 128 only: `Support\Barcode\Code128Svg` (moved from the Android till, now with code set C for
  runs of 4+ digits; a character outside the code sets gives no barcode). New contract `Contracts\ReceiptBarcode`,
  default `Defaults\Code128ReceiptBarcode` (any other `receipt_barcode_type` is drawn as Code 128);
  `Receipts\ReceiptOrderData` calls it. A till that still loads milon's service provider keeps working (it is unused).
- **Queue names:** config `queues` (`push`, `pull`, `images`, `default`; defaults unchanged). `Support\TillQueues`;
  every job reads its queue there, and `TillScreens`, `ErpOrderedReset`, `TerminalReleaseSteps` and `LocalDataReset`
  start and stop the workers it names. A till with one worker maps them all to `default`.
- **Reset:** config `reset.kept_tables` (default `['migrations']`, `migrations` always kept);
  `LocalDataReset::keptTables()`.
- **Drawer:** new contract `Contracts\DrawerKick` (`kick(array $bytes, ?string $printer): bool`). The PowerShell RAW
  print moved unchanged to `Defaults\WindowsRawDrawerKick`, the default; `Services\CashDrawer::open()` hands the kick
  to it.
- `Casts\TolerantEncrypted` encrypts with `Model::currentEncrypter()` (a till's `Model::encryptUsing()`, else `Crypt`).
- `ReceiptPrintService::printableLogo()` reads the logo type from the file extension (png, jpg, jpeg, gif, webp, svg),
  not fileinfo; another type prints no logo. `sampleOrder()` takes the cashier (the signed-in user while a till passes
  none, as the PC till's Settings screen still does).
- **First desk:** `Desks\SaleDesk` and `Desks\SaleRefused` (moved from the Android till's T0): plain values in and
  out. The write is the new action `Actions\CompleteSale`: one transaction with the order, lines, payments,
  `SaleChain::seal()` and `PushErpJob`; `created_by` = the cashier given, `shift_id` = that cashier's open shift.
  `Models\Product::findByScannedBarcode()` (barcode before product code). Sentences `till.*` (en, bn). The PC till's
  `Terminal` does not use the desk yet.
- **Shift, customer, orders and Baki desks** (Android till, 2026-11-18), plain values in, a sentence out:
  `Desks\ShiftDesk` (open with a float, cash in / out with a reason and a category, the drawer right for cash out, the
  live close with the cash handover, `closedSentence()`, `saleProblem()` "Open your shift before selling."),
  `Desks\CustomerDesk` (find by mobile or name, recent, quick add with name and mobile, the dues book),
  `Desks\OrdersDesk` (today's orders with All / Not sent / Baki / Held), `Desks\ShiftRefused`,
  `Desks\CustomerRefused`. `SaleDesk::forContact()`, `contactId()`, `isWalkIn()`, `bakiFigures()`, `bakiProblem()`,
  `completeOnBaki()` (part paid in cash, the rest owed until the due date; `SaleDueDate` fills it; over the credit
  limit only with the `credit_limit` right, audited). `CompleteSale` stores `due_date` when something is owed.
  `StaffDirectory::cashierMay()` and `AuditTrail::record()` take the cashier / user id instead of the session's.
  New sentences in `till.*` and `shift.*` (en, bn). No table, column or push/pull change.
- `Services\SaleDueDate`: a sale left partly or wholly due gets its due date by itself: the customer's credit term in
  days, else 30 days (owner decision 2026-11-18). Not used by the PC till yet (it asks the cashier for a date).
- `Jobs\PullStart` keeps the unique id it was queued with (`queuedUniqueId`). `handle()` fills in the sync dates and
  the pricing models, so the id worked out again after the run missed the unique lock, which then held for 600 s: every
  pull asked for meanwhile (the sign-in's pull, Sync now, the heartbeat) was dropped. A first pull before sign-in ("no
  cashier… the pull waits") so blocked the sign-in's pull on a new till. Test `PullStartUniqueLockTest`.
- Cash handover to the main office at the close of a shift (owner "Yes, add it", 2026-11-18;
  `../sylloo-erp-docs/erp/cash-handover.md` §4). New migration `2026_11_18_150000_add_cash_handover_to_shifts`
  (`shifts.handover_amount`, `shifts.handover_account`). `ShiftRegister::close()` takes the handover as a fourth
  argument and refuses one that is negative or more than the counted cash; `handoverProblem()`, `closingFloat()` and
  `previousShiftNotice()` give every till's Close shift screen the same check, float and office answer.
  `Shift::hasHandover()`, `Shift::closingFloat()`. Texts `shift.*` (en, bn). The Z report prints the handover and the
  closing float.
- **Push contract change:** `Jobs\RegisterSync` sends `handover_amount` with `register/close`, keeps the main-office
  account of the answer (`session.handover.to_account`), tries the close again on `cash_in_transit_not_set` and
  `main_cash_not_set`, and refuses for good on `handover_too_large`. An office answer without `session.handover` after a
  handover tells the cashier to hand the cash over by hand. Tests `ShiftHandoverTest`.

## 1.0.1 - 2026-11-18

- The release now ships `resources/lang/vendor/sylloo-app-base` (the till's own words for the shared device screens).
  `.gitignore` had hidden it with a bare `vendor` line; it now ignores only the top `/vendor`.

## 1.0.0 - 2026-11-18

- First version: moved from the Sylloo POS PC till without a change of behaviour (T1, 2026-11-18). The till's models,
  casts, migrations, seeders, factories, services, sync jobs, events, receipt layouts and data, and texts (en, bn) now
  live under `Rishadblack\SyllooPosCore\…`. Table and column names, the push/pull contract and the ERP calls are as
  before.
- Contracts for the platform: `TillSettings` (facade `Facades\Settings`), `QueueWorkers` (facade
  `Facades\QueueWorker`), `ReceiptPrinter`, `CustomerDisplayScreen`, `TillScreenFace`; defaults that keep settings in
  memory and print, show and start nothing.
- `Screens\TillScreens`: the decisions of the till's shared screens (the "almost ready" state, the fresh start on a new
  activation code, sign in).
- The base's till contracts answered here: device state, cashiers as members, release steps, and the till's classes
  over the base's.
