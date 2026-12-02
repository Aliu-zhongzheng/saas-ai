<?php

namespace App\Services\Actions\Auth;

use App\Models\Tenant;
use Carbon\Carbon;

/**
 * Create the default trial tenant during self-registration.
 * 用户自助注册时自动创建默认 trial 租户。
 *
 * Defaults per convention (batch-1 migration):
 *   plan_code    = 'trial'
 *   billing_cycle = 1 (yearly — not really meaningful for trial)
 *   plan_expires_at = today + 14 days (NOT 1 year per user correction)
 *   quota_*       = migration defaults (1M tokens, 100 docs, etc.)
 * 套餐默认值按第 1 批迁移约定 + 用户修正：trial、14 天有效期、
 * quota 系列用迁移默认值。
 *
 * Contact fields come directly from the registration payload — no need for
 * a separate "company contact" step during signup.
 * 联系人信息直接取注册人填写的 name/phone/email，注册流程不单独收集联系人。
 */
final class CreateTenantRecordAction
{
    /**
     * Execute the insert.
     *
     * @param  array<string, mixed>  $data  code, company_name, contact_name, contact_phone, contact_email
     * @return Tenant the freshly created tenant
     */
    public function execute(array $data): Tenant
    {
        $today = Carbon::now(config('app.timezone'));

        return Tenant::create([
            'code' => $data['code'],
            'name' => $data['company_name'],
            'contact_name' => $data['contact_name'],
            'contact_phone' => $data['contact_phone'],
            'contact_email' => $data['contact_email'] ?? null,
            'status' => Tenant::STATUS_ACTIVE,
            'plan_code' => Tenant::PLAN_TRIAL,
            'billing_cycle' => 1, // placeholder; not meaningful for trial
            'plan_started_at' => $today->toDateString(),
            'plan_expires_at' => $today->copy()->addDays(14)->toDateString(),
            // quota_* columns use migration defaults — we don't override here
        ]);
    }
}
