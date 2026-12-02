<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $table->unsignedBigInteger('tenant_id')
                ->after('tokenable_id')
                ->comment('令牌绑定的租户上下文；权限：接口数据范围的唯一来源，不信任前端传值');
            $table->string('device_id', 64)
                ->after('tenant_id')
                ->comment('客户端稳定设备指纹（App 用 ANDROID_ID/IDFV，PC 用本地 UUID）；权限：单设备登出定位键');
            $table->string('device_type', 10)
                ->after('device_id')
                ->comment('设备类型：pc / app；权限：决定 token 有效期（PC 8 小时 / App 30 天）');
            $table->string('device_name', 50)
                ->nullable()
                ->after('device_type')
                ->comment('设备显示名（如 "iPhone 15"）；设备管理页展示用');
            $table->string('last_ip', 45)
                ->nullable()
                ->comment('最近使用 IP；安全：异常登录识别');
        });

        // Composite uniqueness: one user may only have one active token per device per tenant.
        // Covering tokenable_type handles multi-model morphs (currently only User, but keeps it safe).
        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $table->unique(
                ['tenant_id', 'tokenable_type', 'tokenable_id', 'device_id'],
                'uniq_pat_tenant_user_device',
            );
        });

        DB::statement("ALTER TABLE `personal_access_tokens` COMMENT = 'API 访问令牌表（Sanctum）：按设备维度签发，一设备一 token，支持多设备同时登录与单设备登出'");

        // Backfill COMMENT for Sanctum's original columns — the publish-time
        // migration ships without per-column comments. Project rule: every
        // column of every table must carry a Chinese COMMENT.
        DB::statement("ALTER TABLE `personal_access_tokens`
            MODIFY COLUMN `id` bigint unsigned NOT NULL AUTO_INCREMENT COMMENT '自增主键',
            MODIFY COLUMN `tokenable_type` varchar(255) NOT NULL COMMENT '多态关联类型（固定为 App\\\\Models\\\\User）',
            MODIFY COLUMN `tokenable_id` bigint unsigned NOT NULL COMMENT '多态关联的用户 id',
            MODIFY COLUMN `name` text NOT NULL COMMENT 'token 名（形如 pc:uuid 或 app:ANDROID_ID）',
            MODIFY COLUMN `token` varchar(64) NOT NULL COMMENT 'SHA-256 哈希后的令牌值（仅存哈希，不存明文）',
            MODIFY COLUMN `abilities` text DEFAULT NULL COMMENT '权限范围（JSON 字符串，MVP 留空表示全部）',
            MODIFY COLUMN `last_used_at` timestamp NULL DEFAULT NULL COMMENT '最近一次作为 Bearer token 被使用的时间',
            MODIFY COLUMN `expires_at` timestamp NULL DEFAULT NULL COMMENT '过期时间（PC 8 小时 / App 30 天，签发时指定）',
            MODIFY COLUMN `created_at` timestamp NULL DEFAULT NULL COMMENT '创建时间',
            MODIFY COLUMN `updated_at` timestamp NULL DEFAULT NULL COMMENT '更新时间'");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $table->dropUnique('uniq_pat_tenant_user_device');
            $table->dropColumn([
                'tenant_id',
                'device_id',
                'device_type',
                'device_name',
                'last_ip',
            ]);
        });
    }
};
