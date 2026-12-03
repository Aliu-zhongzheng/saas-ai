<?php

namespace App\Services\Actions\Kb;

use Illuminate\Http\UploadedFile;
use Symfony\Component\HttpKernel\Exception\HttpException;
use App\Support\ErrorCode;

/**
 * ExtractKbTextAction — turn an uploaded knowledge-base file into plain UTF-8 text.
 *
 * Supported: .txt / .md (plain text), .docx (zip + word/document.xml), .pdf (text layer only).
 * Explicitly NOT supported: scanned / image-only PDFs — this batch does not call any OCR.
 * 明确不做 OCR：扫描件抽不出字就报错并告诉用户怎么办，绝不把垃圾文本塞进知识库。
 *
 * Why no PHPWord: docx is a zip with one XML part we care about; reading it directly
 * keeps the dependency surface small (no new package), and we only need paragraphs.
 *
 * Known gaps:
 * (a) docx extraction only picks <w:t> inside <w:p> body paragraphs — headers, footers, footnotes,
 *     text boxes, and table cell structure are silently dropped. If a customer relies on those
 *     blocks for content they should re-paste into a plain paragraph.
 * (b) "encrypted PDF that needs an open password" vs "PDF with only permission protection
 *     (no open password)" — the poppler vs pdfparser fallback path for these two cases has
 *     only been manually verified. Synthetic PDFs built for tests do not contain encryption
 *     dictionaries, so no automation covers this branch.
 */
final class ExtractKbTextAction
{
    /** Extensions accepted by the KB upload endpoint. */
    public const SUPPORTED_EXT = ['txt', 'md', 'docx', 'pdf'];

    /**
     * @throws HttpException  400 for unsupported type / unreadable container / empty text layer
     */
    public function execute(UploadedFile $file, string $ext): string
    {
        $text = match ($ext) {
            'txt', 'md' => $this->readPlainText($file),
            'docx'      => $this->readDocx($file),
            'pdf'       => $this->readPdf($file),
            default     => throw new HttpException(
                400,
                "Unsupported file type .{$ext}. Only .txt / .md / .docx / .pdf allowed.",
                null,
                [],
                ErrorCode::KB_FILE_TYPE_UNSUPPORTED,
            ),
        };

        $text = trim($text);

        // Empty text layer = scanned PDF / image-only docx. Tell the user what to do instead of
        // silently storing nothing (and instead of promising OCR we do not have).
        if (mb_strlen($text, 'UTF-8') < 30) {
            throw new HttpException(
                400,
                '未从文件里提取到可读文本（不足 30 字）。若是扫描件或图片型 PDF，请提供可复制的文本、Word 原件，或另存为 .txt 后上传。',
                null,
                [],
                ErrorCode::KB_CONTENT_EMPTY,
            );
        }

        return $text;
    }

    /**
     * Plain text with a best-effort encoding fix (GBK / GB18030 exports are common in CN offices).
     */
    private function readPlainText(UploadedFile $file): string
    {
        $raw = (string) file_get_contents($file->getRealPath());
        if (! mb_check_encoding($raw, 'UTF-8')) {
            // 国内办公环境导出的 txt 多为 GBK/GB18030；先只在非 UTF-8 候选里探测，
            // 避免 mb_detect_encoding 把「本身不是 UTF-8」的文件误判成 UTF-8 后原样放行。
            $encoding = mb_detect_encoding($raw, ['GB18030', 'GBK', 'BIG5', 'ISO-8859-1'], true);
            $raw = mb_convert_encoding($raw, 'UTF-8', $encoding ?: 'GB18030');
        }

        return $raw;
    }

    /**
     * docx = zip; the body text lives in word/document.xml as <w:t> runs inside <w:p> paragraphs.
     */
    private function readDocx(UploadedFile $file): string
    {
        $zip = new \ZipArchive();
        $code = $zip->open($file->getRealPath());

        if ($code !== true) {
            throw new HttpException(
                400,
                '文件不是有效的 .docx（无法作为压缩包打开），请确认扩展名与真实格式一致。',
                null,
                [],
                ErrorCode::KB_FILE_UNREADABLE,
            );
        }

        try {
            $xml = $zip->getFromName('word/document.xml');
        } finally {
            $zip->close();
        }

        if ($xml === false || $xml === '') {
            throw new HttpException(
                400,
                '文件不是有效的 .docx（缺少 word/document.xml）。.doc 老格式请先另存为 .docx。',
                null,
                [],
                ErrorCode::KB_FILE_UNREADABLE,
            );
        }

        // Paragraph / line-break / tab → real whitespace before stripping the remaining tags.
        $xml = str_replace(
            ['</w:p>', '<w:br/>', '<w:br />', '<w:tab/>', '<w:tab />'],
            ["\n", "\n", "\n", "\t", "\t"],
            $xml,
        );

        $text = strip_tags($xml);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_XML1, 'UTF-8');
        // Collapse >2 blank lines so the chunker sees sane paragraphs.
        $text = preg_replace("/\n{3,}/u", "\n\n", $text) ?? $text;

