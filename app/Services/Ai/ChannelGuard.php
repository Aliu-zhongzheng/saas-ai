<?php

namespace App\Services\Ai;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Guard that prevents "airgapped" tenants from accidentally using a public
 * provider base_url. 职责单一：只判定 base_url 是否指向内网/安全，
 * 不做任何业务逻辑（不写库、不调 provider、不碰单据）。
 *
 * 判据：
 *   - $channel !== 'airgapped' → 直接放行（standard / domestic 不受此 guard 约束）
 *   - host = localhost / ::1  → 安全
 *   - host = IPv4 私有网段之一 → 安全
 *     10.0.0.0/8, 172.16.0.0/12, 192.168.0.0/16, 127.0.0.0/8
 *   - host 在 config('ai.private_hosts') 白名单内 → 安全
 *   - 其余一律视为公网（包括公网 IP、公网域名）
 *
 * 不做 DNS 解析去猜——白名单是给内网域名的唯一通道。
 * 部署了 airgapped + 内网域名的项目，必须在 config 层把该域名加进
 * ai.private_hosts，否则会被误判为公网并被拒绝。
 */
final class ChannelGuard
{
    /**
     * Resolve provider base_url for a named channel.
     *
     * @throws RuntimeException  when ai.channels.<channel>.provider is missing
     *                           or ai.providers.<provider>.base_url is empty
     */
    public function resolveBaseUrl(string $channel): string
    {
        $provider = (string) (config("ai.channels.{$channel}.provider") ?? '');
        if ($provider === '') {
            throw new RuntimeException(
                "ChannelGuard: missing ai.channels.{$channel}.provider"
            );
        }

        $baseUrl = (string) (config("ai.providers.{$provider}.base_url") ?? '');
        if ($baseUrl === '') {
            throw new RuntimeException(
                "ChannelGuard: ai.providers.{$provider}.base_url is empty — misconfiguration"
            );
        }

        return $baseUrl;
    }

    /**
     * Single-tenant safety check — the canonical decision point.
     * 单租户安全判定——所有调用路径（任务层、命令行、boot 自检）
     * 都走这一个方法，以后改判据只改这里。
     *
     * 判定顺序：
     *   1) $channel !== 'airgapped' → return null（standard / domestic 直接放行）
     *   2) resolveBaseUrl 抛 RuntimeException → return 非空（配置缺失也是最该拦的场景）
     *   3) isPrivateBaseUrl 为 true → return null
     *   4) 否则 return 非空，host 从 parse_url 取，取不到用 '(unknown-host)'
     *
     * 不接收 $tenant 对象，只收 id + channel，保持无副作用。
     *
     * @param  int  $tenantId  Used only in the failure message.
     * @param  string  $channel  Already-resolved channel name.
     */
    public function checkForTenant(int $tenantId, string $channel): ?string
    {
        // 1) non-airgapped channels are out of scope — fast-path
        if ($channel !== 'airgapped') {
            return null;
        }

        // 2) resolveBaseUrl failure → must fail (misconfiguration is the top danger)
        try {
            $baseUrl = $this->resolveBaseUrl('airgapped');
        } catch (RuntimeException $e) {
            return "tenant #{$tenantId} declares airgapped but channel base_url is misconfigured";
        }

        // 3) private → pass
        if ($this->isPrivateBaseUrl($baseUrl)) {
            return null;
        }

        // 4) public → fail
        $host = (string) (parse_url($baseUrl, PHP_URL_HOST) ?? '(unknown-host)');

        return "tenant #{$tenantId} airgapped resolves to public base_url host {$host}";
    }

    /**
     * Parse a provider URL and decide whether its host is considered
     * private / in-network.
     *
     * Returns false for:
     *   - malformed URLs (parse_url returns false host)
     *   - anything that is neither a localhost / link-local loopback,
     *     nor an IPv4 private address, nor a whitelisted domain
     */
    public function isPrivateBaseUrl(string $url): bool
    {
        $host = (string) (parse_url($url, PHP_URL_HOST) ?? '');
        if ($host === '') {
            return false;
        }

        // Strip IPv6 bracketing — parse_url('http://[::1]:8080') returns host='[::1]'.
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $host = substr($host, 1, -1);
        }

