<?php

namespace App\Support;

/**
 * Unified error code registry.
 *
 * Rules:
 * - All codes are 5-digit integers.
 * - Never reuse or skip a code once shipped.
 * - 0 is reserved for SUCCESS and MUST NOT be used as an error.
 */
final class ErrorCode
{
    // ---------- Success ----------
    /** Business logic succeeds. */
    public const SUCCESS = 0;

    // ---------- Generic request / auth errors (1xxxx) ----------
    /** Request validation failed (missing field, wrong type, failed rule). */
    public const PARAM_INVALID = 10001;

    /** User is not authenticated, or Bearer token is expired / revoked. */
    public const UNAUTHENTICATED = 10002;

    /** Authenticated user lacks required role / permission for this action. */
    public const FORBIDDEN = 10003;

    /** Targeted resource does not exist, or implicit model binding failed. */
    public const NOT_FOUND = 10004;

    /** Client exceeded the allowed request rate within the current window. */
    public const TOO_MANY_REQUESTS = 10005;

    /** Request HTTP method or route does not exist. */
    public const METHOD_NOT_ALLOWED = 10006;

    /** User account is disabled (users.status = 0). */
    public const ACCOUNT_DISABLED = 10007;

    /** Phone + password combination failed. */
    public const INVALID_CREDENTIALS = 10008;

    /** Request body exceeds server post_max_size limit — reduce file count or size. */
    /** 请求体超过服务器 post_max_size 限制，请减少单次文件数量或降低文件体积。 */
    public const REQUEST_TOO_LARGE = 10009;

    // ---------- Tenant (2xxxx) ----------
    /** Target tenant is disabled or frozen by admin. */
    public const TENANT_DISABLED = 20001;

    /** Tenant quota / balance is insufficient to perform the action. */
    public const QUOTA_EXCEEDED = 20002;

    /** Authenticated user has no active membership in the target tenant. */
    public const TENANT_ACCESS_DENIED = 20003;

    /** Target member does not exist or is not an active member of this tenant. */
    /** 目标成员不存在，或不是当前租户的有效成员。 */
    public const MEMBER_NOT_FOUND = 20004;

    /** Tenant has reached its member count quota (plan limit or manual cap). */
    /** 租户成员数已达 plan 配额或手动上限 quota_members。 */
    public const MEMBER_LIMIT_EXCEEDED = 20005;

    /** Current member lacks the permission to perform the target action on members. */
    /** 当前成员不具备 member.manage 等操作权限（非角色非法，是正常权限拒绝）。 */
    public const MEMBER_OPERATION_FORBIDDEN = 20006;

    /** Target user already has an active membership in this tenant — duplicate invite rejected. */
    /** 目标用户已是本租户的有效成员，重复邀请被拒。 */
    public const USER_ALREADY_MEMBER = 20007;

    /** Invitation code is missing, expired, already used, revoked, or phone mismatch. */
    /** 邀请码不存在 / 已过期 / 已使用 / 已撤销 / 手机号不匹配——对外统一此码，不枚举。 */
    public const INVITATION_INVALID = 20008;

    /** Current member's role string is not one of the five known tenant roles — data integrity issue. */
    /** 当前成员角色值不在 owner/admin/accountant/reviewer/viewer 五者之中，属于数据脏值。 */
    public const ROLE_NOT_ALLOWED = 20009;

    /** Subscription / trial expired — read-only mode: reads + export allowed, writes rejected.
     * 语义不同于 TENANT_DISABLED：到期不是身份失效，token 仍保留，只是写操作被拒。 */
    public const TENANT_EXPIRED = 20010;

    // ---------- Client / Customer archive (3xxxx) ----------
    /** Client credit_code is duplicated within the same tenant. */
    /** 同租户内 credit_code 已存在（重复建档被拒）。 */
    public const CLIENT_CODE_DUPLICATE = 30001;

    // ---------- Documents (4xxxx) ----------
    /** Single document file fails type/size validation — non-blocking for batch. */
    /** 文件类型不支持或超出 20MB 上限（单文件级，不阻断整批）。 */
    public const DOCUMENT_FILE_INVALID = 40001;

    /** File storage or DB insert failed for a single document — non-blocking. */
    /** 文件落盘或入库失败（单文件级）。 */
    public const DOCUMENT_STORE_FAILED = 40002;

    /** Duplicate hit — same file_hash already exists under this tenant. Non-error, informational. */
    /** 重复命中：同租户已存在该 hash 的单据，未新建。非错误，仅前端提示用。 */
    public const DOCUMENT_DUPLICATE = 40003;

    /** Target client is the same as current owner — no-op, event not written. */
    /** 目标客户与当前归属相同，无需变更（未写入事件）。 */
    public const DOCUMENT_CLIENT_UNCHANGED = 40004;

