<?php

namespace App\Services\Actions\Kb;

use App\Models\KbDocument;
use Illuminate\Support\Facades\DB;

/**
 * SearchKnowledgeAction — 阶段一关键词检索（零 AI 调用）。
 *
 * 流程：
 *   1) 归一化：trim、全角转半角、标点转空格、转小写
 *   2) 候选词生成：
 *      - 按空白切分，保留长度 ≥ 2 的片段
 *      - 含中文的片段额外生成 2-gram
 *      - 去停用词（内置常量数组）
 *      - 候选词去重、按长度倒序、最多取 12 个
 *   3) 无候选词 → 返回 []
 *   4) SQL 取候选集（上限 200 条防全表）：
 *      kb_chunks JOIN kb_documents，tenant 过滤 + 可见性过滤 + status=3 + LIKE 匹配候选词
 *   5) PHP 二次打分：
 *      score = Σ (mb_strlen(word) * 2) + 6 标题命中 + 3 分类命中
 *      命中词数 = 0 的丢弃
 *   6) 排序 score desc, id asc，取 limit
 *   7) 返回结果并截断 content 到 300 字（content_full 保留原文）
 *
 * 安全：LIKE 的 % 和 _ 必须转义，禁止 whereRaw 拼未转义输入。
 * 零 AI：本类任何分支都不调用 provider，不写 usage_records。
 */
final class SearchKnowledgeAction
{
    /**
     * Stopwords — 内置常量，覆盖中文常用停用词 + 语气词。
     * 停用词在候选词生成阶段剔除，避免生成无意义的搜索关键词。
     *
     * @var array<int, string>
     */
    private const STOPWORDS = [
        '的', '了', '是', '在', '和', '与', '或', '及', '对', '为',
        '如何', '怎么', '怎样', '什么', '多少', '哪些',
        '请问', '一下', '可以', '需要',
        '吗', '呢', '啊', '这', '那', '有', '无',
    ];

    /**
     * 分类关键词映射 — 用于打分时命中 d.category 额外加 3 分。
     *
     * @var array<string, array<int, string>>
     */
    private const CATEGORY_KEYWORDS = [
        'tax'          => ['税', '增值税', '起征', '纳税', '税局', '发票', '申报', 'tax', 'vat'],
        'accounting'   => ['会计', '做账', '记账', '分录', '凭证', '会计', 'accounting', 'bookkeep'],
        'registration' => ['注册', '工商', '登记', '变更', '注销', 'registration', 'company'],
        'qa'           => [], // qa_pair 类别本身没有关键词加成，内容会自然命中
    ];

    /**
     * Execute keyword search.
     *
     * @param  int  $tenantId
     * @param  string  $question  用户自然语言查询
     * @param  int|null  $clientId  客户级知识过滤（visibility=2 时）；null = 仅租户级
     * @param  int  $limit  最大返回条数
     * @return array<int, array{chunk_id: int, kb_document_id: int, title: string, category: string, content: string, content_full: string, score: int}>
     */
    public function execute(int $tenantId, string $question, ?int $clientId = null, int $limit = 5): array
    {
        // ── 1) 归一化 ──
        $normalized = $this->normalize($question);
        if ($normalized === '') {
            return [];
        }

        // ── 2) 候选词生成 ──
        $candidates = $this->generateCandidates($normalized);
        if ($candidates === []) {
            return [];
        }

        // ── 3) SQL 取候选集 ──
        $rows = $this->fetchCandidates($tenantId, $clientId, $candidates);
        if ($rows === []) {
            return [];
        }

        // ── 4) PHP 打分 + 排序 ──
        $scored = $this->scoreAndSort($rows, $candidates, $normalized, $limit);

        return $scored;
    }

    /**
     * Normalize query string.
     * 归一化：trim、全角转半角、标点转空格、转小写。
     */
    private function normalize(string $s): string
    {
        $s = trim($s);
        if ($s === '') {
            return '';
        }
        // 全角转半角（ASCII 范围）
        $s = mb_convert_kana($s, 'as', 'UTF-8');
        // 标点符号统一替换为空格（中英文标点 + 换行）
        $s = preg_replace('/[\p{P}\p{S}\s]+/u', ' ', $s);
        // 英文小写
        $s = mb_strtolower($s, 'UTF-8');
        return trim($s);
    }

