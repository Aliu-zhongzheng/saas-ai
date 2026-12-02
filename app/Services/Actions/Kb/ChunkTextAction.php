<?php

namespace App\Services\Actions\Kb;

/**
 * ChunkTextAction — 中文友好的文本切片器。
 *
 * 规则：
 *   1) 先按空行（\n\n+）拆段落，去掉纯空白段
 *   2) 逐段累加进当前 buffer；累加后长度 > maxChars 则落盘为 chunk，
 *      下一 buffer 从上一 chunk 末尾回退 overlap 字符开始
 *   3) 单段 > maxChars：按中文句号/问号/感叹号/分号切句，再按累加规则处理；
 *      单句仍超长 (> 1500 字) 才硬切
 *   4) 每 chunk 去首尾空白；同 content_hash 的 chunk 丢弃（保留先出现的 seq）
 *   5) 输入 trim 后为空 → 返回 []
 *
 * @phpstan-type ChunkArray array<int, string>
 */
final class ChunkTextAction
{
    /**
     * @param  string  $text       原始文本（UTF-8）
     * @param  int  $maxChars      单个 chunk 的最大字符数（默认 700）
     * @param  int  $overlap       相邻 chunk 间的重叠字符数（默认 100）
     * @return ChunkArray  有序 chunk 文本数组（seq 即数组下标）
     */
    public function execute(string $text, int $maxChars = 700, int $overlap = 100): array
    {
        // 每次调用独立重置 —— 防止实例复用时 buffer 残留
        $this->buffer = '';

        $text = trim($text);
        if ($text === '') {
            return [];
        }

        // 1) 按空行拆段落 —— \n\n+ = 一个或多个空行
        $paragraphs = preg_split('/\n\s*\n+/u', $text);
        // 过滤纯空白段
        $paragraphs = array_values(array_filter(
            $paragraphs,
            fn ($p) => trim($p) !== '',
        ));

        if ($paragraphs === []) {
            return [];
        }

        $chunks = [];
        $seenHashes = [];

        foreach ($paragraphs as $paragraph) {
            $para = trim($paragraph);

            // 段落本身 > maxChars：进一步按句子切
            if (mb_strlen($para, 'UTF-8') > $maxChars) {
                $sentences = $this->splitIntoSentences($para);
                $this->accumulateSentences(
                    $sentences,
                    $maxChars,
                    $overlap,
                    $chunks,
                    $seenHashes,
                );
            } else {
                // 短段落直接累加
                $this->appendToBuffer($para, $maxChars, $overlap, $chunks, $seenHashes);
            }
        }

        // 最后一个 buffer 未溢出时也要落盘
        if (isset($this->buffer) && trim($this->buffer) !== '') {
            $this->emitChunk($this->buffer, $chunks, $seenHashes);
        }

        return $chunks;
    }

    // ---- 内部缓冲区（每个 execute() 调用独立，不会污染并发请求） ----
    /** @var string 累积中 */
    private string $buffer = '';

