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
        Schema::create('users', function (Blueprint $table) {
            $table->bigIncrements('id')->comment('自增主键');
            $table->string('name', 50)->comment('显示名（会计或管理员姓名）');
            $table->string('phone', 20)->unique()->comment('手机号：App 端主登录方式，全库唯一；权限：登录身份识别');
            // email: nullable + unique allows multiple NULLs in MySQL 8.0.
            $table->string('email', 120)->nullable()->unique('uniq_users_email')->comment('邮箱：PC 端备用登录、密码重置、账单接收；非空时唯一');
            $table->timestamp('email_verified_at')->nullable()->comment('邮箱验证时间，NULL 表示未验证');
            $table->string('password')->comment('登录密码哈希（bcrypt）');
            $table->string('avatar', 255)->nullable()->comment('头像文件路径，仅存相对路径不存公网 URL');
            $table->tinyInteger('status')->unsigned()->default(1)->comment('账号状态：1 正常 / 0 禁用；权限：禁用后所有 token 立即失效');
            $table->timestamp('last_login_at')->nullable()->comment('最近登录时间；统计：活跃度与流失预警');
            $table->string('last_login_ip', 45)->nullable()->comment('最近登录 IP；安全：异常登录识别');
            $table->rememberToken()->comment('记住登录令牌（Cookie 会话模式使用；纯 Token 模式下不使用）');
            // timestamps() returns a Collection, ->comment() must be applied to each Column individually.
            $table->timestamp('created_at')->nullable()->comment('创建时间');
            $table->timestamp('updated_at')->nullable()->comment('更新时间');
            $table->softDeletes()->comment('软删除时间');
            $table->index('status', 'idx_users_status');
        });

        // Laravel Schema Blueprint has no ->comment() method for the table itself.
        // Use raw ALTER TABLE to attach the table comment (MySQL).
        DB::statement("ALTER TABLE `users` COMMENT = '登录账号主表：仅存\"这个人是谁\"，不含任何租户归属；归属关系见 tenant_members'");

        Schema::create('password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('users');
        Schema::dropIfExists('password_reset_tokens');
        Schema::dropIfExists('sessions');
    }
};
