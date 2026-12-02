<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Reap stale RUNNING AI tasks whose worker died.
// 僵尸任务回收：worker 死掉但 status 仍 RUNNING 的任务，每分钟扫一次。
Schedule::command('ai:tasks:reap')
    ->everyMinute()
    ->withoutOverlapping();

// 清理导出临时文件（超过 1 小时的 documents-export-*.xlsx）。
Schedule::command('export:clean --hours=1')
    ->everyTenMinutes()
    ->withoutOverlapping();
