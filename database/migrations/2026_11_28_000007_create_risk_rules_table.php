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
        Schema::create('risk_rules', function (Blueprint $table) {
            $table->bigIncrements('id')->comment('自增主键');
            // Exception #1: tenant_id nullable = platform built-in rule. // 例外 1：tenant_id 可空，NULL 表示平台内置规则
            $table->unsignedBigInteger('tenant_id')->nullable()->comment('归属租户；NULL = 平台内置规则；权限：规则集加载范围');
            $table->string('code', 50)->unique('uniq_risk_rules_code')->comment('规则编码（如 INV_DUP_30D）；对账与统计：命中记录与效果分析引用键');
            $table->string('name', 100)->comment('规则名称（业务可读）');
            $table->string('category', 32)->comment('规则类别：invoice / amount / tax_burden / related_party / duplicate；统计：命中分布');
            $table->unsignedTinyInteger('scope')->comment('判定范围：1 单据级 / 2 客户级 / 3 期间汇总级');
            $table->unsignedTinyInteger('match_type')->comment('匹配方式：1 关键词 / 2 正则 / 3 字段比较 / 4 阈值 / 5 模型辅助；统计：规则引擎实际占比');
            $table->string('match_field', 64)->nullable()->comment('匹配字段（如 counterparty / amount / invoice_no）');
            $table->json('match_value')->comment('匹配参数（JSON，如时间窗口、阈值）');
            $table->unsignedTinyInteger('severity')->comment('风险级别：1 低 / 2 中 / 3 高；统计：风险结构');
            $table->unsignedTinyInteger('action')->comment('处理动作：1 仅提示 / 2 标记待复核 / 3 阻断导出');
            $table->text('prompt_hint')->nullable()->comment('模型辅助判定说明（不存完整提示词模板）；合规：判定口径留痕');
            $table->boolean('is_enabled')->default(true)->comment('是否启用；权限：规则集过滤');
            $table->unsignedSmallInteger('priority')->comment('执行顺序（小值先跑，命中即止）；业务：分层筛查依据');
            $table->unsignedTinyInteger('source')->comment('来源：1 平台内置 / 2 租户自建；统计：客户自定义需求热度');
            $table->string('version', 16)->comment('规则版本；合规：历史单据判定依据可追溯');
            $table->date('effective_from')->nullable()->comment('生效起始日');
            $table->date('effective_to')->nullable()->comment('生效截止日');
            // "Person" field — no FK, keep orphan rows readable. // "人"字段不加外键
            $table->unsignedBigInteger('created_by')->nullable()->comment('创建人 member_id（平台内置为 NULL）');

            // Manual timestamps (not Blueprint::timestamps()) to apply individual comments. // 手写时间戳
            $table->timestamp('created_at')->nullable()->comment('创建时间');
            $table->timestamp('updated_at')->nullable()->comment('更新时间');

            // Indexes. // 索引
            $table->index(['tenant_id', 'is_enabled', 'priority'], 'idx_risk_rules_tenant_enabled_priority');

            // Foreign key — RESTRICT; MySQL ignores FK on NULL rows so platform rules are safe. // 外键 RESTRICT
            $table->foreign('tenant_id', 'fk_risk_rules_tenant')
                ->references('id')->on('tenants')->restrictOnDelete();

            // Table comment. // 表注释
            $table->comment('风险规则配置表：规则优先、模型辅助的判定依据；tenant_id 为 NULL 表示平台内置规则，对所有租户生效');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('risk_rules');
    }
};