    /**
     * 按中文标点切句；单句仍 > 1500 字则硬切。
     *
     * @return ChunkArray
     */
    private function splitIntoSentences(string $text): array
    {
        // 按 。！？； 拆分，同时保留分隔符（用 PREG_SPLIT_DELIM_CAPTURE）
        $parts = preg_split('/([。！？；.!?;])/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);

        $sentences = [];
        $current = '';

        foreach ($parts as $part) {
            $current .= $part;
            // 遇到终结标点就切句
            if (preg_match('/[。！？；.!?;]/u', $part)) {
                $trimmed = trim($current);
                if ($trimmed !== '') {
                    $sentences[] = $trimmed;
                }
                $current = '';
            }
        }
        // 残留部分（结尾无标点）
        $current = trim($current);
        if ($current !== '') {
            $sentences[] = $current;
        }

        // 对超长单句硬切（> 1500 字）
        $hardCut = [];
        foreach ($sentences as $s) {
            if (mb_strlen($s, 'UTF-8') > 1500) {
                $hardCut = array_merge($hardCut, $this->hardSplit($s, 1500));
            } else {
                $hardCut[] = $s;
            }
        }

        return $hardCut;
    }

    /**
     * 硬切字符串 —— 按字符数等长分割。
     *
     * @return ChunkArray
     */
    private function hardSplit(string $text, int $size): array
    {
        $result = [];
        $len = mb_strlen($text, 'UTF-8');
        for ($i = 0; $i < $len; $i += $size) {
            $chunk = mb_substr($text, $i, $size, 'UTF-8');
            $trimmed = trim($chunk);
            if ($trimmed !== '') {
                $result[] = $trimmed;
            }
        }
        return $result;
    }

    /**
     * 把一句话加入 buffer，溢出时落盘 chunk。
     */
    private function appendToBuffer(
        string $text,
        int $maxChars,
        int $overlap,
        array &$chunks,
        array &$seenHashes,
    ): void {
        // 重置 buffer（每个段落开始前）
        $this->buffer = $this->buffer ?? '';

        $glue = $this->buffer !== '' ? "\n" : '';
        $candidate = $this->buffer . $glue . $text;

        if (mb_strlen($candidate, 'UTF-8') > $maxChars && $this->buffer !== '') {
            // 保存 pre-emit buffer 尾部用于 overlap（emitChunk 会清空 buffer）
            $prevBuffer = $this->buffer;
            // 落盘当前 buffer
            $this->emitChunk($prevBuffer, $chunks, $seenHashes);
            // 新 buffer：从上一 chunk 末尾回退 overlap 字符 + 当前段落
            $prevEnd = mb_strlen($prevBuffer, 'UTF-8');
            $startFrom = max(0, $prevEnd - $overlap);
            $this->buffer = mb_substr($prevBuffer, $startFrom, null, 'UTF-8') . "\n" . $text;
        } else {
            $this->buffer = $candidate;
        }
    }

    /**
     * 句子累加器 —— 逐句加入 buffer，溢出则落盘。
     *
     * @param  ChunkArray  $sentences
     * @param  int  $maxChars
     * @param  int  $overlap
     * @param  ChunkArray  $chunks  OUTPUT
     * @param  array<string, int>  $seenHashes  content_hash → seq
     */
    private function accumulateSentences(
        array $sentences,
        int $maxChars,
        int $overlap,
        array &$chunks,
        array &$seenHashes,
    ): void {
        $this->buffer = $this->buffer ?? '';

        foreach ($sentences as $sentence) {
            $candidate = $this->buffer . $sentence;

            if (mb_strlen($candidate, 'UTF-8') > $maxChars && $this->buffer !== '') {
                // 保存 pre-emit buffer（emitChunk 会清空）
                $prevBuffer = $this->buffer;
                // 落盘
                $this->emitChunk($prevBuffer, $chunks, $seenHashes);
                // 回退 overlap 字符 + 当前句子
                $prevLen = mb_strlen($prevBuffer, 'UTF-8');
                $startFrom = max(0, $prevLen - $overlap);
                $this->buffer = mb_substr($prevBuffer, $startFrom, null, 'UTF-8') . $sentence;
            } else {
                $this->buffer = $candidate;
            }
        }
    }

    /**
     * 将 buffer 内容作为 chunk 落盘（去首尾空白 + content_hash 去重）。
     *
     * @param  string  $text
     * @param  ChunkArray  $chunks  OUTPUT
     * @param  array<string, int>  $seenHashes  content_hash → seq
     */
    private function emitChunk(string $text, array &$chunks, array &$seenHashes): void
    {
        $trimmed = trim($text);
        if ($trimmed === '') {
            $this->buffer = '';
            return;
        }

        $hash = hash('sha256', $trimmed);
        if (isset($seenHashes[$hash])) {
            // 重复 —— 保留先出现的 seq，丢弃当前
            $this->buffer = '';
            return;
        }

        $seenHashes[$hash] = count($chunks);
        $chunks[] = $trimmed;
        $this->buffer = '';
    }
}
