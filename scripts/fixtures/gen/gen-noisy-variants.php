<?php
/**
 * Single-factor degradation generator.
 *
 * The composite samples in samples/noisy/ mix every degradation at once, which
 * tells us "it broke" but not "what broke it". This script derives one variant
 * per dimension from the clean 200dpi render so the OCR harness can be run
 * with --preset=<dimension> and the failure source isolated.
 *
 * Presets produced (all written to samples/noisy/{base}-{preset}.png):
 *   stamp   red company seal over the amount / tax-rate columns
 *   rotate  2.5 degree tilt on a white canvas
 *
 * Usage: php scripts/fixtures/gen/gen-noisy-variants.php [--only=inv-04] [--preset=stamp]
 */

$SAMPLES = dirname(__DIR__) . '/samples';
$OUT     = $SAMPLES . '/noisy';

$opt = [];
foreach ($argv as $a) {
    if (preg_match('/^--([a-z]+)=(.*)$/', $a, $m)) {
        $opt[$m[1]] = $m[2];
    }
}
$only   = $opt['only'] ?? null;
$preset = $opt['preset'] ?? null;

$bases = [
    'inv-01-general-13pct',
    'inv-02-service-6pct',
    'inv-03-small-1pct',
    'inv-04-multi-mixed',
    'inv-05-zero-discount',
];

const FONT_CN = 'C:/Windows/Fonts/simhei.ttf';

/**
 * Draw a translucent red seal centred on ($cx, $cy) scaled to $w.
 * Real invoices stamp the seal over the totals area, which is exactly where
 * OCR needs the amount and tax columns to be legible.
 */
function drawStamp($dst, int $w, int $h): void
{
    $d = (int) round($w * 0.30);
    $layer = imagecreatetruecolor($d, $d);
    imagealphablending($layer, false);
    imagesavealpha($layer, true);
    imagefill($layer, 0, 0, imagecolorallocatealpha($layer, 0, 0, 0, 127));
    imagealphablending($layer, true);

    // same red at ~28% opacity: a real seal is ink over print, not a solid block
    $red = imagecolorallocatealpha($layer, 198, 24, 35, 92);
    $c   = intdiv($d, 2);
    $R   = (int) ($d / 2) - 8;

    imagesetthickness($layer, 4);
    imageellipse($layer, $c, $c, $R * 2, $R * 2, $red);
    imageellipse($layer, $c, $c, (int) ($R * 1.84), (int) ($R * 1.84), $red);

    // five-point star in the middle
    $pts = [];
    for ($i = 0; $i < 10; $i++) {
        $ang = -M_PI / 2 + $i * (M_PI / 5);
        $r   = ($i % 2 === 0) ? $R * 0.28 : $R * 0.11;
        $pts[] = (int) round($c + $r * cos($ang));
        $pts[] = (int) round($c + $r * sin($ang));
    }
    imagefilledpolygon($layer, $pts, $red);

    // company name + "发票专用章", stacked inside the ring
    $lines = [
        ['四川恒信电子有限公司', (int) round($d * 0.062)],
        ['发票专用章', (int) round($d * 0.078)],
    ];
    $y = $c - (int) round($d * 0.10);
    foreach ($lines as [$txt, $fs]) {
        $bb = imagettfbbox($fs, 0, FONT_CN, $txt);
        $tw = $bb[2] - $bb[0];
        $th = $bb[1] - $bb[7];
        imagettftext($layer, $fs, 0, $c - (int) ($tw / 2), $y + $th, $red, FONT_CN, $txt);
        $y += (int) round($d * 0.155);
    }

    // centre the seal over the amount column and the totals row
    $cx = (int) round($w * 0.700);
    $cy = (int) round($h * 0.345);
    imagecopy($dst, $layer, $cx - intdiv($d, 2), $cy - intdiv($d, 2), 0, 0, $d, $d);
    imagedestroy($layer);
}

/** Tilt by 2.5 degrees on white, then crop back to the original frame. */
function drawRotate($src, int $w, int $h)
{
    $white = imagecreatetruecolor($w, $h);
    imagefill($white, 0, 0, imagecolorallocate($white, 255, 255, 255));
    $rot = imagerotate($src, 2.5, imagecolorallocate($src, 255, 255, 255));
    $rw  = imagesx($rot);
    $rh  = imagesy($rot);
    imagecopy($white, $rot, 0, 0, (int) (($rw - $w) / 2), (int) (($rh - $h) / 2), $w, $h);
    imagedestroy($rot);
    return $white;
}

@mkdir($OUT, 0777, true);

foreach ($bases as $base) {
    if ($only && strpos($base, $only) === false) {
        continue;
    }
    $clean = $SAMPLES . '/' . $base . '-200-1.png';
    if (! is_file($clean)) {
        echo "  MISSING clean render: {$clean}\n";
        continue;
    }
    $src = imagecreatefrompng($clean);
    $w   = imagesx($src);
    $h   = imagesy($src);

    if ($preset === null || $preset === 'stamp') {
        $im = imagecreatefrompng($clean);
        drawStamp($im, $w, $h);
        $out = $OUT . '/' . $base . '-stamp.png';
        imagepng($im, $out, 6);
        imagedestroy($im);
        printf("  %-44s %6d bytes\n", basename($out), filesize($out));
    }

    if ($preset === null || $preset === 'rotate') {
        $im  = drawRotate($src, $w, $h);
        $out = $OUT . '/' . $base . '-rotate.png';
        imagepng($im, $out, 6);
        imagedestroy($im);
        printf("  %-44s %6d bytes\n", basename($out), filesize($out));
    }

    imagedestroy($src);
}

echo "done\n";
