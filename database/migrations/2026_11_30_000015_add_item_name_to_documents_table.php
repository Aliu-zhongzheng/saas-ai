<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 为 documents 表增加 item_name（货物或应税劳务名称）。
 * 新增列，nullable，位于 counterparty 之后，不建索引（不用于查询，仅为后续摘要生成铺路）。
 *
 * Add item_name column to documents table — for future voucher summary generation.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->string('item_name', 255)->nullable()->after('counterparty')
                ->comment('货物或应税劳务名称，取自发票明细首行；用于凭证摘要生成');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->dropColumn('item_name');
        });
    }
};
