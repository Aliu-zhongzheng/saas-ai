# 单据导出 — 临时文件清理机制

**版本**：2026-12-01 v2

---

## 产物位置

导出文件写入 `storage/app/tmp/documents-export-*.xlsx`。

`config/export.php`：

```php
return [
    'max_rows'    => 50000,   // 单次导出上限
    'chunk_size'  => 100,     // chunk 写盘批次大小
    'max_selection' => 5000,
    'tmp_dir'     => storage_path('app/tmp'),
];
```

文件命名由 `BuildDocumentExportAction` 生成，格式：`documents-export-{timestamp}-{random}.xlsx`。

---

## 三层清理策略

| 层级 | 触发方 | 机制 | 可靠度 |
|------|--------|------|--------|
| 1. 响应层 | Controller | `response()->download($path)->deleteFileAfterSend(true)` — HTTP 响应发送后 Laravel 自动 unlink | 正常 HTTP 请求 **能删除**；CLI `dispatch()` **不触发** |
| 2. Artisan 命令 | `CleanExportTmpCommand` | `php artisan export:clean --hours=1` — 枚举顶层 FilesystemIterator，3 层 fallback unlink（PHP retry → rename-to-trash → PowerShell Remove-Item） | **兜底**，每 10 分钟扫一遍 |
| 3. 定时调度 | Laravel Scheduler | `routes/console.php::Schedule::command('export:clean --hours=1')->everyTenMinutes()` | 依赖 scheduler 真实运行 |

**命令输出**：`cleaned N file(s), skipped M. hours=H` — N=成功删除数，M=跳过（未过 hours 阈值或 3 层策略都删不动）。

**枚举范围**：顶层 `FilesystemIterator`（不递归），仅匹配 `documents-export-` 前缀 + `.xlsx` 后缀；`degrade-*/` 等子目录不受影响。

---

## 空结果导出（0 行命中）

### 行为语义

filter 模式命中 0 行时，**返回 HTTP 200 + 仅含表头的合法 xlsx**。这是正常业务路径，不是错误。

**为什么不是错误？**

- filter 模式按条件查询；用户选了一个不存在的 period 或 client_id → 0 行是合法结果
- 前端拿到 200 可以提示「导出成功，共 0 条」而不是弹红色错误
- selection 模式命中数 < 传入数才返回 400 + 60002（这是用户选了不存在/无权限单据的语义）

### 实现契约（BuildDocumentExportAction）

```
$writeFailed = false;    // 写入抛异常才置 true
try {
    openToFile()
    write header row      ← 0 行时也会写这个
    writeFilterMode() / writeSelectionMode()   ← 返回 0 不抛异常
} catch (\Throwable) {
    $writeFailed = true;
    throw $e;
} finally {
    close writer
    // 关键：只在写入阶段抛异常时清理半成品
    if ($writeFailed && is_file($path)) { @unlink($path); }
    // 合法 0 行 = 只有表头的 xlsx，必须保留，交给 controller 下载
}
```

**区别**：

| 场景 | rowsWritten | writeFailed | 文件 | 最终 |
|------|------------|-------------|------|------|
| filter 命中 0 行 | 0 | false | 表头合法 xlsx | **保留** → HTTP 200 + 下载 |
| 写入过程中 DB 断连 / chunk 抛异常 | 未赋值 | true | 半成品或损坏 xlsx | **清理** → 异常向上抛 |
| Writer::close() 自身抛异常 | 0 | true | 可能有效也可能损坏 | **清理** |

### 历史坑（Batch 08 修复）

**v1 Bug**：`finally` 里 `if ($rowsWritten === 0 && is_file($path)) { @unlink($path); }` 把合法 0 行的表头文件也删了 → controller 随后 `response()->download($path)` 找不到文件 → HTTP 500 + 90001。

**修法**：引入 `$writeFailed` 标记，清理条件改为 `if ($writeFailed && is_file($path))`，删掉 `$rowsWritten === 0` 判断。

**测试覆盖**：`scripts/test-export-01.php` 断言 [17b]，`scripts/test-member-isolation-01.php` 断言 B14。

---

## 【风险】Windows 下 ZipArchive 句柄锁导致静默残留

### 现象（已实测，Windows）

同一 PHP 进程内，XlsxReader::open() 或 XlsxWriter::openToFile() 触发 `ZipArchive::open()`，Windows 上 `ZipArchive::close()` **不立即释放 OS 文件句柄**。进程内 `unlink($path)` 返回 false 且 errno=13（permission denied），**无任何 warning/error**，调用方只能静默忽略。

