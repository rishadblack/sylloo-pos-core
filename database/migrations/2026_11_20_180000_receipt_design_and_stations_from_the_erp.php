<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The receipt design, the kitchen stations and the scale-barcode rules come from the ERP now
 * (../sylloo-erp-docs/pos/receipt-design.md, owner 2026-11-20: all fresh, nothing set on a till is taken over):
 * the till's own design rows, its kitchen stations and its scale-barcode rules are deleted, and the stations pulled
 * from the ERP (`PosKitchenStation`) get their table. The printer choices stay. LocalDataReset empties the table with
 * every other one.
 */
return new class extends Migration
{
    /**
     * The settings this update deletes: the design the till kept, its stations and its scale rules.
     *
     * @var list<string>
     */
    public const DELETED_SETTINGS = [
        'receipt_layout', 'receipt_font_size',
        'receipt_show_logo', 'receipt_show_slogan', 'receipt_show_outlet_name', 'receipt_show_address',
        'receipt_show_contact', 'receipt_show_email', 'receipt_show_website', 'receipt_show_vat_no',
        'receipt_show_cashier', 'receipt_show_customer', 'receipt_show_note', 'receipt_show_barcode',
        'receipt_show_code', 'receipt_show_unit', 'receipt_show_line_discount', 'receipt_show_line_vat',
        'receipt_show_serials', 'receipt_show_warranty', 'receipt_show_amount_in_words', 'receipt_reprint_mark',
        'receipt_header_text', 'receipt_footer_text', 'receipt_barcode_type',
        'kitchen_stations',
        'scale_barcode_prefixes', 'scale_barcode_kind', 'scale_barcode_item_digits', 'scale_barcode_decimals',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('kitchen_stations')) {
            Schema::create('kitchen_stations', function (Blueprint $table) {
                $table->ulid('id')->primary();
                $table->string('name', 191);
                $table->boolean('default')->default(false);
                $table->unsignedInteger('sort')->default(0);
                $table->json('category_ids')->nullable();
                $table->timestamps();
            });
        }

        if (Schema::hasTable('settings')) {
            DB::table('settings')->whereIn('parameter', self::DELETED_SETTINGS)->delete();
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('kitchen_stations');
    }
};
