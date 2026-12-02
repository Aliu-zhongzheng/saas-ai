<?php

namespace App\Support;

/**
 * PDF → JPEG 转图（第一页 only）——基于 poppler pdftoppm。
 *
 * Windows 下统一用 '"' . $path . '"' 拼接，**不要用 escapeshellarg**
 * （会把中文/空格路径转成乱码）。
 */
final class PdfToImageConverter
{
    /**
     * Read number of pages via pdfinfo.
     *
     * @return int  page count; 0 = read failed
     */
    public static function pageCount(string $pdfPath): int
    {
        $pdfinfo = (string) config('ai.pdf.pdfinfo', '');
        if ($pdfinfo === '' || ! file_exists($pdfinfo)) {
            return 0;
        }

        $cmd = '"' . $pdfinfo . '" "' . $pdfPath . '" 2>&1';
        $output = [];
        $code = 0;
        exec($cmd, $output, $code);
        if ($code !== 0) {
            return 0;
        }

        $text = implode("\n", $output);
        if (preg_match('/Pages:\s+(\d+)/', $text, $m)) {
            return (int) $m[1];
        }
        return 0;
    }

    /**
     * Convert page 1 of the PDF to a JPEG base64 (downscaled).
     *
     * @return array{data:string, mime:string, page_count:int}
     * @throws \RuntimeException  When pdftoppm missing or conversion fails.
     */
    public static function toJpegBase64(string $pdfPath, int $dpi = 200, int $maxEdge = 1600, int $quality = 75): array
    {
        $pdftoppm = (string) config('ai.pdf.pdftoppm', '');
        if ($pdftoppm === '' || ! file_exists($pdftoppm)) {
            throw new \RuntimeException("pdftoppm not found: {$pdftoppm}");
        }
        if (! file_exists($pdfPath)) {
            throw new \RuntimeException("pdf not readable: {$pdfPath}");
        }

        // 页数（记录但不影响 max_pages 处理——固定只转第一页）
        $pageCount = self::pageCount($pdfPath);

        // 临时文件前缀——放到 storage_path('app/tmp/')，finally 必删
        $tmpDir = storage_path('app/tmp');
        if (! is_dir($tmpDir)) {
            @mkdir($tmpDir, 0755, true);
        }
        $prefix = $tmpDir . DIRECTORY_SEPARATOR . 'pdf_' . uniqid('', true);
        $jpegPath = $prefix . '-1.jpg';

        try {
            $cmd = '"' . $pdftoppm . '" -f 1 -l 1 -r ' . $dpi . ' -jpeg -jpegopt quality=85 "' . $pdfPath . '" "' . $prefix . '" 2>&1';
            $output = [];
            $code = 0;
            exec($cmd, $output, $code);
            if ($code !== 0 || ! file_exists($jpegPath)) {
                $err = mb_substr(implode("\n", $output), 0, 200);
                throw new \RuntimeException("pdftoppm failed (exit={$code}): {$err}");
            }

            // 复用 ImageCompressor 做下采样 + 白底填充
            $compressed = ImageCompressor::toJpegBase64($jpegPath, $maxEdge, $quality);

            return [
                'data'      => $compressed['data'],
                'mime'      => 'image/jpeg',
                'page_count' => $pageCount,
            ];
        } finally {
            // 删除临时 jpg（pdftoppm 生成的）
            if (file_exists($jpegPath)) {
                @unlink($jpegPath);
            }
            // 可能还生成了 .ppm（如果 pdftoppm 不支持 jpeg）——扫掉残留
            foreach (glob($prefix . '*') as $f) {
                @unlink($f);
            }
        }
    }
}
