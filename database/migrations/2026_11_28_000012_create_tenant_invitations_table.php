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
        Schema::create('tenant_invitations', function (Blueprint $table) {
            $table->bigIncrements('id')->comment('自增主键');
            $table->unsignedBigInteger('tenant_id')->comment('所属租户；邀请码只在发行它的租户内有效');
            $table->char('code', 10)->comment('邀请码，10 位大写字母数字，剔除 0/O/1/I');
            $table->string('role', 20)->default('accountant')->comment('激活后角色');
            $table->string('phone', 20)->comment('绑定手机号；激活时号码必须与之一致，防转发冒用');
            // "Person" columns — no FK. // 人字段不加外键
            $table->unsignedBigInteger('invited_by')->nullable()->comment('邀请人 member_id，不加外键');
            $table->tinyInteger('status')->unsigned()->default(1)->comment('1 未使用 / 2 已使用 / 3 已撤销');
            $table->timestamp('expires_at')->comment('失效时间，生成时 +7 天');
            $table->timestamp('used_at')->nullable()->comment('使用时间');
            // "Person" columns — no FK. // 人字段不加外键
            $table->unsignedBigInteger('used_by')->nullable()->comment('激活后的 user_id，不加外键');
            $table->string('remark', 100)->nullable()->comment('备注');
            $table->timestamp('created_at')->nullable()->comment('创建时间');
            $table->timestamp('updated_at')->nullable()->comment('更新时间');

            // Foreign key: tenant_id -> tenants.id RESTRICT. // 外键
            $table->foreign('tenant_id', 'fk_invitations_tenant')
                ->references('id')
                ->on('tenants')
                ->onDelete('restrict');

            // Indexes. // 索引
            $table->unique('code', 'uniq_invitations_code');
            $table->index(['tenant_id', 'status'], 'idx_invitations_tenant_status');
            $table->index('phone', 'idx_invitations_phone');

            $table->comment('租户邀请码表：owner/admin 生成邀请码，被邀请人用手机号+码激活后加入租户');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tenant_invitations');
    }
};
