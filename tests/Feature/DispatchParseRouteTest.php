<?php

namespace Tests\Feature;

use App\Jobs\RunAiTaskJob;
use App\Models\AiTask;
use App\Models\Document;
use App\Services\Actions\Document\DispatchParseTaskAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase as BaseTestCase;

/**
 * 真实派发链路测试——钉死 DispatchParseTaskAction 通过 AiRouteResolver 解析 provider/model 这个契约。
 * 三个用例覆盖：domestic 通道走 aliyun OCR、standard 通道走 deepseek、非 PENDING 状态不派发。
 *
 * 造数模板复用 RiskFlagsSummaryTest 的 setUp 字段，不另发明。
 */
final class DispatchParseRouteTest extends BaseTestCase
{
    use RefreshDatabase;

    /**
     * 造一个带指定 ai_channel 的租户簇，返回四个 id。
     *
     * @return array{0:int, 1:int, 2:int, 3:int} [tenantId, clientId, memberId, userId]
     */
    private function createTenantWithChannel(string $channel): array
    {
        // users
        DB::table('users')->insert([
            'name'       => 'DP-' . uniqid() . ' User',
            'phone'      => '139' . substr(uniqid(), -8),
            'email'      => 'dp-' . uniqid() . '@example.com',
            'password'   => bcrypt('password'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $userId = (int) DB::getPdo()->lastInsertId();

        // tenants（显式 ai_channel——RiskFlagsSummaryTest 里没有，这里补上）
        $tenantId = DB::table('tenants')->insertGetId([
            'code'            => 'DP-' . uniqid(),
            'name'            => 'DispatchParse ' . ucfirst($channel) . ' Tenant',
            'contact_name'    => 'Tester',
            'contact_phone'   => '13800000000',
            'plan_started_at' => now()->toDateString(),
            'plan_expires_at' => now()->addYear()->toDateString(),
            'ai_channel'      => $channel,
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);

        // tenant_members (owner)
        $memberId = (int) DB::table('tenant_members')->insertGetId([
            'tenant_id'  => $tenantId,
            'user_id'    => $userId,
            'role'       => 'owner',
            'joined_at'  => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // clients
        $clientId = DB::table('clients')->insertGetId([
            'tenant_id'           => $tenantId,
            'name'                => 'DP ' . ucfirst($channel) . ' Client',
            'credit_code'         => substr('91510100DP' . substr(uniqid(), -6), 0, 18),
            'taxpayer_type'       => 1,
            'accounting_standard' => 1,
            'service_start_date'  => now()->toDateString(),
            'owner_member_id'     => $memberId,
            'service_items'       => json_encode(['bookkeeping'], JSON_UNESCAPED_UNICODE),
            'created_at'          => now(),
            'updated_at'          => now(),
        ]);

        return [$tenantId, $clientId, $memberId, $userId];
    }

    /**
     * 造一张 document——status=PENDING（或传入覆盖），doc_type=invoice，mime_type=image/jpeg。
     * file_path 指向不存在的 tmp 路径——Action 内部有 file_exists 兜底，不会 panic。
     */
    private function createDocument(
        int $tenantId,
        int $clientId,
        int $memberId,
        int $status = Document::STATUS_PENDING,
    ): Document {
        $fileHash = hash('sha256', 'dp-doc-' . uniqid('', true));

        $docId = DB::table('documents')->insertGetId([
            'tenant_id'       => $tenantId,
            'client_id'       => $clientId,
            'uploaded_by'     => $memberId,
            'doc_type'        => 'invoice',
            'period'          => '2026-12',
            'file_name'       => 'dp-test.jpg',
            'file_path'       => 'tmp/dp-test-' . substr($fileHash, 0, 8) . '.jpg',
            'file_ext'        => 'jpg',
            'mime_type'       => 'image/jpeg',
            'file_size'       => 4096,
            'file_hash'       => $fileHash,
            'source'          => 'pc',
            'status'          => $status,
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);

        return Document::query()->findOrFail($docId);
    }

    // ────────────────────────────────────────────────────────────────
    // Case 1: domestic 通道——routes[ocr_extract]={aliyun,qwen3.5-ocr} 命中
    // ────────────────────────────────────────────────────────────────

    public function testDomesticDispatchParseRoutesToAliyun(): void
    {
        [$tenantId, $clientId, $memberId, $userId] = $this->createTenantWithChannel('domestic');

        // Queue::fake() 锁死队列——sync driver 不 fake 的话会立即 RunAiTaskJob 并改 documents.status
        Queue::fake();

        $doc = $this->createDocument($tenantId, $clientId, $memberId);

        $task = app(DispatchParseTaskAction::class)->execute($doc);

        $this->assertNotNull($task, 'domestic + PENDING document 应该成功派发');
        $this->assertSame('aliyun', $task->provider, 'domestic 通道 ocr_extract 应走 routes 覆盖 → aliyun');
        $this->assertSame('qwen3.5-ocr', $task->model);
        $this->assertSame(AiTask::TYPE_OCR_EXTRACT, $task->type);
        $this->assertSame(AiTask::STATUS_QUEUED, $task->status);

        Queue::assertPushed(RunAiTaskJob::class, 1);

        // 回写 parse_task_id
        $row = DB::table('documents')->where('id', $doc->id)->first();
        $this->assertSame($task->id, (int) $row->parse_task_id);
    }

    // ────────────────────────────────────────────────────────────────
    // Case 2: standard 通道——routes 不命中，provider 回落通道默认 deepseek，model 回落 task_map
    // ────────────────────────────────────────────────────────────────

    public function testStandardDispatchParseRoutesToDeepseek(): void
    {
        [$tenantId, $clientId, $memberId, $userId] = $this->createTenantWithChannel('standard');

        Queue::fake();

        $doc = $this->createDocument($tenantId, $clientId, $memberId);

        $task = app(DispatchParseTaskAction::class)->execute($doc);

        $this->assertNotNull($task, 'standard + PENDING document 应该成功派发');
        $this->assertSame('deepseek', $task->provider, 'standard 通道无 routes 覆盖 → 回落通道默认 provider');
        $this->assertSame('deepseek-flash', $task->model, 'model 回落 task_map 默认 ocr_extract');
        $this->assertSame(AiTask::TYPE_OCR_EXTRACT, $task->type);
        $this->assertSame(AiTask::STATUS_QUEUED, $task->status);

        Queue::assertPushed(RunAiTaskJob::class, 1);

        $row = DB::table('documents')->where('id', $doc->id)->first();
        $this->assertSame($task->id, (int) $row->parse_task_id);
    }

    // ────────────────────────────────────────────────────────────────
    // Case 3: 非 PENDING 状态（已成功 3）——状态守卫直接拒绝
    // ────────────────────────────────────────────────────────────────

    public function testNonPendingDocumentIsNotDispatched(): void
    {
        [$tenantId, $clientId, $memberId, $userId] = $this->createTenantWithChannel('domestic');

        Queue::fake();

        // status=STATUS_SUCCESS (3)——非 PENDING 应被守卫拒绝
        $doc = $this->createDocument($tenantId, $clientId, $memberId, Document::STATUS_SUCCESS);

        $task = app(DispatchParseTaskAction::class)->execute($doc);

        $this->assertNull($task, '非 PENDING 状态应该被拒绝派发');
        Queue::assertNothingPushed();
    }
}
