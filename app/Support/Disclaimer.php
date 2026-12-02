<?php

namespace App\Support;

/**
 * Single source of truth for compliance disclaimer copy across the API.
 * 合规免责声明文案唯一来源：导出文件与 KB 回复措辞略有不同（文件 vs 回复），
 * 但统一从此处引用，避免前端硬编码或多处复制导致合规文本漂移。
 *
 * Usage:
 *   - Export xlsx:    Disclaimer::EXPORT
 *   - KB query reply: Disclaimer::KB_REPLY
 */
final class Disclaimer
{
    public const EXPORT = '本文件由 AI 辅助生成，仅供会计人工复核参考，不构成财税、审计或法律建议。';

    public const KB_REPLY = '本回复由 AI 辅助生成，仅供参考，不构成财税、审计或法律建议。';

    private function __construct() {}
}
