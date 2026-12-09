<?php

namespace Tests\Feature;

use App\Services\Ai\Exceptions\AiProviderException;
use App\Services\Ai\Dto\AiRequest;
use App\Services\Ai\Providers\AliyunOcrProvider;
use App\Services\Orchestration\Ai\AiTaskService;
use App\Support\ErrorCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase as BaseTestCase;

/**
 * 通道路由（Channel Route）集成测试。
 * 验证 AiTaskService::create 根据通道 routes 配置正确解析 provider/model。
 *
 * 全部用 force_fake=true 跑，不产生真实 HTTP 调用，只测路由解析。
 *
 * 场景覆盖：
 *   1. domestic + ocr_extract     → provider=aliyun, model=qwen3.5-ocr（routes 命中）
 *   2. domestic + voucher_summary → provider=deepseek, model=deepseek-flash（回落 task_map）
 *   3. standard + ocr_extract     → provider=deepseek, model=deepseek-flash（无 routes，回落）
 *   4. routes 条目只给 provider 不给 model → 抛 AI_CONFIG_MISSING（硬约束）
 *   5. force_fake=true 完整链路：ai.models.aliyun.qwen3.5-ocr.pricing 被 computeCost 读到
 *      → cost_amount > 0（价格不为 0 证明配置生效）
 */
final class ChannelRouteTest extends BaseTestCase
{
    use RefreshDatabase;

    /** @var array<string, mixed> 备份原始 config——tearDown 恢复。 */
    private array $original = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->original = [
            'force_fake' => config('ai.force_fake'),
            'domestic_routes' => config('ai.channels.domestic.routes'),
        ];

