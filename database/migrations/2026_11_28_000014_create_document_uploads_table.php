<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * document_uploads — append-only event log for every document upload.
 * 单据上传事件表：每次上传、重复命中、归属变更、删除、还原的完整轨迹留档。
 *
 * 设计契约（三条必须写进表注释 + 代码 review 时再核对）：
 * ─────────────────────────────────────────────────────────────────────
 * 1) 本表是 append-only 事件表：只有 created_at，无 updated_at，无软删除。
 *    任何"修正"都应新增一行事件，而不是改旧行——事件不可变是对账可信的前提。
 * 2) 与 documents 的分工：documents 一张票只有一行（uniq_documents_tenant_file_hash 保证），
 *    本表记录这张票被"碰过"的每一次，用于对账与纠纷回溯。两张表 1:N。
 * 3) 归属变更（action=reassigned）必须与 documents.client_id 的更新放在
 *    同一个 DB::transaction 内，否则时间线会断——票的 client_id 和事件里的
 *    to_client_id 应该在同一事务提交后保持一致。
 * ─────────────────────────────────────────────────────────────────────
 *
 * 外键策略（严格遵守，不加第三个 FK）：
 *   加 FK → tenant_id（RESTRICT）+ document_id（RESTRICT）— 这两个是业务资产，
 *   tenant/doc 删除不应悄悄抹掉事件。
 *   不加 FK → client_id / from_client_id / to_client_id / uploaded_by。
 *     理由：事件表是历史留档，客户可能已被软删或终止，成员可能已离职，
 *     加 RESTRICT 会让"删除客户 / 删除成员"被历史事件挡住，
 *     加 CASCADE 又会在追溯时丢失归属信息——两个方向都不能接受，
 *     所以一律裸列 + 裸注释，应用层保证一致性即可。
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('document_uploads', function (Blueprint $table) {
            // ── 主键 + 租户隔离 ──────────────────────────────────
            $table->bigIncrements('id')->comment('自增主键');
            $table->unsignedBigInteger('tenant_id')->comment('所属租户');

            // ── 指向单据实体 ─────────────────────────────────────
            $table->unsignedBigInteger('document_id')->comment('指向单据实体 documents.id');
            $table->char('file_hash', 64)->comment('本次上传文件的 sha256；按票追溯流转的检索键');

            // ── 归属（裸列，不加外键 — 客户可能已软删） ──────────
            $table->unsignedBigInteger('client_id')->comment('本次上传声称归属的客户（可能已被软删，故不加外键）');
            $table->char('period', 7)->comment('本次上传的账期 YYYY-MM');

            // ── 事件类型 ─────────────────────────────────────────
            $table->string('action', 20)->comment('事件类型：created / duplicate_hit / reassigned / deleted / restored');

            // ── reassigned 专用：归属变更前后客户（裸列） ──────────
            $table->unsignedBigInteger('from_client_id')->nullable()->comment('归属变更前的客户（仅 reassigned 使用）；历史留档，不加外键');
            $table->unsignedBigInteger('to_client_id')->nullable()->comment('归属变更后的客户（仅 reassigned 使用）；历史留档，不加外键');

            // ── 操作人 / 渠道 / 来源 ──────────────────────────────
            // 人字段裸列 — 成员离职后历史仍需可读。
            $table->unsignedBigInteger('uploaded_by')->comment('操作人 member_id；人字段，不加外键');
            $table->string('source', 20)->comment('上传渠道：pc / app / app_camera / api');
            $table->string('reason', 255)->nullable()->comment('变更理由；action=reassigned 时必填');
            $table->string('ip', 45)->nullable()->comment('操作来源 IP');

            // ── 时间（只有 created_at — append-only） ─────────────
            $table->timestamp('created_at')->nullable()->comment('事件时间');

            // ── 索引（全部显式命名） ──────────────────────────────
            $table->index(['tenant_id', 'file_hash'], 'idx_docuploads_tenant_hash');           // 按票追溯主查询
            $table->index('document_id', 'idx_docuploads_document_id');
            $table->index(['tenant_id', 'created_at'], 'idx_docuploads_tenant_created_at');  // 按时间回溯
            $table->index(['tenant_id', 'client_id'], 'idx_docuploads_tenant_client');       // 按客户看"谁动过我的票"

            // ── 外键（只加 2 个 RESTRICT，其余裸列） ──────────────
            $table->foreign('tenant_id', 'fk_docuploads_tenant')
                ->references('id')->on('tenants')->restrictOnDelete();
            $table->foreign('document_id', 'fk_docuploads_document')
                ->references('id')->on('documents')->restrictOnDelete();

            // ── 表注释 ────────────────────────────────────────────
            $table->comment('单据上传事件表：记录每次上传与归属变更的完整轨迹（含重复上传尝试与改归属理由），用于按票据追溯与客户对账');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('document_uploads');
    }
};
