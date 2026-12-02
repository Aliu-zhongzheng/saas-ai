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
        Schema::create('clients', function (Blueprint $table) {
            $table->bigIncrements('id')->comment('自增主键');
            $table->unsignedBigInteger('tenant_id')->comment('所属租户；权限：租户隔离第一维度');
            $table->string('name', 120)->comment('企业全称');
            $table->char('credit_code', 18)->nullable()->comment('统一社会信用代码；对账：与票据购方/销方名称做匹配校验');
            $table->string('tax_no', 30)->nullable()->comment('纳税人识别号');
            $table->unsignedTinyInteger('taxpayer_type')->comment('纳税人类型：1 小规模 / 2 一般纳税人；统计：客户结构；业务：摘要与风险规则的分流依据');
            $table->string('industry', 50)->nullable()->comment('所属行业；统计：行业分布；业务：规则包推荐');
            $table->unsignedTinyInteger('accounting_standard')->comment('会计准则：1 小企业 / 2 企业准则');
            $table->string('legal_person', 50)->nullable()->comment('法定代表人');
            $table->string('contact_name', 50)->nullable()->comment('对接联系人');
            $table->string('contact_phone', 20)->nullable()->comment('对接人电话');
            $table->json('service_items')->nullable()->comment('服务项目（JSON）：bookkeeping / annual_report / tax_filing；对账：报价构成');
            $table->decimal('monthly_fee', 10, 2)->nullable()->comment('月度服务费；对账：代账公司自身营收统计，与平台账单无关');
            $table->date('service_start_date')->comment('服务开始日；对账：计费起点');
            $table->date('service_end_date')->nullable()->comment('服务截止日；对账：到期提醒');
            $table->unsignedBigInteger('owner_member_id')->comment('负责会计 member_id；权限：accountant 角色的可见数据边界');
            $table->unsignedTinyInteger('status')->default(1)->comment('客户状态：1 服务中 / 2 暂停 / 0 已终止');
            $table->text('remark')->nullable()->comment('备注');

            // Timestamps + softDeletes — Blueprint::timestamps() returns a Collection,
            // so apply ->comment() per-Column individually. // 时间戳与软删除，逐个注释
            $table->timestamp('created_at')->nullable()->comment('创建时间');
            $table->timestamp('updated_at')->nullable()->comment('更新时间');
            $table->timestamp('deleted_at')->nullable()->comment('软删除时间');

            // Indexes — all names explicitly specified. // 索引，全部显式命名
            $table->unique(['tenant_id', 'credit_code'], 'uniq_clients_tenant_credit_code');
            $table->index(['tenant_id', 'status'], 'idx_clients_tenant_status');
            $table->index(['tenant_id', 'owner_member_id'], 'idx_clients_tenant_owner_member');

            // Foreign keys — RESTRICT on delete prevents accidental cascade wipe.
            // 外键：tenant_id / owner_member_id — 均 RESTRICT，防止租户/成员被误删时级联清除业务资产
            $table->foreign('tenant_id', 'fk_clients_tenant')
                ->references('id')->on('tenants')->restrictOnDelete();
            $table->foreign('owner_member_id', 'fk_clients_owner_member')
                ->references('id')->on('tenant_members')->restrictOnDelete();

            // Table comment using official Blueprint::comment(). // 表注释，用 Blueprint::comment() 官方方法
            $table->comment('客户档案表：代账公司所服务的被代理企业；单据、账期与风险筛查均以此为主体');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('clients');
    }
};
