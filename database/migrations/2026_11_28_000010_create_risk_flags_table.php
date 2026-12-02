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
        Schema::create('risk_flags', function (Blueprint $table) {
            $table->bigIncrements('id')->comment('自增主键');
            $table->unsignedBigInteger('tenant_id')->comment('所属租户；权限与统计：租户隔离、风险统计');
            $table->unsignedBigInteger('document_id')->comment('命中单据');
            $table->unsignedBigInteger('client_id')->comment('所属客户（冗余）；统计：客户维度风险密度');
            // Nullable rule_id with nullOnDelete — rule_code survives as traceable key. // 规则可空 + SET NULL，rule_code 冗余保留
            $table->unsignedBigInteger('rule_id')->nullable()->comment('命中规则（模型辅助命中时为空）');
            $table->string('rule_code', 50)->comment('规则编码（冗余）；对账与统计：规则效果分析');
            $table->unsignedTinyInteger('severity')->comment('风险级别：1 低 / 2 中 / 3 高');
            $table->unsignedTinyInteger('source')->comment('判定来源：1 规则 / 2 模型；统计：证明"规则优先"的实际占比');
            $table->string('matched_field', 64)->nullable()->comment('命中字段');
            $table->string('matched_content', 500)->nullable()->comment('命中片段（脱敏，仅存关键片段不存整票内容）');
            $table->unsignedTinyInteger('status')->default(1)->comment('处理状态：1 待处理 / 2 已确认风险 / 3 已忽略；统计：风险确认率');
            // "Person" — no FK. // "人"字段不加外键
            $table->unsignedBigInteger('handled_by')->nullable()->comment('处理人 member_id；权限：责任归属');
            $table->timestamp('handled_at')->nullable()->comment('处理时间；统计：处理时效');
            $table->string('remark', 255)->nullable()->comment('会计处理意见；合规：判断留痕');

            // Manual timestamps. // 手写时间戳
            $table->timestamp('created_at')->nullable()->comment('创建时间');
            $table->timestamp('updated_at')->nullable()->comment('更新时间');

            // Indexes. // 索引
            $table->index(['tenant_id', 'document_id'], 'idx_rf_tenant_document');
            $table->index(['tenant_id', 'status', 'severity'], 'idx_rf_tenant_status_severity');
            $table->index(['tenant_id', 'rule_code'], 'idx_rf_tenant_rule_code');

            // Foreign keys. // 外键
            $table->foreign('tenant_id', 'fk_rf_tenant')
                ->references('id')->on('tenants')->restrictOnDelete();
            $table->foreign('document_id', 'fk_rf_document')
                ->references('id')->on('documents')->restrictOnDelete();
            $table->foreign('client_id', 'fk_rf_client')
                ->references('id')->on('clients')->restrictOnDelete();
            // rule_id nullable + SET NULL — historical hits survive rule retirement. // rule_id SET NULL
            $table->foreign('rule_id', 'fk_rf_rule')
                ->references('id')->on('risk_rules')->nullOnDelete();

            // Table comment. // 表注释
            $table->comment('风险命中明细表：记录每条规则/模型在单据上的命中结果与会计复核动作；documents.risk_level 只是结论，本表是过程与依据');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('risk_flags');
    }
};
