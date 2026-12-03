<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Batch 40 — 用量事实表新增缓存命中/未命中/推理 token 三列。
     *
     * 背景：DeepSeek Provider 返回 usage.prompt_cache_hit_tokens / prompt_cache_miss_tokens /
     *       completion_tokens_details.reasoning_tokens；原 usage_records 只有 input/output 总量，
     *       导致缓存命中部分被迫按全价计费，与官方账单系统性偏差。
     *
     * 新增三列：
     *   input_cache_hit_tokens  — 缓存命中的 prompt tokens（官方价约为未命中的 1/50）
     *   input_cache_miss_tokens — 缓存未命中的 prompt tokens（全价）
     *   reasoning_tokens        — 推理阶段 tokens（deepseek-flash 的 completion 包含 reasoning）
     *
     * 语义保持：input_tokens 列继续 = prompt_tokens 总量（= hit + miss），不重命名、不改变。
     *
     * 默认值 0、NOT NULL：历史记录回填自动为 0，兼容既有聚合层（summary/trend/tasks 未引用这三列）。
     */
    public function up(): void
    {
        Schema::table('usage_records', function (Blueprint $table) {
            $table->unsignedInteger('input_cache_hit_tokens')
                ->default(0)
                ->after('output_tokens')
                ->comment('Prompt 缓存命中 token 数；对账：与 cache miss 合计 = input_tokens');
            $table->unsignedInteger('input_cache_miss_tokens')
                ->default(0)
                ->after('input_cache_hit_tokens')
                ->comment('Prompt 缓存未命中 token 数；对账：全价计费部分');
            $table->unsignedInteger('reasoning_tokens')
                ->default(0)
                ->after('input_cache_miss_tokens')
                ->comment('推理阶段 token 数；仅推理模型（deepseek-flash 等）有值');
        });
    }

    public function down(): void
    {
        Schema::table('usage_records', function (Blueprint $table) {
            $table->dropColumn([
                'input_cache_hit_tokens',
                'input_cache_miss_tokens',
                'reasoning_tokens',
            ]);
        });
    }
};