        // 全程 force_fake=true —— 不产生真实 HTTP
        config()->set('ai.force_fake', true);
    }

    protected function tearDown(): void
    {
        config()->set('ai.force_fake', $this->original['force_fake']);
        config()->set('ai.channels.domestic.routes', $this->original['domestic_routes']);

        parent::tearDown();
    }

    // ────────────────────────────────────────────────────────────────
    //  Fixture / helper
    // ────────────────────────────────────────────────────────────────

    private function insertTenantWithChannel(string $channel): int
    {
        DB::table('tenants')->insert([
            'code'            => 'TROUTE-' . uniqid(),
            'name'            => 'Route Test Tenant',
            'contact_name'    => 'Tester',
            'contact_phone'   => '13800000000',
            'plan_started_at' => now()->toDateString(),
            'plan_expires_at' => now()->addYear()->toDateString(),
            'ai_channel'      => $channel,
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);

        return (int) DB::getPdo()->lastInsertId();
    }

    /**
     * 创建一个 AI 任务并落库（通过 AiTaskService::create）。
     *
     * @return array{task_id:int, provider:string, model:string}
     */
    private function createTask(int $tenantId, string $type): array
    {
        $service = $this->app->make(\App\Services\Orchestration\Ai\AiTaskService::class);
        $task = $service->create(
            tenantId: $tenantId,
            attrs: [
                'type'     => $type,
                'snapshot' => ['field' => 'test'],
            ],
            requestedBy: 1,
        );

        return [
            'task_id'  => (int) $task->id,
            'provider' => (string) $task->provider,
            'model'    => (string) $task->model,
        ];
    }

    // ────────────────────────────────────────────────────────────────
    //  Case 1: domestic + ocr_extract → routes 命中阿里云 OCR
    // ────────────────────────────────────────────────────────────────

    public function testDomesticOcrExtractRoutesToAliyun(): void
    {
        $tenantId = $this->insertTenantWithChannel('domestic');

        $result = $this->createTask($tenantId, 'ocr_extract');

        // 路由命中 → provider/model 都从 routes 取
        $this->assertSame('aliyun', $result['provider'], 'domestic.ocr_extract 应走 aliyun provider');
        $this->assertSame('qwen3.5-ocr', $result['model'], 'domestic.ocr_extract 应走 qwen3.5-ocr model');

        // 断言落到 ai_tasks 表里的实际值（不是只断方法返回值）
        $row = DB::table('ai_tasks')->where('id', $result['task_id'])->first();
        $this->assertNotNull($row, 'ai_tasks 必须落库');
        $this->assertSame('aliyun', (string) $row->provider);
        $this->assertSame('qwen3.5-ocr', (string) $row->model);
    }

    // ────────────────────────────────────────────────────────────────
    //  Case 2: domestic + voucher_summary → 回落 deepseek task_map
    // ────────────────────────────────────────────────────────────────

    public function testDomesticVoucherSummaryFallsBackToDeepseek(): void
    {
        $tenantId = $this->insertTenantWithChannel('domestic');

        $result = $this->createTask($tenantId, 'voucher_summary');

        // routes 未命中 → provider 回落 channel 默认值 deepseek，model 回落 task_map
        $this->assertSame('deepseek', $result['provider'], 'domestic.voucher_summary 应回落 deepseek');
        $this->assertSame('deepseek-flash', $result['model'], 'domestic.voucher_summary model 应回落 task_map');

        $row = DB::table('ai_tasks')->where('id', $result['task_id'])->first();
        $this->assertNotNull($row);
        $this->assertSame('deepseek', (string) $row->provider);
        $this->assertSame('deepseek-flash', (string) $row->model);
    }

    // ────────────────────────────────────────────────────────────────
    //  Case 3: standard + ocr_extract → 回落 deepseek（standard 无 routes）
    // ────────────────────────────────────────────────────────────────

    public function testStandardOcrExtractFallsBackToDeepseek(): void
    {
        $tenantId = $this->insertTenantWithChannel('standard');

        $result = $this->createTask($tenantId, 'ocr_extract');

        $this->assertSame('deepseek', $result['provider'], 'standard 通道无 routes，应回落 deepseek');
        $this->assertSame('deepseek-flash', $result['model'], 'standard.ocr_extract model 应回落 task_map');

        $row = DB::table('ai_tasks')->where('id', $result['task_id'])->first();
        $this->assertNotNull($row);
        $this->assertSame('deepseek', (string) $row->provider);
        $this->assertSame('deepseek-flash', (string) $row->model);
    }

    // ────────────────────────────────────────────────────────────────
    //  Case 4: routes 只给 provider 不给 model → 硬抛 AI_CONFIG_MISSING
    // ────────────────────────────────────────────────────────────────

    public function testPartialRouteEntryThrowsAiConfigMissing(): void
    {
        $tenantId = $this->insertTenantWithChannel('domestic');

        // 临时把 routes 改成残缺条目（只给 provider，不给 model）
        config()->set('ai.channels.domestic.routes', [
            'ocr_extract' => ['provider' => 'aliyun'], // 缺 model
        ]);

        $this->expectException(AiProviderException::class);
        $this->expectExceptionCode(ErrorCode::AI_CONFIG_MISSING);

        $this->createTask($tenantId, 'ocr_extract');
    }

    // ────────────────────────────────────────────────────────────────
    //  Case 5: force_fake=true 完整链路 —— pricing 被 computeCost 真正读到
    //  证明 ai.models.aliyun.qwen3.5-ocr.pricing 的 input/output 计价生效，
    //  金额不为 0（fake token × 单价 = 非零 cost）。
    // ────────────────────────────────────────────────────────────────

    public function testAliyunPricingConfigIsReadByComputeCost(): void
    {
        // 前置断言：pricing 配置本身存在且非 0
        // 注意：不能用 config('ai.models.aliyun.qwen3.5-ocr.pricing')——model 名里的 . 会被
        // Laravel dot notation 当成层级分隔符。先用 provider 顶层数组 + 字面量键访问。
        $aliyunModels = config('ai.models.aliyun', []);
        $qwenOcrCfg = is_array($aliyunModels) ? ($aliyunModels['qwen3.5-ocr'] ?? []) : [];
        $pricing = is_array($qwenOcrCfg) ? ($qwenOcrCfg['pricing'] ?? null) : null;
        $this->assertIsArray($pricing, 'ai.models.aliyun.qwen3.5-ocr.pricing 必须存在');
        $this->assertSame(0.5, (float) ($pricing['input'] ?? -1), 'aliyun input pricing 必须 = 0.5');
        $this->assertSame(2.0, (float) ($pricing['output'] ?? -1), 'aliyun output pricing 必须 = 2.0');

        $tenantId = $this->insertTenantWithChannel('domestic');

        // Step 1: create → provider/model 走 aliyun + qwen3.5-ocr（已被 Case 1 覆盖）
        $service = $this->app->make(\App\Services\Orchestration\Ai\AiTaskService::class);

        // 生成一张最小的真实 JPG（OCR 链路必须有可读文件）
        $fakeImgPath = sys_get_temp_dir() . '/channel-route-test-' . uniqid() . '.jpg';
        $img = imagecreatetruecolor(1, 1);
        $white = imagecolorallocate($img, 255, 255, 255);
        imagefill($img, 0, 0, $white);
        imagejpeg($img, $fakeImgPath, 75);
        imagedestroy($img);

        try {
            $task = $service->create(
                tenantId: $tenantId,
                attrs: [
                    'type'     => 'ocr_extract',
                    'snapshot' => [
                        'image_paths' => [$fakeImgPath],
                        'mime'        => 'image/jpeg',
                    ],
                ],
                requestedBy: 1,
            );

            $this->assertSame('aliyun', (string) $task->provider);
            $this->assertSame('qwen3.5-ocr', (string) $task->model);

            // Step 2: enqueue → 入队
            $service->enqueue($task);

            // Step 3: sync worker 跑一次
            $this->artisan('queue:work', [
                '--once'    => true,
                '--queue'   => 'ai',
                '--timeout' => 30,
            ]);

            // Step 4: 查 ai_tasks
            $freshTask = DB::table('ai_tasks')->where('id', $task->id)->first();
            $this->assertNotNull($freshTask);

            fwrite(STDERR, "\n[DEBUG] status={$freshTask->status}, err={$freshTask->error_code}/{$freshTask->error_message}, cost={$freshTask->cost_amount}, in={$freshTask->input_tokens}, out={$freshTask->output_tokens}\n");
        } finally {
            @unlink($fakeImgPath);
        }

        // FakeProvider 默认 input=100, output=50 tokens
        // aliyun pricing: input=0.5, output=2.0（元/百万 token）
        // 公式: (100*0.5 + 50*2.0) / 1_000_000 = 150 / 1_000_000 = 0.000150 → format 4 位 = '0.0002'
        // 理论上非零——如果为零说明 computeCost 没跑到或 pricing 仍是 0
        $this->assertNotSame('0.0000', (string) $freshTask->cost_amount, 'aliyun qwen3.5-ocr 的 cost_amount 必须不为 0，证明 pricing 被读到');
        $this->assertGreaterThan(0.0, (float) $freshTask->cost_amount, 'cost_amount 必须 > 0');

        // 打印原始 cost_amount 方便验收时核对
        fwrite(STDERR, "\n[ChannelRouteTest::testAliyunPricingConfigIsReadByComputeCost] cost_amount = " . $freshTask->cost_amount . "\n");
    }

    // ────────────────────────────────────────────────────────────────
    //  Case 6: AbstractAiProvider::effectiveCapabilities dot notation 修复
    //  model 级 capabilities 覆盖 provider 级，且 model 名含点也生效
    // ────────────────────────────────────────────────────────────────

    public function testEffectiveCapabilitiesReadsDotContainingModelId(): void
    {
        // 备份 + 临时改 provider 级 capabilities.max_images=4（制造和 model 级的差异用于断言覆盖）
        $origProviderMaxImages = config('ai.providers.aliyun.capabilities.max_images');
        config()->set('ai.providers.aliyun.capabilities.max_images', 4);
        // model 级保持默认 1（原配置 ai.models.aliyun.qwen3.5-ocr.capabilities.max_images=1）

        try {
            // 反射调 protected 方法 effectiveCapabilities
            $providerConfig = [
                'driver_class' => AliyunOcrProvider::class,
                '_provider'    => 'aliyun',
                'capabilities' => (array) config('ai.providers.aliyun.capabilities'),
            ];
            $provider = new AliyunOcrProvider($providerConfig);

            $request = new AiRequest(
                taskType: 'ocr_extract',
                model: 'qwen3.5-ocr',   // 关键：model 名含点，dot notation 会崩
                promptVersion: 'v1',
                prompt: 'test',
            );

            $ref = new \ReflectionMethod($provider, 'effectiveCapabilities');
            $ref->setAccessible(true);
            $caps = $ref->invoke($provider, $request);

            fwrite(STDERR, "\n[DEBUG] effectiveCapabilities = " . json_encode($caps, JSON_UNESCAPED_UNICODE) . "\n");

            // model 级 max_images=1 覆盖了 provider 级的 4
            $this->assertSame(1, (int) ($caps['max_images'] ?? 0),
                'model 级 max_images=1 应覆盖 provider 级的 4；若为 4 或 0 说明 model 级配置没被读到（dot notation 崩了）');
            $this->assertTrue((bool) ($caps['vision'] ?? false), 'vision 应为 true');
        } finally {
            // 恢复原 provider 级值
            config()->set('ai.providers.aliyun.capabilities.max_images', $origProviderMaxImages);
        }
    }

    // ────────────────────────────────────────────────────────────────
    //  Case 7: AiTaskService::taskCapabilities 同源 dot notation 修复
    //  反射调私有静态方法，不跑 runOcrExtract 全流程
    // ────────────────────────────────────────────────────────────────

    public function testTaskCapabilitiesReadsDotContainingModelId(): void
    {
        // 备份 + 临时改 provider 级 capabilities.max_images=4
        $origProviderMaxImages = config('ai.providers.aliyun.capabilities.max_images');
        config()->set('ai.providers.aliyun.capabilities.max_images', 4);

        try {
            // 反射调 private static taskCapabilities('aliyun', 'qwen3.5-ocr')
            $ref = new \ReflectionMethod(AiTaskService::class, 'taskCapabilities');
            $ref->setAccessible(true);
            $caps = $ref->invoke(null, 'aliyun', 'qwen3.5-ocr');

            fwrite(STDERR, "\n[DEBUG] taskCapabilities = " . json_encode($caps, JSON_UNESCAPED_UNICODE) . "\n");

            // model 级 max_images=1 覆盖 provider 级临时改的 4
            $this->assertSame(1, (int) ($caps['max_images'] ?? 0),
                'model 级 max_images=1 应覆盖 provider 级的 4；若为 4 或 0 说明 dot notation 崩了');
            $this->assertTrue((bool) ($caps['vision'] ?? false), 'vision 应为 true');
        } finally {
            config()->set('ai.providers.aliyun.capabilities.max_images', $origProviderMaxImages);
        }
    }
}
