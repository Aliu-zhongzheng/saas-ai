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
        Schema::create('usage_records', function (Blueprint $table) {
            $table->bigIncrements('id')->comment('自增主键');
            $table->unsignedBigInteger('tenant_id')->comment('所属租户；权限与对账：账单归属');
            $table->unsignedBigInteger('ai_task_id')->comment('关联任务；对账：费用追溯（这笔钱花在哪次任务）');
            // "Person" — no FK. // "人"字段不加外键
            $table->unsignedBigInteger('tenant_member_id')->comment('触发人 member_id；统计：成员用量排行');
            $table->string('provider', 20)->comment('模型供应商；统计与对账：供应商成本拆解');
            $table->string('model', 64)->comment('模型名；对账：单价快照对应项');
            $table->string('task_type', 32)->comment('业务类型；统计：按业务拆成本');
            $table->unsignedInteger('input_tokens')->comment('输入 token 数；对账：计费依据');
            $table->unsignedInteger('output_tokens')->comment('输出 token 数；对账：计费依据');
            $table->unsignedInteger('total_tokens')->comment('总 token 数；对账：额度扣减');
            $table->decimal('unit_price_input', 10, 6)->comment('输入单价（元/千 token）；对账：落库时快照，供应商调价不影响历史');
            $table->decimal('unit_price_output', 10, 6)->comment('输出单价（元/千 token）；对账：同上');
            $table->decimal('cost_amount', 12, 4)->comment('本笔成本（元）');
            $table->string('request_id', 64)->nullable()->unique('uniq_usage_request_id')->comment('上游请求 ID；对账：与供应商账单逐笔核对');
            $table->boolean('is_billable')->default(true)->comment('是否计费：1 计费 / 0 不计费；对账：试用与赠送额度的剔除标记');
            $table->char('billing_period', 7)->comment('账期 YYYY-MM；对账：月度账单聚合键');
            $table->timestamp('occurred_at')->nullable(false)->comment('实际发生时间（非插入时间）；统计与对账：按真实时间归期');

            // Exception #3: append-only fact table — only created_at, no updated_at, no deleted_at.
            // 例外 3：只追加计费事实表，无 updated_at / deleted_at
            $table->timestamp('created_at')->nullable(false)->comment('记录插入时间');

            // Indexes. // 索引
            $table->index(['tenant_id', 'billing_period'], 'idx_usage_tenant_period');
            $table->index(['tenant_id', 'tenant_member_id', 'billing_period'], 'idx_usage_tenant_member_period');
            $table->index(['tenant_id', 'provider', 'model', 'billing_period'], 'idx_usage_tenant_provider_model_period');
            $table->index(['ai_task_id'], 'idx_usage_ai_task_id');

            // Foreign keys — both RESTRICT. // 外键 RESTRICT
            $table->foreign('tenant_id', 'fk_usage_tenant')
                ->references('id')->on('tenants')->restrictOnDelete();
            $table->foreign('ai_task_id', 'fk_usage_ai_task')
                ->references('id')->on('ai_tasks')->restrictOnDelete();

            // Table comment. // 表注释
            $table->comment('模型用量流水表：计费事实表，只追加不修改；租户账单与额度扣减的唯一数据源');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('usage_records');
    }
};
