<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the office did with a shift's cash handover (RegisterSync, ../sylloo-erp-docs/erp/cash-handover.md): in transit
 * (1), accepted (2) or refused by the accountant with a reason (3, owner 2026-12-10: the cash went back to the
 * counter), with when and why it was refused.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shifts', function (Blueprint $table) {
            $table->unsignedTinyInteger('handover_status')->nullable()->after('handover_account');
            $table->timestamp('handover_refused_at')->nullable()->after('handover_status');
            $table->string('handover_refuse_reason', 500)->nullable()->after('handover_refused_at');
        });
    }

    public function down(): void
    {
        Schema::table('shifts', function (Blueprint $table) {
            $table->dropColumn(['handover_status', 'handover_refused_at', 'handover_refuse_reason']);
        });
    }
};
