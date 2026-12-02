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
        Schema::create('kb_documents', function (Blueprint $table) {
            $table->bigIncrements('id')->comment('自增主键');
            $table->unsignedBigInteger('tenant_id')->comment('所属租户；权限：租户隔离');
            $table->string('title', 200)->comment('文档标题');
            $table->string('category', 50)->comment('分类：tax / accounting / registration / qa；统计：知识覆盖度');
            $table->string('doc_type', 20)->comment('来源形态：file / qa_pair');
            $table->string('file_path', 255)->nullable()->comment('原始文件路径（doc_type=file 时有值）');
            $table->string('file_ext', 10)->nullable()->comment('文件扩展名');
            $table->unsignedBigInteger('file_size')->nullable()->comment('文件字节数');
            $table->char('content_hash', 64)->nullable()->comment('内容哈希；对账：同租户同内容去重，避免重复灌向量产生费用');
            $table->unsignedInteger('chunk_count')->default(0)->comment('切片数量；统计：知识库规模');
            $table->unsignedInteger('token_count')->default(0)->comment('总 token 数；统计与对账：embedding 成本控制');
            $table->string('embedding_model', 64)->nullable()->comment('使用的向量模型；运维：换模型时据此批量重建');
            $table->unsignedTinyInteger('status')->default(1)->comment('处理状态：1 待处理 / 2 解析中 / 3 可用 / 4 失败；统计：可用率');
            $table->unsignedTinyInteger('visibility')->default(1)->comment('可见范围：1 全租户 / 2 指定客户；权限：检索结果过滤依据');
            $table->unsignedBigInteger('client_id')->nullable()->comment('指定客户（visibility=2 时必填）；权限：客户级知识隔离');
            $table->unsignedSmallInteger('version')->default(1)->comment('版本号，重灌即 +1；统计：迭代记录');
            // "Person" — no FK. // "人"字段不加外键
            $table->unsignedBigInteger('uploaded_by')->comment('上传人 member_id；权限：责任归属');
            $table->string('error_message', 255)->nullable()->comment('失败原因');

            // Manual timestamps + softDeletes. // 手写时间戳 + 软删除
            $table->timestamp('created_at')->nullable()->comment('创建时间');
            $table->timestamp('updated_at')->nullable()->comment('更新时间');
            $table->timestamp('deleted_at')->nullable()->comment('软删除时间');

            // Indexes. // 索引
            $table->index(['tenant_id', 'status', 'category'], 'idx_kb_tenant_status_category');
            $table->index(['tenant_id', 'content_hash'], 'idx_kb_tenant_content_hash');
            $table->index(['tenant_id', 'client_id', 'visibility'], 'idx_kb_tenant_client_visibility');

            // Foreign keys — both RESTRICT. // 外键 RESTRICT
            $table->foreign('tenant_id', 'fk_kb_tenant')
                ->references('id')->on('tenants')->restrictOnDelete();
            // RESTRICT even though client_id is nullable: once set NULL visibility contract breaks. // client_id 可空但 RESTRICT，置 NULL 会破坏 visibility=2 语义
            $table->foreign('client_id', 'fk_kb_client')
                ->references('id')->on('clients')->restrictOnDelete();

            // Table comment. // 表注释
            $table->comment('知识库文档表：租户自有的财税知识库元信息；检索时先按可见性过滤，再走向量片段');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('kb_documents');
    }
};
