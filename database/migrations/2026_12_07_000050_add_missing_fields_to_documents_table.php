<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            // Machine keys of fields the parser could not read, e.g. ["amount","invoice_date"].
            // Deliberately separate from risk_level: missing data is a to-do, not a risk.
            $table->json('missing_fields')->nullable()->after('risk_flag_count');
        });
    }

    public function down(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->dropColumn('missing_fields');
        });
    }
};
