<?php

namespace App\Support;

/**
 * Image compressor for vision-capable AI providers.
 * 图片压缩器：下采样 + JPEG 编码，返回原始 base64（不带 data-url 前缀）。
 *
 * 绝不写回原图、绝不返回 data-url 前缀（前缀由各 Provider 自己拼）。
 * 白底填充必须做——PNG alpha 在 JPEG 中会变黑。
 * 只缩放不剪裁不增强。
 */
final class ImageCompressor
{
    /**
     * Downscale to max edge, encode JPEG, return raw base64 + mime.
     *
     * @return array{data:string, mime:string}
     * @throws \RuntimeException  When file unreadable or GD decode fails.
     */
    public static function toJpegBase64(string $absolutePath, int $maxEdge, int $quality = 75): array
    {
        if (! is_file($absolutePath) || ! is_readable($absolutePath)) {
            throw new \RuntimeException("image not readable: {$absolutePath}");
        }

        $src = @imagecreatefromstring(file_get_contents($absolutePath));
        if ($src === false) {
            throw new \RuntimeException('GD cannot decode image');
        }

        // EXIF orientation: photos from phones are often rotated.
        if (function_exists('exif_read_data')) {
            $orientation = (int) (@exif_read_data($absolutePath)['Orientation'] ?? 1);
            $src = self::applyOrientation($src, $orientation);
        }

        [$w, $h] = [imagesx($src), imagesy($src)];
        $scale = min(1.0, $maxEdge / max($w, $h));

        // Never upscale — a 600px thumbnail does not become clearer at 1600px.
        $nw = max(1, (int) round($w * $scale));
        $nh = max(1, (int) round($h * $scale));

        $dst = imagecreatetruecolor($nw, $nh);
        // White fill is mandatory: PNG alpha would turn black in JPEG.
        imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);

        ob_start();
        imagejpeg($dst, null, $quality);
        $jpeg = ob_get_clean();
        imagedestroy($src);
        imagedestroy($dst);

        if (! is_string($jpeg) || $jpeg === '') {
            throw new \RuntimeException('JPEG encode failed');
        }

        return ['data' => base64_encode($jpeg), 'mime' => 'image/jpeg'];
    }

    /**
     * Apply EXIF orientation tag to the image resource.
     * 3 → rotate 180, 6 → rotate 90 CW, 8 → rotate 270 CW (90 CCW).
     */
    private static function applyOrientation($img, int $o)
    {
        return match ($o) {
            3 => imagerotate($img, 180, 0),
            6 => imagerotate($img, -90, 0), // -90 = 270 CW
            8 => imagerotate($img, 90, 0),
            default => $img,
        };
    }
}