    /** 单据解析失败次数 >= 3，拒绝继续触发。 */
    public const DOCUMENT_PARSE_LIMIT_EXCEEDED = 40005;

    /** 单据当前状态不允许解析（已复核 5，属于终态）。 */
    public const DOCUMENT_ALREADY_REVIEWED = 40006;

    /** XML 语法错误：libxml 无法解析到 DOM——"文件损坏"类。 */
    /** XML 语法错误：libxml 无法解析——文件损坏或截断，前端提示重新上传原文件。 */
    public const XML_PARSE_INVALID = 40007;

    /** XML 语法合法但结构未识别：找不到发票号节点——"格式不认识"类。 */
    /** XML 解析成功但找不到发票号节点（候选 InvoiceNumber/EInvoiceNumber/InvoiceNo 全空）——格式无法识别。 */
    public const XML_STRUCTURE_UNKNOWN = 40008;

    /** OFD 包非法：不是合法 ZIP / 缺 OFD.xml 入口——"文件损坏"类。 */
    /** OFD 包非法：不是合法 ZIP / 缺 OFD.xml 入口——与"结构不认识"分开，前端可区分文件坏了 vs 格式不认识。 */
    public const OFD_PACKAGE_INVALID = 40009;

    /** 手动 reparse 不支持的格式（.xml / .ofd）—— 这些单据是本地同步解析的，不走 AI 队列。 */
    /** 手动重解析只支持走 AI 队列的格式（pdf / jpg / png），XML/OFD 在上传时已同步解析完毕，重解析请重新上传。 */
    public const DOCUMENT_PARSE_UNSUPPORTED_FORMAT = 40010;

    // ---------- AI tasks (5xxxx) ----------
    /** Provider 调用失败（可重试与否由异常携带）。 */
    public const AI_PROVIDER_ERROR = 50001;

    /** AI 任务不存在。 */
    public const AI_TASK_NOT_FOUND = 50002;

    /** 对终态任务重复执行 / 取消执行中任务——状态机非法迁移。 */
    public const AI_TASK_INVALID_STATE = 50003;

    /** Provider 缺 key 或 task_map 缺映射——配置缺失。 */
    public const AI_CONFIG_MISSING = 50004;

    /** AI 并发闸门已满（RUNNING 数 ≥ quota_ai_concurrency），请稍后重试。 */
    public const AI_CONCURRENCY_FULL = 50005;

    /** 输出预算耗尽（finish_reason=length）——推理+正文合计超过 max_tokens，正文被截断为空。 */
    public const AI_OUTPUT_TRUNCATED = 50006;

    /** 模型判定该文件不是中国境内增值税发票（境外小票、收据、银行回单等），未做字段解析。 */
    /** Model explicitly returned is_invoice=false — this file is not a Chinese VAT invoice. */
    public const AI_NOT_INVOICE = 50009;

    /** 模型有效返回但没有可用的票据字段（既非截断也非明确非发票）——需人工录入。 */
    /** Model returned OK but no usable invoice fields — manual entry required. */
    public const AI_EMPTY_RESULT = 50010;

    /** ai_channel 与 provider base_url 不一致：声明 airgapped 但 base_url 解析到公网 host。 */
    /** Tenant claims ai_channel=airgapped but the resolved provider base_url points to a public host — deliberate safety breach. */
    public const AI_CHANNEL_MISCONFIG = 50011;

    // ---------- Excel export (6xxxx) ----------
    /** Export row count exceeds configured hard limit (config/export.php max_rows). */
    public const EXPORT_ROW_LIMIT_EXCEEDED = 60001;

    /** Selection mode: some document_ids are missing / soft-deleted / not in this tenant. */
    public const EXPORT_SELECTION_INVALID  = 60002;

    // ---------- Knowledge Base (7xxxx) — Phase 1 keyword-only ----------
    /** Extension not in the whitelist — only .txt / .md / .docx / .pdf are accepted. */
    public const KB_FILE_TYPE_UNSUPPORTED = 70001;

    /** Duplicate content — same content_hash already exists under this tenant (non-failed status). */
    public const KB_DOCUMENT_DUPLICATE = 70002;

    /** Content empty or zero chunks produced after splitting — body too short or only whitespace. */
    public const KB_CONTENT_EMPTY = 70003;

    /** Extension is recognizable but content cannot be read: encrypted PDF, corrupted PDF, docx without word/document.xml. */
    /** 扩展名在白名单内但内容读不出：加密 PDF、损坏 PDF、结构非法/缺 document.xml 的 docx。 */
    public const KB_FILE_UNREADABLE = 70004;

    // ---------- Infrastructure (9xxxx) ----------
    /** Unhandled internal error — inspect logs with request_id. */
    public const SERVER_ERROR = 90001;

    private function __construct() {}
}
