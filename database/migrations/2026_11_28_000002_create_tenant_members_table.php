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
        Schema::create('tenant_members', function (Blueprint $table) {
            $table->bigIncrements('id')->comment('自增主键');

            $table->unsignedBigInteger('tenant_id')->comment('所属租户；权限：租户隔离第一维度');
            $table->unsignedBigInteger('user_id')->comment('关联登录账号；权限：身份识别');

            $table->string('role', 20)->default('accountant')->comment('角色：owner / admin / accountant / reviewer / viewer；权限：决定可访问的功能与数据范围');
            $table->tinyInteger('status')->unsigned()->default(1)->comment('在职状态：1 在职 / 0 已移除；权限：移除后该租户 token 立即失效');
            $table->boolean('is_default')->default(false)->comment('是否默认进入的租户；权限：多租户用户登录时定位上下文');
            $table->json('permissions')->nullable()->comment('角色之外的覆盖权限（JSON）；权限：细粒度授权，MVP 留空');
            $table->unsignedBigInteger('invited_by')->nullable()->comment('邀请人 member_id；统计：成员来源与增长');
            $table->timestamp('joined_at')->comment('加入时间；统计：成员增长曲线');

            // timestamps() returns Collection; comment each Column individually.
            $table->timestamp('created_at')->nullable()->comment('创建时间');
            $table->timestamp('updated_at')->nullable()->comment('更新时间');

            // FKs — cascade on delete so removing a tenant/user cleans membership rows too.
            $table->foreign('tenant_id', 'fk_tm_tenant')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreign('user_id', 'fk_tm_user')->references('id')->on('users')->cascadeOnDelete();

            // Business keys.
            $table->unique(['tenant_id', 'user_id'], 'uniq_tenant_members_tenant_user');
            $table->index(['user_id', 'is_default'], 'idx_tenant_members_user_default');
            $table->index(['tenant_id', 'role', 'status'], 'idx_tenant_members_tenant_role_status');
        });

        DB::statement("ALTER TABLE `tenant_members` COMMENT = '租户子账号表：一个自然人（user）在一家代账公司（tenant）内的身份与角色；权限体系唯一落点'");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tenant_members');
    }
};
