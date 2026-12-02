<?php

namespace App\Services\Actions\Auth;

use App\Models\Tenant;

/**
 * Generate a globally unique tenant code in the format T + 6 chars.
 * 生成全局唯一租户编码：'T' + 6 位大写字母数字，剔除易混字符 0/O/1/I。
 *
 * Alphabet: A-Z minus O and I, plus 2-9 minus 0 and 1 = 24 + 8 = 32 chars.
 * Total combinations: 32^6 ≈ 1.07 billion — collision probability is
 * extremely low, but we still retry up to 5 times defensively.
 * 可用字符集：A-Z 去掉 O/I + 2-9 去掉 0/1 = 32 个字符。
 * 总组合数 32^6 ≈ 10.7 亿，碰撞概率极低，但仍重试最多 5 次兜底。
 *
 * Throws SERVER_ERROR after max retries — caller should return 500.
 * 超过重试次数抛 SERVER_ERROR（90001），由 Service 层返回 500。
 */
final class GenerateTenantCodeAction
{
    private const MAX_RETRIES = 5;
    private const CODE_LENGTH = 6;

    /**
     * Alphabet excluding visually-confusable characters.
     * 剔除易混字符：0/O/1/I。
     *
     * @var string
     */
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    /**
     * Execute the code generation.
     *
     * @return string unique tenant_code
     * @throws \RuntimeException when uniqueness cannot be guaranteed after retries
     */
    public function execute(): string
    {
        for ($attempt = 0; $attempt < self::MAX_RETRIES; $attempt++) {
            $code = 'T' . $this->randomSuffix();

            if (! Tenant::where('code', $code)->exists()) {
                return $code;
            }
            // Collision — retry with fresh random suffix.
            // 碰撞，重新生成随机后缀再试。
        }

        // Extremely rare — raise so the caller can surface 500.
        // 超过最大重试次数，抛异常由 Service 层转为 500。
        throw new \RuntimeException(
            'Failed to generate a unique tenant_code after '.self::MAX_RETRIES.' attempts.',
        );
    }

    /**
     * Build the 6-char random suffix from the safe alphabet.
     * 从安全字符集生成 6 位随机后缀。
     */
    private function randomSuffix(): string
    {
        $max = strlen(self::ALPHABET) - 1;
        $suffix = '';

        for ($i = 0; $i < self::CODE_LENGTH; $i++) {
            $suffix .= self::ALPHABET[random_int(0, $max)];
        }

        return $suffix;
    }
}
