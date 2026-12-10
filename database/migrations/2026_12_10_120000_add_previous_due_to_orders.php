<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Previous due on the sale receipt (owner 2026-12-10, erp: ../sylloo-erp-docs/erp/order-design.md "Previous due on
 * prints"): what the customer owed just before a sale, as this till knew it when the sale was completed
 * (Services\CustomerCredit::previousDueOf()). Kept on the sale so a reprint prints the same; this till's own, never
 * sent to the ERP (PushErpJob::LOCAL_ONLY_FIELDS). Empty on a walk-in sale, a return, an office order and a sale made
 * before this column: the receipt then prints no Previous due rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('orders') || Schema::hasColumn('orders', 'previous_due')) {
            return;
        }

        Schema::table('orders', function (Blueprint $table) {
            $table->decimal('previous_due', 20, 6)->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('orders') || ! Schema::hasColumn('orders', 'previous_due')) {
            return;
        }

        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('previous_due');
        });
    }
};
