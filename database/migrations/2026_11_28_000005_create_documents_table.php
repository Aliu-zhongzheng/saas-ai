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
        Schema::create('documents', function (Blueprint $table) {
            $table->bigIncrements('id')->comment('自增主键');
            $table->unsignedBigInteger('tenant_id')->comment('所属租户；权限与统计：租户隔离、月度用量统计');
            $table->unsignedBigInteger('client_id')->comment('所属客户；权限：数据归属');
            // Audit-trail "person" fields — no FK, keep orphan rows readable.
            // 审计留痕"人"字段不加外键，允许成员离职后历史记录仍可读
            $table->unsignedBigInteger('uploaded_by')->comment('上传人 member_id；权限：责任追溯；统计：成员上传量');
            $table->string('doc_type', 32)->comment('单据类型：invoice / bank_receipt / expense / voucher / other；统计：单据结构');
            $table->char('period', 7)->comment('所属账期 YYYY-MM；统计与对账：按月导出与结算的核心维度');
            $table->string('file_name', 255)->comment('原始文件名');
            $table->string('file_path', 255)->comment('私有存储相对路径（禁止存公网 URL）');
            $table->string('file_ext', 10)->comment('文件扩展名');
            $table->string('mime_type', 80)->comment('MIME 类型');
            $table->unsignedBigInteger('file_size')->comment('文件字节数；统计：存储用量');
            $table->char('file_hash', 64)->comment('文件 sha256；对账：同租户内去重，命中则复用解析结果省 token');
            $table->unsignedSmallInteger('page_count')->nullable()->comment('PDF 页数；统计：按页计费模式的计算依据');
            $table->string('source', 20)->comment('上传渠道：pc / app / app_camera / api；统计：渠道分析');
            $table->unsignedTinyInteger('status')->default(1)->comment('解析状态：1 待解析 / 2 解析中 / 3 成功 / 4 失败 / 5 已人工复核；统计：处理时效与失败率');
            // Reference to ai_tasks — no FK here (reverse direction is authoritative on ai_tasks.document_id).
            // 反向引用 ai_tasks，不加外键，权威方向是 ai_tasks.document_id → documents
            $table->unsignedBigInteger('parse_task_id')->nullable()->comment('关联的 OCR 任务 ai_tasks.id；双向引用故不设外键');
            $table->json('extracted_data')->nullable()->comment('OCR 原始结构化结果（JSON，全量留档，合规追溯用，不参与查询）');
            $table->string('invoice_no', 32)->nullable()->comment('发票号码（从原始结果冗余）；统计：查重与查询');
            $table->date('invoice_date')->nullable()->comment('开票日期；统计：期间归属校验');
            $table->decimal('amount', 12, 2)->nullable()->comment('价税合计金额；统计：金额分布与异常识别');
            $table->decimal('tax_amount', 12, 2)->nullable()->comment('税额');
            $table->decimal('tax_rate', 5, 2)->nullable()->comment('税率');
            $table->string('counterparty', 120)->nullable()->comment('对方单位名称（销方/购方按票种）；统计：往来集中度');
            $table->unsignedTinyInteger('risk_level')->default(0)->comment('风险等级：0 无 / 1 低 / 2 中 / 3 高；权限与统计：风险看板筛选、阻断导出依据');
            $table->unsignedSmallInteger('risk_flag_count')->default(0)->comment('命中风险条数；统计：风险密度');
            // Another audit "person" field — no FK. // 另一个审计"人"字段，不加外键
            $table->unsignedBigInteger('reviewed_by')->nullable()->comment('复核人 member_id；权限：合规留痕');
            $table->timestamp('reviewed_at')->nullable()->comment('复核时间；统计：复核时效');
            $table->decimal('ocr_confidence', 5, 2)->nullable()->comment('OCR 置信度（0-100）；统计：识别质量监控，低于阈值转人工');
            $table->string('error_message', 255)->nullable()->comment('失败原因（脱敏，不含票面原文）');

            // Timestamps + softDeletes — per-column comment. // 时间戳与软删除
            $table->timestamp('created_at')->nullable()->comment('创建时间');
            $table->timestamp('updated_at')->nullable()->comment('更新时间');
            $table->timestamp('deleted_at')->nullable()->comment('软删除时间');

            // Indexes — all explicitly named. // 全部显式命名
            $table->index(['tenant_id', 'client_id', 'period'], 'idx_documents_tenant_client_period');
            $table->index(['tenant_id', 'status'], 'idx_documents_tenant_status');
            $table->unique(['tenant_id', 'file_hash'], 'uniq_documents_tenant_file_hash');
            $table->index(['tenant_id', 'risk_level'], 'idx_documents_tenant_risk_level');
            $table->index(['parse_task_id'], 'idx_documents_parse_task_id');
            $table->index(['tenant_id', 'created_at'], 'idx_documents_tenant_created_at');

            // Foreign keys — RESTRICT for tenant / client (business assets must stay).
            // 租户/客户 RESTRICT，不允许级联清除单据（业务资产）
            $table->foreign('tenant_id', 'fk_documents_tenant')
                ->references('id')->on('tenants')->restrictOnDelete();
            $table->foreign('client_id', 'fk_documents_client')
                ->references('id')->on('clients')->restrictOnDelete();

            // Table comment. // 表注释
            $table->comment('单据上传记录表：票据、银行回单、费用票、凭证影像的统一入口；解析状态、风险结论与复核留痕都在此表');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('documents');
    }
};
