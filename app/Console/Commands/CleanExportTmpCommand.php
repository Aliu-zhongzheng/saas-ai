<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

/**
 * Clean stale export xlsx files from the export tmp directory.
 * Only removes files that both:
 *   - start with `documents-export-` prefix
 *   - end with `.xlsx` extension
 * Other files under the tmp directory (including vendor scratch, manual uploads, etc.) are left untouched.
 *
 * Usage: php artisan export:clean --hours=1   (default: 1)
 */
final class CleanExportTmpCommand extends Command
{
    protected $signature = 'export:clean {--hours=1 : Only files older than N hours are removed. 0 means all matching files.}';

    protected $description = 'Remove stale documents-export-*.xlsx from the export tmp dir.';

    public function handle(): int
    {
        $tmpDir = config('export.tmp_dir');
        if (! is_dir($tmpDir)) {
            $this->info("export tmp dir does not exist: {$tmpDir}");
            return self::SUCCESS;
        }

        $hours = max(0, (int) $this->option('hours'));
        $cutoff = now()->subHours($hours)->timestamp;
        $removed = 0;
        $skipped = 0;

        // enumerate top-level files only — skip subdirs (e.g. degrade-*/ scratch images)
        // Use FilesystemIterator not glob: glob on Windows misbehaves with path separators.
        $it = new \FilesystemIterator($tmpDir, \FilesystemIterator::SKIP_DOTS);

        foreach ($it as $file) {
            if (! $file->isFile()) { continue; }

            $base = basename($file->getPathname());

            // Strict filter — only touch files we own
            if (! str_starts_with($base, 'documents-export-') || ! str_ends_with(strtolower($base), '.xlsx')) {
                $skipped++;
                continue;
            }

            // hours=0 → remove all matching; otherwise mtime must be older than cutoff
            if ($hours > 0) {
                $mtime = @filemtime($file->getPathname());
                if ($mtime === false || $mtime >= $cutoff) {
                    $skipped++;
                    continue;
                }
            }

            // Strategy A: native PHP unlink with retry
            $unlinked = false;
            for ($attempt = 0; $attempt < 3 && ! $unlinked; $attempt++) {
                if (function_exists('gc_collect_cycles')) { @gc_collect_cycles(); }
                $unlinked = @unlink($file->getPathname());
                if (! $unlinked) { usleep(100000); } // 100ms backoff
            }

            // Strategy B: PHP rename-to-trash-then-unlink (Windows tolerate rename even when locked)
            if (! $unlinked) {
                $trashDir = sys_get_temp_dir();
                $trashPath = rtrim($trashDir, '/\\') . DIRECTORY_SEPARATOR . '_export_trash_' . bin2hex(random_bytes(6));
                if (@rename($file->getPathname(), $trashPath)) {
                    @unlink($trashPath); // best-effort; will eventually be cleaned by OS
                    $unlinked = true;
                }
            }

            // Strategy C: PowerShell Remove-Item on Windows (with .NET fallback)
            if (! $unlinked && DIRECTORY_SEPARATOR === '\\') {
                $normalized = str_replace('/', '\\', $file->getPathname());
                $psCmd = "Remove-Item -LiteralPath '{$normalized}' -Force -ErrorAction SilentlyContinue";
                exec('powershell -NoProfile -NonInteractive -Command ' . escapeshellarg($psCmd . ' 2>&1'), $psOut, $psExit);
                clearstatcache(true, $file->getPathname());
                if (! file_exists($file->getPathname())) { $unlinked = true; }
            }

            if ($unlinked) {
                $removed++;
            } else {
                $this->warn("failed to unlink after all strategies: {$file->getPathname()}");
                $skipped++;
            }
        }

        $this->info("cleaned {$removed} file(s), skipped {$skipped}. hours={$hours}");

        return self::SUCCESS;
    }
}
