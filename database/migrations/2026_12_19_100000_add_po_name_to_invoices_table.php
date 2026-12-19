<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Holds `POName` from get_outstanding. `po_no` cannot be reused: the sync
     * writes the voucher narration into it.
     */
    public function up(): void
    {
        if (Schema::hasTable('invoices') && ! Schema::hasColumn('invoices', 'po_name')) {
            Schema::table('invoices', function (Blueprint $table) {
                $table->string('po_name')->nullable()->after('po_no');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('invoices') && Schema::hasColumn('invoices', 'po_name')) {
            Schema::table('invoices', function (Blueprint $table) {
                $table->dropColumn('po_name');
            });
        }
    }
};