    /**
     * Generate candidate keywords from normalized query.
     * 候选词生成：按空白切分 → 保留长度≥2 → 中文片生成 2-gram → 去停用词 → 去重 → 按长度倒序 → 取前 12。
     *
     * @return array<int, string>
     */
    private function generateCandidates(string $normalized): array
    {
        $raw = preg_split('/\s+/', $normalized, -1, PREG_SPLIT_NO_EMPTY);

        $words = [];
        foreach ($raw as $token) {
            // 长度 ≥ 2 才保留
            if (mb_strlen($token, 'UTF-8') < 2) {
                continue;
            }
            $words[] = $token;

            // 含中文 → 额外生成 2-gram
            if (preg_match('/\p{Han}/u', $token) && mb_strlen($token, 'UTF-8') >= 2) {
                $grams = $this->make2Grams($token);
                foreach ($grams as $gram) {
                    $words[] = $gram;
                }
            }
        }

        // 去停用词
        $stopwordsLower = array_map(fn ($w) => mb_strtolower($w, 'UTF-8'), self::STOPWORDS);
        $words = array_values(array_filter(
            $words,
            fn ($w) => ! in_array(mb_strtolower($w, 'UTF-8'), $stopwordsLower, true),
        ));

        // 去重
        $words = array_values(array_unique($words));

        // 按长度倒序（长关键词更有区分度，优先匹配）
        usort($words, fn ($a, $b) => mb_strlen($b, 'UTF-8') <=> mb_strlen($a, 'UTF-8'));

        // 最多取 12 个（防止 SQL LIKE 组合爆炸）
        return array_slice($words, 0, 12);
    }

    /**
     * Generate overlapping 2-grams from a Chinese string.
     * 2-gram 生成："小规模纳税人" → ["小规", "规模", "模纳", "纳税", "税人"]
     *
     * @return array<int, string>
     */
    private function make2Grams(string $s): array
    {
        $grams = [];
        $len = mb_strlen($s, 'UTF-8');
        for ($i = 0; $i < $len - 1; $i++) {
            $gram = mb_substr($s, $i, 2, 'UTF-8');
            if (mb_strlen($gram, 'UTF-8') === 2) {
                $grams[] = $gram;
            }
        }
        return $grams;
    }

    /**
     * Fetch candidate rows from DB (max 200 to avoid full table scan).
     * SQL 候选集：kb_chunks JOIN kb_documents，tenant 隔离 + 可见性 + status=3 + LIKE 匹配。
     * 安全：LIKE 的 % 和 _ 必须转义。
     *
     * @param  array<int, string>  $words
     * @return array<int, array<string, mixed>>
     */
    private function fetchCandidates(int $tenantId, ?int $clientId, array $words): array
    {
        $query = DB::table('kb_chunks as c')
            ->join('kb_documents as d', 'd.id', '=', 'c.kb_document_id')
            ->where('c.tenant_id', $tenantId)
            ->where('d.tenant_id', $tenantId)
            ->whereNull('d.deleted_at')
            ->where('d.status', KbDocument::STATUS_READY);

        // 可见性过滤
        $query->where(function ($q) use ($clientId) {
            $q->where('d.visibility', KbDocument::VISIBILITY_TENANT);
            if ($clientId !== null) {
                $q->orWhere(function ($qq) use ($clientId) {
                    $qq->where('d.visibility', KbDocument::VISIBILITY_CLIENT)
                      ->where('d.client_id', $clientId);
                });
            }
        });

        // LIKE 候选词匹配 —— 每个词一个 orWhere（安全：escapeLike 处理 % 和 _）
        // LIKE 左右通配 + 小写匹配（MySQL 默认 collation 大小写不敏感，但保险起见还是 lower）
        $query->where(function ($q) use ($words) {
            foreach ($words as $word) {
                $escaped = $this->escapeLike($word);
                $q->orWhere('c.content', 'like', "%{$escaped}%");
            }
        });

        $query->select(
            'c.id as chunk_id',
            'c.content',
            'd.id as kb_document_id',
            'd.title',
            'd.category',
            'd.visibility',
            'd.client_id',
        );

        $query->limit(200);

        return $query->get()->toArray();
    }

