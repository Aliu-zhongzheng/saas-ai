<?php

namespace App\Services\Actions\Common;

use App\Models\AuditLog;

/**
 * Write one row to the append-only audit_logs table.
 * 写入 append-only 的 audit_logs 表——横切能力，所有业务单元都可能调用。
 *
 * Why this lives in Common/ rather than Auth/:
 * - Audit logging is not an auth-specific concern. Register, login,
 *   logout, document upload, quota changes — every protected action
 *   should leave a trail. Putting it under Actions/Auth/ would force
 *   non-auth Services to depend on Auth's Action directory.
 * - 审计是横切能力而非 Auth 专属。注册、登录、登出、单据上传、
 *   额度变更……所有受保护的操作都应留痕。
 *
 * No BelongsToTenant on the model by design — login failure has no tenant
 * context, and auto-filling would INSERT errors. Caller MUST pass an
 * explicit tenant_id (0 when not resolvable, e.g. phone does not exist).
 * AuditLog 模型故意不挂 BelongsToTenant——登录失败时无租户上下文，
 * 自动填充会导致 INSERT 报错。调用方必须显式传入 tenant_id（定位不到时传 0）。
 */
final class WriteAuditLogAction
{
    /**
     * Execute the audit log write.
     *
     * @param  array<string, mixed>  $payload  log fields; tenant_id MUST be present
     * @return AuditLog|null the inserted row, or null when no tenant_id provided
     */
    public function execute(array $payload): ?AuditLog
    {
        // Guard: tenant_id is the only hard requirement — without it the
        // row would violate NOT NULL and cause a constraint error.
        // 安全守卫：tenant_id 是唯一强制字段——缺它会违反 NOT NULL 约束。
        if (! isset($payload['tenant_id']) || $payload['tenant_id'] === null) {
            return null;
        }

        return AuditLog::create([
            'tenant_id' => (int) $payload['tenant_id'],
            'member_id' => $payload['member_id'] ?? null,
            'action' => $payload['action'] ?? 'unknown',
            'target_type' => $payload['target_type'] ?? null,
            'target_id' => $payload['target_id'] ?? null,
            'ip' => $payload['ip'] ?? null,
            'user_agent' => $payload['user_agent'] ?? null,
            'request_id' => $payload['request_id'] ?? null,
            'payload' => $payload['payload'] ?? null,
        ]);
    }
}
