<?php

namespace App\Support;

/**
 * User-facing text for document parse failures.
 * 单据解析失败时的对外文案：只回可操作结论。
 *
 * documents.error_message 会随单据详情直接返回给终端用户（前端抽屉里展示），
 * 因此 provider 的原始异常（cURL 报错、HTTP 状态、内部端点、类名）一律不得写进去；
 * 那些明细留在 ai_tasks.error_message 与日志里，按 task_id 排查（RISK-008）。
 */
final class ParseFailureText
{
    public const NETWORK = '票据识别服务暂时不可用，请稍后重试。';

    public const NEGATIVE = '该文件不是可识别的中国境内增值税发票（模型判定），未做字段解析。请确认后重新上传正确的发票。';

    public const UNRECOGNIZED = '未识别到有效票据信息，请确认是否为可识别的中国增值税发票，或换一张更清晰的图片。';

    public const FALLBACK = '票据解析失败，请稍后重试或联系客服。';

    /**
     * Gate message when the OCR payload has no usable invoice number (RISK-011).
     * 票号缺失时的对外文案：必须给出可操作原因，不能只说"请确认票据类型"——
     * 用户看不懂"票据类型"，实测最常见的三种成因是票号被遮挡、一图多票、根本不是发票。
     *
     * 必须保持含中文——SyncDocumentFromTaskAction 在 forcedFailed 分支里直接把本方法输出写进
     * documents.error_message，之后又可能从其他路径被 ParseFailureText::from() 二次处理；
     * from() 的中文透传分支（preg_match 命中中文字形）依赖本方法输出自带中文，否则那条文案
     * 会被 fallback 常量覆盖掉。
     */
    public static function missingInvoiceNo(string $rawInvoiceNo): string
    {
        $displayNo = $rawInvoiceNo !== '' ? $rawInvoiceNo : '(空)';

        return '未识别到有效发票号（OCR 读到：' . mb_substr($displayNo, 0, 100) . '），请确认票据类型；'
            . '常见原因：发票号码被印章或折痕遮挡、一张图片里有多张发票、上传的不是发票。'
            . '请按「一张图一张发票」重新上传，或核对票据类型后重试。';
    }

    /**
     * Map a raw task error into a message that is safe to show to end users.
     */
    public static function from(?string $raw): string
    {
        $raw = trim((string) $raw);

        if ($raw === '') {
            return self::FALLBACK;
        }

        $lower = strtolower($raw);

        // 网络 / 超时 / 上游 5xx —— 用户能做的只有稍后重试
        foreach (['curl error', 'connection', 'timed out', 'timeout', 'ssl', 'http 5', 'could not resolve', 'connection reset'] as $needle) {
            if (str_contains($lower, $needle)) {
                return self::NETWORK;
            }
        }

        // 模型明确判非发票 —— 精确匹配 is_invoice=false（比下方模糊的 is_invoice 更优先）
        // 这是 50009 AI_NOT_INVOICE 专属路由，给用户更明确的文案"你的文件不是发票"
        if (str_contains($lower, 'is_invoice=false')) {
            return self::NEGATIVE;
        }

        // 模型没吐出可用字段 —— 空模板、图片过于模糊、普通空结果
        foreach (['no usable fields', 'is_invoice', 'empty response', 'no content'] as $needle) {
            if (str_contains($lower, $needle)) {
                return self::UNRECOGNIZED;
            }
        }

        // 业务闸门自己的中文文案（如"未识别到有效发票号"）已经在写入前生成，继续沿用
        // 这条分支也是 missingInvoiceNo 必须带中文的原因——如果文案碰巧全是 ASCII，
        // 下一次 from() 会把它当 fallback 覆盖掉，丢失可操作信息。
        if (preg_match('/[\x{4e00}-\x{9fa5}]/u', $raw) === 1) {
            return $raw;
        }

        return self::FALLBACK;
    }
}