实测数据：

| 场景 | 能否 PHP unlink |
|------|----------------|
| Writer::close() + Reader 未打开 | ✅ 立即删 |
| Writer::close() + 下一个 Reader::open() → close() | ✅ 顺带释放前一个 Writer 的句柄 |
| Writer::close() + 没有任何 Reader 碰过该文件 | ❌ ZipArchive 对象可能被 GC 但 OS 句柄仍被占用 |
| Reader::close() + unset($reader) + gc_collect_cycles() + fopen/fclose + clearstatcache() | ❌ Windows 仍可能持有句柄 |
| **独立 PHP 子进程 exit 后**，父进程 PHP unlink | ✅ 进程退出 → 句柄随进程销毁 |
| **独立 PowerShell .NET** `[System.IO.File]::Delete($path)` | ✅ 跨进程，不受 PHP ZipArchive 锁约束 |

### 已在测试脚本里验证的修复手段

断言 17（金额 0 读回）用 **独立 PHP 子进程** 跑 OpenSpout Reader，读完 exit 后父进程立即 PHP unlink — 成功，无需反射置 null 或 gc_collect_cycles 循环。

断言 18（export:clean 验证）用 **独立 PHP 子进程** 跑 OpenSpout Writer 生成待删文件，子进程 exit 后 artisan export:clean 在另一个独立 PHP 进程里执行删除 — 父进程零句柄，命令能删干净。

### CleanExportTmpCommand 的 3 层策略就是为应对此风险

```
Strategy A: PHP unlink × 3 retry + gc + 100ms backoff
Strategy B: rename-to-trash-then-unlink (rename 在 Windows 上即使文件被锁也能成功)
Strategy C: PowerShell Remove-Item -LiteralPath -Force（跨进程 .NET 调用）
```

---

## 部署要求（重要）

### 1. Scheduler 必须真实运行

```bash
# Windows 本地开发：后台常驻（不要用 php artisan serve）
php artisan schedule:work

# Linux 服务器：systemd/crontab
* * * * * cd /var/www/html && php artisan schedule:run >> /dev/null 2>&1
```

**不运行 scheduler 的后果**：export:clean 永不执行，tmp 目录只增不减，磁盘满。

### 2. hours 阈值含义

| hours | 行为 | 适用场景 |
|-------|------|---------|
| `--hours=1`（默认 + 调度配置） | 只删 mtime 早于 1 小时前的文件 | 生产调度：正常 deleteFileAfterSend 应该秒删，兜底只删真正残留的 |
| `--hours=0` | 删全部匹配文件 | 断言 18 自测试；**生产手动运行前务必确认**，会删还在下载中的文件 |

### 3. 生产手动清理

```bash
# 安全：只删 1 小时前的残留
php artisan export:clean --hours=1

# 谨慎：删全部（所有 documents-export-*.xlsx）
php artisan export:clean --hours=0
```

---

## 断言 18 自测覆盖

测试脚本 `scripts/test-export-01.php` 断言 18 的设计：

```
1. step 0: unset 所有 Reader/Writer 变量 → gc → PHP unlink → PowerShell .NET Delete 兜底 → residual 必须 0
2. 独立 PHP 子进程生成 3 个合法 xlsx (OpenSpout Writer) → 子进程 exit = 句柄彻底释放
3. artisan export:clean --hours=0（另一个独立 PHP 进程）
4. 严格断言：before=3 AND cleaned=3 AND after=0 — 任一 ❌ 即整体 FAIL
```

关键：**三个数字必须同时满足**，before 和 after 来自 FilesystemIterator 实际计数，cleaned 来自命令输出解析 `cleaned (\d+)`。

---

## 已知限制

| 项 | 状态 | 说明 |
|---|---|---|
| Linux 环境验证 | ❌ 未验证 | 所有 Windows ZipArchive 句柄锁的结论基于 Windows 实测。Linux 上 `ZipArchive::close()` 可能即时释放句柄，但**未在 Linux 上跑过**，不做「Linux 无此问题」的保证 |
| deleteFileAfterSend CLI 不触发 | ✅ 已明确 | Laravel 的 deleteFileAfterSend 只在真实 HTTP BinaryFileResponse 发送后触发。CLI dispatch() 不走 Response 链路 |
| tmp 目录本身不清理 | ❌ 不做 | 只清 `.xlsx`，`degrade-*/` 子目录、其他 `.png` 等永久保留 |
