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
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->bigIncrements('id')->comment('自增主键');
            $table->unsignedBigInteger('tenant_id')->comment('所属租户；权限：租户隔离');
            // "Person" — no FK. // "人"字段不加外键
            $table->unsignedBigInteger('member_id')->nullable()->comment('操作人 member_id（未登录场景为空）');
            $table->string('action', 50)->comment('操作类型（如 document.export / client.delete / member.remove）');
            $table->string('target_type', 50)->nullable()->comment('操作对象类型');
            $table->unsignedBigInteger('target_id')->nullable()->comment('操作对象 ID');
            $table->string('ip', 45)->nullable()->comment('客户端 IP');
            $table->string('user_agent', 255)->nullable()->comment('客户端 UA');
            $table->string('request_id', 64)->nullable()->comment('请求追踪 ID；与接口日志串联');
            $table->json('payload')->nullable()->comment('变更摘要（JSON，脱敏）');

            // Exception #2 + #3: audit_logs — NO foreign keys (compliance + partition)
            // and only created_at (append-only, no updated_at / deleted_at).
            // 例外 2 + 3：audit_logs 无任何外键，只追加无 updated_at / deleted_at
            $table->timestamp('created_at')->nullable(false)->comment('操作时间');

            // Indexes. // 索引
            $table->index(['tenant_id', 'created_at'], 'idx_audit_tenant_created_at');
            $table->index(['member_id', 'created_at'], 'idx_audit_member_created_at');

            // No foreign keys — compliance table, must stay self-contained. // 零外键，合规留存表
            $table->comment('操作审计表：记录数据查看、导出、删除、成员变更等敏感操作；合规要求的日志留存，不只是 AI 调用');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
    }
};
