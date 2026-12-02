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
        Schema::create('tenants', function (Blueprint $table) {
            $table->bigIncrements('id')->comment('自增主键');
            $table->string('code', 32)->unique('uniq_tenants_code')->comment('租户编码，全局唯一；对账：账单与发票抬头的识别键');
            $table->string('name', 100)->comment('公司全称');
            $table->string('short_name', 50)->nullable()->comment('界面展示简称');
            $table->string('contact_name', 50)->comment('签约联系人姓名');
            $table->string('contact_phone', 20)->comment('签约联系人手机号');
            $table->string('contact_email', 120)->nullable()->comment('账单接收邮箱；对账：月度账单投递地址');
            $table->tinyInteger('status')->unsigned()->default(1)->comment('租户状态：1 正常 / 0 停用 / 2 欠费冻结；权限：冻结后 API 统一返回 20001');
            $table->string('plan_code', 32)->default('trial')->comment('套餐编码：trial / basic / pro / enterprise；统计：套餐分布与续费分析');
            $table->tinyInteger('billing_cycle')->unsigned()->default(1)->comment('计费周期：1 年付 / 2 月付；对账：账期计算依据');
            $table->date('plan_started_at')->comment('套餐生效日；对账：计费周期起点');
            $table->date('plan_expires_at')->comment('套餐到期日；对账：到期前 30/7 天触发续费提醒');
            $table->unsignedBigInteger('quota_tokens_monthly')->default(1000000)->comment('月度 token 额度上限；统计与对账：额度消耗率、超额告警');
            $table->unsignedInteger('quota_docs_monthly')->default(100)->comment('月度单据解析张数上限；统计：额度使用率');
            $table->unsignedTinyInteger('quota_ai_concurrency')->default(2)->comment('同时执行的 AI 任务数上限；限流：超限任务排队而非失败');
            $table->unsignedSmallInteger('quota_members')->default(2)->comment('子账号数量上限');
            $table->unsignedSmallInteger('quota_clients')->default(10)->comment('客户档案数量上限');
            $table->unsignedInteger('quota_storage_mb')->default(1024)->comment('附件存储上限（MB）');
            $table->json('settings')->nullable()->comment('功能开关（JSON）：knowledge_base / risk_check / ocr_provider 等；差异化售卖靠此字段');
            $table->string('remark', 255)->nullable()->comment('备注');
            // timestamps() returns Collection; comment each Column individually.
            $table->timestamp('created_at')->nullable()->comment('创建时间');
            $table->timestamp('updated_at')->nullable()->comment('更新时间');
            $table->softDeletes()->comment('软删除时间');

            // Composite index for "expiring soon" scans by status — used by billing/renewal cron.
            $table->index(['status', 'plan_expires_at'], 'idx_tenants_status_plan_expires_at');
        });

        DB::statement("ALTER TABLE `tenants` COMMENT = '租户（代账公司）主表：平台计费、限流与功能授权的主体；每张业务表的 tenant_id 都指向本表'");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tenants');
    }
};
