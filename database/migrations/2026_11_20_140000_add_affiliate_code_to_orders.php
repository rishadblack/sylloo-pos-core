<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The affiliate code the cashier typed for a sale (erp: ../sylloo-erp-docs/erp/affiliate.md AF5, Services\AffiliateCode):
 * upper-case letters and digits, at most 40, sent with the sale as `Order.affiliate_code`. The office links the sale to
 * that affiliate; a code it does not know never stops the sale (it answers a warning `affiliate_unknown`).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('orders') || Schema::hasColumn('orders', 'affiliate_code')) {
            return;
        }

        Schema::table('orders', function (Blueprint $table) {
            $table->string('affiliate_code', 40)->nullable()->after('note');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('orders') || ! Schema::hasColumn('orders', 'affiliate_code')) {
            return;
        }

        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('affiliate_code');
        });
    }
};
