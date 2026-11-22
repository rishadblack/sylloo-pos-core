<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The coupon the cashier typed for a sale and the discount the till took off for it (Services\CouponCode; erp:
 * ../sylloo-erp-docs/pos/features.md "Coupons"), sent with the sale as `Order.coupon_code` and
 * `Order.coupon_discount` (0 = none taken, e.g. offline). The office records the coupon; one it can not use never
 * stops the sale (it answers a warning `coupon_refused`).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('orders')) {
            return;
        }

        Schema::table('orders', function (Blueprint $table) {
            if (! Schema::hasColumn('orders', 'coupon_code')) {
                $table->string('coupon_code', 100)->nullable();
            }

            if (! Schema::hasColumn('orders', 'coupon_discount')) {
                $table->decimal('coupon_discount', 20, 6)->nullable();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('orders')) {
            return;
        }

        Schema::table('orders', function (Blueprint $table) {
            foreach (['coupon_code', 'coupon_discount'] as $column) {
                if (Schema::hasColumn('orders', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
