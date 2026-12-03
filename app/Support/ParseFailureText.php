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

    public const UNRECOGNIZED = '未识别到有效票据信息，请确认是否为可识别的中国增值税发票，或换一张更清晰的图片。';

    public const FALLBACK = '票据解析失败，请稍后重试或联系客服。';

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

        // 模型没吐出可用字段 —— 空模板、非中国发票、图片过于模糊
        foreach (['no usable fields', 'is_invoice', 'empty response', 'no content'] as $needle) {
            if (str_contains($lower, $needle)) {
                return self::UNRECOGNIZED;
            }
        }

        // 业务闸门自己的中文文案（如"未识别到有效发票号"）已经在写入前生成，继续沿用
        if (preg_match('/[\x{4e00}-\x{9fa5}]/u', $raw) === 1) {
            return $raw;
        }

        return self::FALLBACK;
    }
}
