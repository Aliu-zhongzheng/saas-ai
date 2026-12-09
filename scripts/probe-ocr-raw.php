<?php
/**
 * Raw-response probe for the OCR path.
 *
 * The orchestration layer collapses every unparseable answer into
 * "model returned no usable fields" and drops the provider's own signal
 * (finish_reason, usage, raw text). This probe replays one image through the
 * exact same preprocessing (ImageCompressor 1600px / q75) and prints what the
 * model actually said, so a failure can be attributed instead of guessed.
 *
 * Usage: php scripts/probe-ocr-raw.php <image-path> [max_tokens]
 */

require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
require __DIR__ . '/guard.php';

// 真实模型调用会产生费用；无 --confirm 直接拒绝执行。
if (! in_array('--confirm', $argv ?? [], true)) {
    fwrite(STDERR, "This script makes real AI calls and incurs cost.\n");
    fwrite(STDERR, "Re-run with --confirm to proceed: php scripts/" . basename(__FILE__) . " --confirm\n");
    exit(1);
}

use App\Support\ImageCompressor;
use Illuminate\Support\Facades\Http;

$path = $argv[1] ?? '';
if ($path === '' || ! is_file($path)) {
    fwrite(STDERR, "usage: php scripts/probe-ocr-raw.php <image-path>\n");
    exit(1);
}

$cfg    = (array) config('ai.providers.deepseek');
$prompt = (string) config('ai.prompts.ocr_extract.template');
$key    = (string) env('DEEPSEEK_API_KEY');
if ($key === '') {
    fwrite(STDERR, "FATAL: DEEPSEEK_API_KEY missing\n");
    exit(1);
}

$img = ImageCompressor::toJpegBase64($path, 1600, 75);
printf("input: %s  (jpeg %d bytes after 1600px/q75)\n\n", basename($path), strlen($img['data']));

$payload = [
    'model'    => 'deepseek-flash',
    'messages' => [[
        'role'    => 'user',
        'content' => [
            ['type' => 'image_url', 'image_url' => ['url' => "data:{$img['mime']};base64,{$img['data']}"]],
            ['type' => 'text', 'text' => $prompt],
        ],
    ]],
    'temperature'     => 0,
    'stream'          => false,
    'response_format' => ['type' => 'json_object'],
    'max_tokens'      => (int) ($argv[2] ?? ($cfg['max_tokens'] ?? 2048)),
];

$r = Http::withToken($key)->timeout(120)
    ->post(rtrim((string) $cfg['base_url'], '/') . '/chat/completions', $payload);

echo 'HTTP ', $r->status(), "\n";
$b = $r->json() ?? [];

echo 'finish_reason = ', $b['choices'][0]['finish_reason'] ?? '(none)', "\n";
echo 'usage         = ', json_encode($b['usage'] ?? null), "\n";

$c = (string) ($b['choices'][0]['message']['content'] ?? '');
echo 'content_len   = ', strlen($c), "\n";
echo "content:\n", $c, "\n";