    /**
     * Escape special LIKE characters (% and _) in user input.
     * 转义 LIKE 通配符，防止用户输入的 % 和 _ 被当作通配符。
     */
    private function escapeLike(string $s): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $s);
    }

    /**
     * Score candidate rows + sort + truncate.
     *
     * 打分规则：
     *   score = Σ over matched words (mb_strlen(word) * 2)
     *         + 6  if word hits d.title
     *         + 3  if word hits d.category's keyword group
     *   命中词数 = 0 的丢弃
     *
     * @param  array<int, array<string, mixed>>  $rows  from fetchCandidates
     * @param  array<int, string>  $candidates  keyword candidates
     * @param  string  $normalizedQuery  原始归一化查询
     * @param  int  $limit  最大返回条数
     * @return array<int, array<string, mixed>>
     */
    private function scoreAndSort(array $rows, array $candidates, string $normalizedQuery, int $limit): array
    {
        // category keyword map 反查（category → 它对应的词表）
        $categoryMap = [];
        foreach (self::CATEGORY_KEYWORDS as $cat => $keywords) {
            foreach ($keywords as $kw) {
                $categoryMap[mb_strtolower($kw, 'UTF-8')] = $cat;
            }
        }

        $scored = [];

        foreach ($rows as $row) {
            $contentLower = mb_strtolower((string) $row->content, 'UTF-8');
            $titleLower = mb_strtolower((string) $row->title, 'UTF-8');
            $category = (string) $row->category;

            $score = 0;
            $matchedWordCount = 0;

            foreach ($candidates as $word) {
                $wordLower = mb_strtolower($word, 'UTF-8');

                // 检查内容是否命中
                if (mb_strpos($contentLower, $wordLower) !== false) {
                    $score += mb_strlen($word, 'UTF-8') * 2;
                    $matchedWordCount++;

                    // 标题命中 → 额外 +6
                    if (mb_strpos($titleLower, $wordLower) !== false) {
                        $score += 6;
                    }
                }
            }

            // 分类加成：query 中的词命中 category 的关键词组 → +3
            $categoryBoost = false;
            $catKeywords = self::CATEGORY_KEYWORDS[$category] ?? [];
            if ($catKeywords !== []) {
                foreach ($catKeywords as $catKw) {
                    $catKwLower = mb_strtolower($catKw, 'UTF-8');
                    if (mb_strpos($normalizedQuery, $catKwLower) !== false) {
                        $categoryBoost = true;
                        break;
                    }
                }
            }
            if ($categoryBoost) {
                $score += 3;
            }

            // 命中词数 = 0 → 丢弃（理论上 SQL 已过滤，但 PHP 打分再兜底）
            if ($matchedWordCount === 0) {
                continue;
            }

            // 截断 content 到 300 字
            $contentFull = (string) $row->content;
            $contentPreview = mb_strlen($contentFull, 'UTF-8') > 300
                ? mb_substr($contentFull, 0, 300, 'UTF-8') . '...'
                : $contentFull;

            $scored[] = [
                'chunk_id' => (int) $row->chunk_id,
                'kb_document_id' => (int) $row->kb_document_id,
                'title' => (string) $row->title,
                'category' => $category,
                'content' => $contentPreview,
                'content_full' => $contentFull,
                'score' => $score,
            ];
        }

        // 排序：score desc, id asc（chunk_id 决定同分时先出现的片段优先）
        usort($scored, function ($a, $b) {
            if ($a['score'] !== $b['score']) {
                return $b['score'] <=> $a['score'];
            }
            return $a['chunk_id'] <=> $b['chunk_id'];
        });

        return array_slice($scored, 0, $limit);
    }
}
