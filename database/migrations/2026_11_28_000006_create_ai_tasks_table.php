<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('ai_tasks', function (Blueprint $table) {
            $table->bigIncrements('id')->comment('自增主键');
            $table->unsignedBigInteger('tenant_id')->comment('所属租户；权限与统计：租户隔离、用量汇总');
            $table->unsignedBigInteger('client_id')->nullable()->comment('关联客户（知识库问答时可为空）');
            $table->unsignedBigInteger('document_id')->nullable()->comment('关联单据（OCR / 摘要 / 风险筛查时有值）');
            $table->string('type', 32)->comment('任务类型：ocr_extract / voucher_summary / risk_check / kb_query / kb_embedding；统计：业务用量结构');
            $table->string('provider', 20)->comment('模型供应商：qwen / deepseek / aliyun_ocr；统计与对账：供应商用量与单价');
            $table->string('model', 64)->comment('具体模型名；对账：单价查表键');
            $table->unsignedTinyInteger('status')->default(1)->comment('任务状态：1 排队 / 2 执行中 / 3 成功 / 4 失败 / 5 超时 / 6 已取消；统计：成功率与耗时');
            $table->unsignedTinyInteger('priority')->default(0)->comment('优先级：0 普通 / 1 高；队列抢占顺序');
            $table->string('prompt_version', 32)->comment('提示词版本号；合规：问题追溯时定位当时使用的提示词版本');
            $table->json('input_snapshot')->nullable()->comment('入参快照（JSON，脱敏）；合规：判定依据留痕');
            $table->json('output_payload')->nullable()->comment('结构化输出（摘要文本、风险条目、问答答案）');
            $table->unsignedInteger('input_tokens')->nullable()->comment('输入 token 数；统计与对账：成本归因');
            $table->unsignedInteger('output_tokens')->nullable()->comment('输出 token 数；统计与对账：成本归因');
            $table->unsignedInteger('total_tokens')->nullable()->comment('总 token 数（冗余，便于聚合）；对账：月度额度扣减依据');
            $table->decimal('cost_amount', 12, 4)->nullable()->comment('本次调用成本（元）；对账：实时成本展示');
            $table->unsignedInteger('latency_ms')->nullable()->comment('耗时（毫秒）；统计：性能监控，用于供应商选型');
            $table->unsignedTinyInteger('retry_count')->default(0)->comment('重试次数；统计：稳定性；风控：上限 2 次防烧钱');
            $table->string('error_code', 40)->nullable()->comment('错误码（供应商或业务错误码）');
            $table->string('error_message', 255)->nullable()->comment('错误信息（脱敏）');
            $table->char('idempotency_key', 36)->unique('uniq_ai_tasks_idempotency_key')->comment('幂等键（前端一次操作一个 UUID）；对账：防重复提交导致重复扣费');
            // Audit-trail "person" field — no FK, member is just an id reference.
            // 审计留痕"人"字段不加外键，成员 id 仅作引用
            $table->unsignedBigInteger('requested_by')->comment('发起人 member_id；权限：责任归属；统计：成员用量排行');
            $table->timestamp('queued_at')->comment('入队时间；统计：排队时长');
            $table->timestamp('started_at')->nullable()->comment('开始执行时间；统计：处理时长');
            $table->timestamp('finished_at')->nullable()->comment('结束时间；统计：时效');

            // Timestamps — per-column comment. // 时间戳
            $table->timestamp('created_at')->nullable()->comment('创建时间');
            $table->timestamp('updated_at')->nullable()->comment('更新时间');

            // Indexes — all explicitly named. // 索引，全部显式命名
            // idempotency_key unique is declared inline above.
            $table->index(['tenant_id', 'type', 'status'], 'idx_ai_tasks_tenant_type_status');
            $table->index(['tenant_id', 'created_at'], 'idx_ai_tasks_tenant_created_at');
            $table->index(['document_id'], 'idx_ai_tasks_document_id');
            $table->index(['tenant_id', 'provider', 'model'], 'idx_ai_tasks_tenant_provider_model');

            // Foreign keys. // 外键
            // tenant_id → tenants : RESTRICT — delete tenant only after explicit cleanup.
            // 租户 RESTRICT，删租户前必须先清理 ai_tasks 数据
            $table->foreign('tenant_id', 'fk_ai_tasks_tenant')
                ->references('id')->on('tenants')->restrictOnDelete();
            // client_id → clients : SET NULL — keep task rows even if client is removed.
            // 客户 SET NULL — 任务记录是计费证据，不允许因客户清理而丢行
            $table->foreign('client_id', 'fk_ai_tasks_client')
                ->references('id')->on('clients')->nullOnDelete();
            // document_id → documents : SET NULL — authoritative direction for the documents↔ai_tasks edge.
            // 单据 SET NULL — ai_tasks 持有对 documents 的权威外键方向，反向 documents.parse_task_id 不加外键
            $table->foreign('document_id', 'fk_ai_tasks_document')
                ->references('id')->on('documents')->nullOnDelete();

            // Table comment. // 表注释
            $table->comment('AI 调用任务表：OCR 解析、凭证摘要、风险筛查、知识库问答的任务生命周期载体；可排队、可重试、可失败');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ai_tasks');
    }
};
