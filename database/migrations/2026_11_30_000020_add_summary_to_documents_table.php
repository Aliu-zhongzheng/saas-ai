<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Add summary (voucher summary suggestion) and summary_task_id columns to documents.
 * 为 documents 表增加 AI 凭证摘要建议列和关联任务 ID。
 *
 * Summary is produced by AiTask type=voucher_summary — a best-effort, secondary AI call
 * AFTER OCR parse succeeds. Failure never rolls back the OCR result.
 * summary 是 OCR 成功后独立触发的 voucher_summary AI 任务产物——失败不回滚主链路。
 *
 * No indexes on either column: summary is display-only, summary_task_id is a reverse
 * pointer (forward FK lives on ai_tasks.document_id).
 * 不加索引：summary 只做展示，summary_task_id 是反向引用（权威方向在 ai_tasks.document_id）。
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            // AI 生成的凭证摘要建议，仅供会计人工复核参考
            $table->string('summary', 1000)->nullable()->after('item_name')
                ->comment('AI 生成的凭证摘要建议，仅供参考，需会计复核');
            // 生成该摘要的 AI 任务 ID（voucher_summary 类型）
            $table->unsignedBigInteger('summary_task_id')->nullable()->after('summary')
                ->comment('生成该摘要的 AI 任务 ID');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->dropColumn(['summary', 'summary_task_id']);
        });
    }
};
