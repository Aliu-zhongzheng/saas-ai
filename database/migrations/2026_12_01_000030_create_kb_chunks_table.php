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
        Schema::create('kb_chunks', function (Blueprint $table) {
            $table->bigIncrements('id')->comment('自增主键');
            $table->unsignedBigInteger('tenant_id')->comment('所属租户；权限：租户隔离（BelongsToTenant 自动 scope）');
            $table->unsignedBigInteger('kb_document_id')->comment('归属文档；CASCADE 删除：文档删除时片段一并清理');
            $table->unsignedSmallInteger('seq')->comment('0-based 片段序号；同文档内唯一，决定检索上下文顺序');
            $table->longText('content')->comment('片段正文；检索时 LIKE / 打分对象');
            $table->char('content_hash', 64)->comment('sha256(content)；同文档内去重（切片可能产生相同片段）');
            $table->unsignedInteger('token_count')->default(0)->comment('估算 token 数；粗估，仅用于统计展示与成本提示');
            // Phase 2 reserved — unused in Phase 1 keyword-only retrieval. // 阶段二预留列；阶段一纯关键词检索不写入
            $table->json('embedding')->nullable()->comment('向量 embedding；阶段一未启用');
            $table->string('embedding_model', 64)->nullable()->comment('生成 embedding 的模型名；阶段一未启用');

            // Timestamps — no soft-delete; chunks are CASCADE-deleted with parent doc. // 无软删；随文档物理级联删除
            $table->timestamp('created_at')->nullable()->comment('创建时间');
            $table->timestamp('updated_at')->nullable()->comment('更新时间');

            // Indexes. // 索引
            $table->unique(['kb_document_id', 'seq'], 'uk_kb_chunks_doc_seq');
            $table->index(['tenant_id', 'kb_document_id'], 'idx_kb_chunks_tenant_doc');
            $table->index(['tenant_id', 'content_hash'], 'idx_kb_chunks_tenant_hash');

            // Foreign keys. // 外键
            $table->foreign('tenant_id', 'fk_kb_chunks_tenant')
                ->references('id')->on('tenants')->restrictOnDelete();
            $table->foreign('kb_document_id', 'fk_kb_chunks_document')
                ->references('id')->on('kb_documents')->cascadeOnDelete();

            // Table comment — explicitly marks Phase 1 limitation. // 阶段一纯关键词检索，embedding 列预留不用
            $table->comment('知识库切片表：阶段一纯关键词检索，embedding / embedding_model 列为阶段二预留，本批次不写入');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('kb_chunks');
    }
};
