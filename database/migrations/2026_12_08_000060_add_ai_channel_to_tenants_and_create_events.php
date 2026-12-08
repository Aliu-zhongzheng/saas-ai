<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Promote AI data-channel from platform-level config to per-tenant config.
 * 把 AI 数据通道从平台级配置提升为租户级配置，并留下变更历史。
 *
 * 一、tenants 表新增三列：
 *   ai_channel              varchar(20) not null default 'standard'  — 取值域 standard / domestic / airgapped
 *   ai_channel_changed_at   timestamp nullable                        — 最近一次变更时间
 *   ai_channel_changed_by   unsignedBigInteger nullable               — 操作人 users.id
 *
 * 二、新建 tenant_channel_events 表记录每次切换。
 *
 * 三、向后兼容：现有租户自动落在 default 'standard'，无需回填。
 */
return new class extends Migration
{
    public function up(): void
    {
        // --- 1. tenants: 新增三列 ---
        Schema::table('tenants', function (Blueprint $table) {
            $table->string('ai_channel', 20)->default('standard')
                ->comment('AI 数据通道：standard 云端标准 / domestic 境内专属 / airgapped 隔离（本地部署）')
                ->after('remark');
            $table->timestamp('ai_channel_changed_at')->nullable()
                ->comment('通道最近一次变更时间')
                ->after('ai_channel');
            $table->unsignedBigInteger('ai_channel_changed_by')->nullable()
                ->comment('通道最近一次操作人 users.id')
                ->after('ai_channel_changed_at');
        });

        // --- 2. tenant_channel_events: 变更历史表 ---
        Schema::create('tenant_channel_events', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('tenant_id')->comment('租户主键');
            $table->string('from_channel', 20)->nullable()->comment('切换前通道（首次记录可为 null）');
            $table->string('to_channel', 20)->comment('切换后通道');
            $table->unsignedBigInteger('changed_by')->nullable()->comment('操作人 users.id');
            $table->string('reason', 255)->nullable()->comment('变更原因（人工描述）');
            $table->timestamp('created_at')->nullable()->comment('创建时间');

            $table->index(['tenant_id'], 'idx_tce_tenant_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_channel_events');

        Schema::table('tenants', function (Blueprint $table) {
            $table->dropColumn('ai_channel_changed_by');
            $table->dropColumn('ai_channel_changed_at');
            $table->dropColumn('ai_channel');
        });
    }
};