        // 1) localhost / IPv6 loopback
        if ($host === 'localhost' || $host === '::1') {
            return true;
        }

        // 2) IPv4 — check private/loopback ranges
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $ip2long = ip2long($host);
            // 127.0.0.0/8   loopback
            // 10.0.0.0/8    private class A
            // 192.168.0.0/16 private class C
            // 172.16.0.0/12 private class B  (172.16.0.0 – 172.31.255.255)
            if (($ip2long & 0xFF000000) === 0x7F000000) return true; // 127.0.0.0/8
            if (($ip2long & 0xFF000000) === 0x0A000000) return true; // 10.0.0.0/8
            if (($ip2long & 0xFFFF0000) === 0xC0A80000) return true; // 192.168.0.0/16
            if (($ip2long & 0xFFF00000) === 0xAC100000) return true; // 172.16.0.0/12
        }

        // 3) Whitelisted hostname (internal domain, e.g. llm.corp.local)
        //    走 config() 而不是 env()——config:cache 后 env() 返回 null，
        //    白名单就会在生产上悄悄失效。
        $whitelist = $this->privateHostWhitelist();
        if ($whitelist !== []) {
            if (in_array($host, $whitelist, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Scan the DB for any tenant whose ai_channel = 'airgapped' and check
     * whether the resolved provider base_url is public.
     *
     * Returns null if every airgapped tenant resolves to a private URL
     * (or if no airgapped tenants exist at all).
     * Returns a human-readable failure reason otherwise, e.g.:
     *   "airgapped tenant(s) 1412, 1415 fail:
     *     tenant #1412 airgapped resolves to public base_url host api.deepseek.com
     *     tenant #1415 declares airgapped but channel base_url is misconfigured"
     *
     * 复用 checkForTenant——全局扫描与单租户判定共用同一套规则。
     */
    public function checkAirgapped(): ?string
    {
        $airgappedIds = $this->airgappedTenantIds();
        if ($airgappedIds === []) {
            return null;
        }

        $failures = [];
        foreach ($airgappedIds as $id) {
            $reason = $this->checkForTenant($id, 'airgapped');
            if ($reason !== null) {
                $failures[] = $reason;
            }
        }

        if ($failures === []) {
            return null;
        }

        return "airgapped tenant(s) fail: " . implode(' | ', $failures);
    }

    // ────────────────────────────────────────────────────────────────
    //  Helpers
    // ────────────────────────────────────────────────────────────────

    /**
     * Tenant ids that currently declare ai_channel = 'airgapped'.
     * Returns [] if none (the common pre-launch case).
     *
     * We only SELECT id — this guard never loads full tenant rows.
     *
     * @return list<int>
     */
    private function airgappedTenantIds(): array
    {
        try {
            $rows = DB::table('tenants')
                ->where('ai_channel', 'airgapped')
                ->pluck('id')
                ->all();

            return array_values(array_map('intval', $rows));
        } catch (\Throwable $e) {
            // Table missing (new install before migration) — treat as no tenants
            return [];
        }
    }

    /**
     * Parse the private-host whitelist from config('ai.private_hosts').
     * 必须走 config() 不能走 env()——config:cache 后 env() 返回 null，
     * 白名单就会在生产上悄悄失效。
     *
     * Empty string → [].  Whitespace and repeated commas are collapsed.
     *
     * @return list<string>
     */
    private function privateHostWhitelist(): array
    {
        $raw = (string) config('ai.private_hosts', '');
        $raw = trim($raw);
        if ($raw === '') {
            return [];
        }

        $parts = preg_split('/[\s,]+/', $raw, -1, PREG_SPLIT_NO_EMPTY);

        return array_values(array_unique(array_filter($parts)));
    }
}