        return $text;
    }

    /**
     * PDF text layer.
     *
     * 首选 poppler 的 pdftotext：它能读「只设了权限保护、没有打开密码」的 PDF，
     * 这类文件在国内的银行流水、政策附件、合同附件里非常常见。
     * smalot/pdfparser 只要碰到加密字典就抛 "Secured pdf file are currently not supported"，
     * 因此仅作为 pdftotext 不可用时的兜底。
     */
    private function readPdf(UploadedFile $file): string
    {
        $source = $file->getRealPath();
        $binary = (string) config('ai.pdf.pdftotext', '');

        if ($binary !== '' && file_exists($binary)) {
            $tmpDir = storage_path('app/tmp');
            if (! is_dir($tmpDir)) {
                @mkdir($tmpDir, 0755, true);
            }
            $out = $tmpDir . DIRECTORY_SEPARATOR . 'kbtxt_' . uniqid('', true) . '.txt';

            // Shell hardening: none of $binary / $source / $out may contain double quotes.
            // $source comes from PHP's tempnam() so safe-by-default; $binary comes from config/env.
            // We strip stray " defensively before wrapping each value with quotes in the command.
            $binary = str_replace('"', '', $binary);
            $source = str_replace('"', '', $source);
            $out    = str_replace('"', '', $out);

            try {
                // Windows：路径一律用双引号包裹，禁止 escapeshellarg（中文路径会被转乱）。
                $cmd = '"' . $binary . '" -enc UTF-8 "' . $source . '" "' . $out . '" 2>&1';
                $lines = [];
                $code = 0;
                exec($cmd, $lines, $code);

                if ($code === 0 && is_file($out)) {
                    $text = (string) file_get_contents($out);
                    if (trim($text) !== '') {
                        return $this->normalizePdfText($text);
                    }

                    // 命令成功但一个字都没有 = 扫描件（图片型 PDF），交给上层报错。
                    return '';
                }

                $err = strtolower(implode("\n", $lines));
                if (str_contains($err, 'password') || str_contains($err, 'encrypted')) {
                    throw new HttpException(
                        400,
                        'PDF 已加密（需要打开密码），系统读不到里面的文字。请先解除密码、另存一份，或导出为 .txt 后上传。',
                        null,
                        [],
                        ErrorCode::KB_FILE_UNREADABLE,
                    );
                }
                // 其它失败：继续尝试 pdfparser 兜底，最后仍失败由下方统一报错。
            } finally {
                if (is_file($out)) {
                    @unlink($out);
                }
            }
        }

        try {
            $parser = new \Smalot\PdfParser\Parser();
            $pdf = $parser->parseFile($source);
            $text = (string) $pdf->getText();
        } catch (\Throwable $e) {
            $reason = strtolower($e->getMessage());
            $message = str_contains($reason, 'secured') || str_contains($reason, 'encrypt')
                ? 'PDF 已加密或设置了打开保护，系统读不到里面的文字。请先解除保护、另存一份，或导出为 .txt 后上传。'
                : 'PDF 无法解析（文件可能损坏或格式特殊），请用阅读器另存为 .txt 后上传。';

            throw new HttpException(400, $message, null, [], ErrorCode::KB_FILE_UNREADABLE);
        }

        return $this->normalizePdfText($text);
    }

    /**
     * pdftotext / pdfparser 的输出都带多余空白，统一成适合切片的样子。
     */
    private function normalizePdfText(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = preg_replace('/[ \t]{2,}/u', ' ', $text) ?? $text;
        $text = preg_replace("/\n{3,}/u", "\n\n", $text) ?? $text;

        return $text;
    }
}
