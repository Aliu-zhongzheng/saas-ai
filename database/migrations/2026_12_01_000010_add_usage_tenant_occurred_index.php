<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Batch 10 — 用量统计面板依赖 occurred_at 做时间范围聚合。
     * 新增复合索引 (tenant_id, occurred_at) 让 trend/summary 的
     * whereBetween(tenant_id, occurred_at) 查询走索引，避免全表扫。
     */
    public function up(): void
    {
        Schema::table('usage_records', function (Blueprint $table) {
            $table->index(['tenant_id', 'occurred_at'], 'idx_usage_tenant_occurred');
        });
    }

    public function down(): void
    {
        Schema::table('usage_records', function (Blueprint $table) {
            $table->dropIndex('idx_usage_tenant_occurred');
        });
    }
};
