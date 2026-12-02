<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 设备推送令牌表 device_push_tokens
 *
 * 故意不加 tenant_id、不挂 BelongsToTenant：推送发送按 user_id 跨租户找设备，
 * 加租户维度会导致同一用户多租户下重复查表。若将来需要按租户定向推送，
 * 应在 payload 里带 tenant_id，而不是给本表加列。
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('device_push_tokens', function (Blueprint $table) {
            $table->bigIncrements('id')->comment('自增主键');
            // "Person" column — no FK. // 人字段不加外键
            $table->unsignedBigInteger('user_id')->comment('所属用户 ID；人字段，不加外键');
            $table->string('device_id', 64)->comment('设备标识；与 token name 中的 device_id 同源');
            $table->string('platform', 10)->default('app')->comment('客户端类型：app / h5；h5 为预留值——浏览器 Web Push 国内基本不可用，当前无写入路径');
            $table->string('provider', 20)->comment('推送服务商：unipush / jpush / apns / huawei / xiaomi / oppo / vivo');
            $table->string('push_token', 255)->comment('厂商推送 token；重装后由厂商重新下发');
            $table->tinyInteger('status')->unsigned()->default(1)->comment('1 有效 / 0 已失效');
            $table->string('app_version', 20)->nullable()->comment('App 版本号；排查送达失败用');
            $table->timestamp('last_active_at')->nullable()->comment('最后活跃时间；失效 token 清理依据');
            $table->timestamp('created_at')->nullable()->comment('创建时间');
            $table->timestamp('updated_at')->nullable()->comment('更新时间');

            // Indexes. // 索引
            $table->unique(['user_id', 'device_id', 'provider'], 'uniq_devpush_user_device_provider');
            $table->index('push_token', 'idx_devpush_push_token');
            $table->index(['status', 'last_active_at'], 'idx_devpush_status_last_active');

            $table->comment('设备推送令牌表：保存 App 厂商推送 token 与设备标识，用于解析完成、风险告警、邀请被接受、用量预警四类消息下发；同一设备同一厂商只保留一条有效记录');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('device_push_tokens');
    }
};
