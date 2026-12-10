# 开发约定（注释与 Services 分层）

> **本文件说明**：这是《开发约定.md》的**项目内副本**，供 Trae CN 等工具在 `D:\phpstudy_pro\WWW\saas-ai` 工作区内直接读取。
> 主版本在 `C:\Users\刘中正\Desktop\兼职创业计划\SaaS垂直AI应用\开发约定.md`。如需修改，请先改主版本，再同步覆盖本文件，避免两份内容分叉。

> 适用范围：本项目所有新增 PHP 业务代码。每次让 Trae CN 写新功能时，文末「提示词片段」随任务一起贴。
> 目的：一个缺陷只改一个文件，一处业务变更不牵连其他业务。

---

## 一、注释规范：英文 + 中文，成对出现

### 1.1 必须写注释的三处

| 位置 | 要求 |
|---|---|
| 文件/类头 | 这个类整体做什么、属于哪条业务流程 |
| 每个 public 方法 | 英文 summary + 中文说明 + 参数与返回值含义 + 抛什么异常 |
| 关键分支 | 判断依据（为什么这样判，不是判了什麼） |

### 1.2 格式

英文在前（与代码标识符语言一致），中文紧跟，不加分隔线：

```php
/**
 * Validate an uploaded document before it enters the OCR pipeline.
 * 校验上传单据是否可进入 OCR 流程：格式、体积、页数、是否重复上传。
 *
 * @param  UploadedFile  $file
 * @return void
 * @throws ValidationException  格式或体积不符合准入规则时抛出
 */
public function execute(UploadedFile $file): void
```

行内注释同样双语，用于"为什么"：

```php
// Cap page count at 20: beyond that OCR cost grows faster than accuracy.
// 页数上限 20：超过后 OCR 成本增长远快于识别准确率提升。
if ($meta['pages'] > 20) { ... }
```

### 1.3 禁止

- 注释复述代码（`// 设置 name` 这种没有信息量）
- 注释掉的大段死代码（要留就写清楚原因和恢复条件，否则删掉）
- 只在难懂处写注释、简单方法全裸：**每个 public 方法都要有**，一致性比"选择性"重要
- 中文注释里混用未翻译的英文术语却不给解释（`扣减 quota` 这种）

### 1.4 为什么强制双语

你自己读中文最快，但 Trae CN / PHPStorm 的代码补全、静态分析、未来接手的工具链都以英文注释为语料。只写中文，AI 生成相邻代码时会失去上下文；只写英文，你自己半夜排查 bug 时要多绕一层。双语成本是一次性的，收益是长期的。

---

## 二、Services 分层结构

### 2.1 目录约定

```
app/
├── Http/Controllers/Api/V1/           # 只做：收参数、调 Service、返回 ApiResponse
├── Services/
│   ├── Orchestration/                 # 业务编排层（按业务建子目录）
│   │   ├── Document/
│   │   │   └── DocumentUploadService.php
│   │   ├── Risk/
│   │   │   └── RiskScanService.php
│   │   └── Tenant/
│   │       └── TenantQuotaService.php
│   └── Actions/                       # 原子功能层（按业务建同名子目录）
│       ├── Document/
│       │   ├── ValidateUploadedFileAction.php
│       │   ├── StoreDocumentFileAction.php
│       │   ├── CreateDocumentRecordAction.php
│       │   ├── MarkDocumentFailedAction.php
│       │   └── DispatchOcrTaskAction.php
│       └── Risk/
│           ├── MatchKeywordRulesAction.php
│           └── SummarizeRiskLevelAction.php
```

已在本机建好 `app/Services/Orchestration` 与 `app/Services/Actions` 两个容器目录。

**目录名 Orchestration，类名仍以 Service 结尾**：命名空间 `App\Services\Orchestration\Document`，类名 `DocumentUploadService`。不要因为目录改名就把类名改成 `Orchestrator`——"Service"描述角色，"Orchestration"描述所在层，两者不冲突。

> 禁止改回 `app/Services/Document/DocumentUploadService.php` 再把 Actions 塞进去——那会让"编排"和"原子功能"混在同一层，等于回到上帝类。

### 2.2 职责边界（最关键的判定标准）

| 层 | 允许写 | 禁止写 |
|---|---|---|
| Controller | 取请求参数、调用一个 Service、返回 ApiResponse | 业务判断、数据库查询、事务 |
| Service | 流程顺序、条件分支、事务边界、结果组装、跨 Action 的数据传递 | SQL/`DB::`、`Storage::`、`Http::`、模型 `->save()`、具体算法 |
| Action | 单一操作：一次校验、一次存盘、一次模型写入、一次外部调用、一次计算 | 调用其他 Action、开事务、编排流程、做多个不相关动作 |

**一句话判定**：Service 里出现一个"动词 + 具体实现"（存文件、写库、发请求），就该抽成 Action。

### 2.3 依赖方向（单向，不许反向）

```
Controller → Service → Action → Model / 外部客户端
```

- Action **不得**调用 Service
- Action **不得**调用同业务的另一个 Action
- Service **可以**调用同业务或他业务的 Service（跨业务协作走 Service 层）
- Controller **不得**直接调用 Action

### 2.4 事务边界

事务只在 Service 里开，Action 一律不碰 `DB::transaction()`。原因：Action 若自己开事务，嵌套调用时提交时机不可控；由 Service 统一包裹，失败回滚范围才明确。

```php
// Service owns the transaction boundary; actions stay transaction-agnostic.
// 事务边界由 Service 统一持有，Action 内部不开启事务，便于失败时整体回滚。
return DB::transaction(function () use ($data) {
    $path = $this->storeFile->execute($data->file, $data->tenantId);
    $doc  = $this->createRecord->execute($data, $path);
    $this->dispatchOcr->execute($doc);
    return $doc;
});
```

### 2.5 命名

- Service：`{业务}{动作}Service`，如 `DocumentUploadService`、`RiskScanService`
- Action：`{动词}{对象}Action`，如 `StoreDocumentFileAction`、`MatchKeywordRulesAction`
- Action 统一暴露一个 `execute()` 方法（参数多于 3 个时传 DTO，不传散装参数）
- 类名 = 文件名，一个文件只放一个类

### 2.6 正确示例（Document 上传流程）

```php
// app/Services/Orchestration/Document/DocumentUploadService.php
final class DocumentUploadService
{
    public function __construct(
        private ValidateUploadedFileAction $validateFile,
        private DeduplicateByHashAction $dedupe,
        private StoreDocumentFileAction $storeFile,
        private CreateDocumentRecordAction $createRecord,
        private DispatchOcrTaskAction $dispatchOcr,
    ) {}

    /**
     * Orchestrate the upload pipeline: validate → dedupe → store → record → enqueue OCR.
     * 编排单据上传流程：校验 → 去重 → 落盘 → 建档 → 投递 OCR 任务。
     * Duplicate files reuse the existing record and skip OCR to save token cost.
     * 命中重复文件时直接复用已有记录并跳过 OCR，避免重复消耗 token。
     */
    public function handle(UploadDocumentData $data): Document
    {
        $this->validateFile->execute($data->file);

        $hash = $data->file->hash('sha256');
        $existing = $this->dedupe->execute($data->tenantId, $hash);
        if ($existing) {
            return $existing;
        }
        ...
    }
}
```

```php
// app/Services/Actions/Document/StoreDocumentFileAction.php
final class StoreDocumentFileAction
{
    /**
     * Persist the uploaded file under a tenant-scoped private path.
     * 将上传文件落到按租户隔离的私有目录，返回相对路径。
     *
     * The tenant prefix prevents cross-tenant path leakage when a signed URL is shared.
     * 租户前缀可防止签名链接被转发后跨租户访问他人文件。
     */
    public function execute(UploadedFile $file, int $tenantId): string
    {
        return $file->store("tenants/{$tenantId}/documents", 'private');
    }
}
```

### 2.7 反例（见到就退回重写）

| 反例 | 问题 | 正确做法 |
|---|---|---|
| Service 里直接 `$file->store(...)` | 实现细节泄漏进流程层，改存储位置要动 Service | 抽 `StoreDocumentFileAction` |
| Service 里直接 `Document::create(...)` | 同上，且模型变更会连带流程层 | 抽 `CreateDocumentRecordAction` |
| Action 里 `DB::transaction(...)` | 事务边界分裂 | 事务移到 Service |
| Action 调另一个 Action | 形成隐藏链，改一个牵连一串 | 由 Service 显式编排 |
| 一个 Action 类里放 `validate()` + `store()` | 违背单一职责 | 拆两个 Action |
| Controller 里写业务 if/else 分支 | 逻辑分散，无法复用 | 下移到 Service |

---

## 二-补、只读查询层例外（跨模块聚合统计专用）

> 本节为 2026-11-29 增补，属于 Services 分层的有限例外。
> 目的：配额用量查询横跨多个业务表（clients / documents / usage_records / ai_tasks），
> 若要求每个业务 Service 只查自己表会导致 TenantService 拼装碎片，违反"一个缺陷只改一个文件"。

### 二-补.1 定位

`app/Services/Common/` 下允许放置 **只读查询层** 文件（命名建议 `*Query` 或 `*Service` 但用途仅限只读），专门用于跨模块聚合统计。

### 二-补.2 允许做什么

- 使用 Eloquent 读取本模块或其他模块的表（`Model::query()->where(...)->count()`、`sum()`、`withCount()` 等）
- 使用 `DB::table('xxx')` 查询 usage_records / ai_tasks 等挂了 RESTRICT 外键的事实表
- 聚合、排序、分页、子查询

### 二-补.3 禁止做什么（硬约束，比 Action 层更严格）

- 任何写操作：`::create()`、`->save()`、`->update()`、`->delete()`、`->restore()`、`DB::statement()`、`DB::insert()`、`DB::update()`、`DB::delete()`
- 开事务（`DB::transaction()`）
- 调用任何 Service 或 Action
- 使用 `Storage::`、`Http::`、文件读写

### 二-补.4 类注释强制声明

此类文件必须在类注释顶部 **第一行** 声明：

```
READ-ONLY QUERY LAYER — writes forbidden
只读查询层：禁止任何写操作（create/save/update/delete/DB::statement）
```

### 二-补.5 与 Action 层的边界

| 层 | 能否跨模块查表 | 能否做聚合统计 |
|---|---|---|
| Action | ❌ 只查本业务或它的直接依赖 | ❌ 单一操作，不聚合 |
| Service（Orchestration） | ❌ 禁止 `DB::` 和直接模型写入 | ❌ 禁止直接查表 |
| **只读查询层（Common）** | ✅ 允许跨模块查表 | ✅ 聚合统计是主要职责 |

### 二-补.6 自查命令

```powershell
# 只读查询层不允许出现写操作关键字
Select-String -Path "app\Services\Common\*.php" -Pattern '->save\(|->update\(|->delete\(|->restore\(|::create\(|DB::statement\(|DB::insert\(|DB::update\(|DB::delete\(|DB::transaction'
# 期望：0 条
```

---

## 三、自查（每次提交前跑）

```powershell
# 1) Service 层不应该出现实现细节（期望 0 条，注释除外）
Select-String -Path "app\Services\Orchestration\*\*.php" -Pattern 'DB::|Storage::|Http::|->save\(|->store\('

# 2) Action 层不应该开事务（期望 0 条）
Select-String -Path "app\Services\Actions\*\*.php" -Pattern 'DB::transaction'

# 3) Action 之间不应该互相注入调用（期望 0 条）
Select-String -Path "app\Services\Actions\*\*.php" -Pattern 'Action \$'

# 4) 文件数与类数应一一对应（每个 Action 文件只含一个 class）
Get-ChildItem "app\Services\Actions" -Recurse -Filter *.php |
  ForEach-Object { "$($_.Name): " + ((Select-String -Path $_.FullName -Pattern '^final class|^class').Count) }
```

第 1 条最容易失守——AI 写代码时倾向于"顺手把实现写在 Service 里省一个文件"。这条检查就是防它。

### 3.1 自测不通过时：停手、回报、不要硬试

AI 自测失败后有一种很强的"改到通过为止"倾向：同一个 bug 反复摩擦、越改越乱，或者为了变绿去改断言、改测试、绕开真实调用路径。本项目一律禁止。

规则：
1. 自测不过，最多在原方向上再试 1 次（例如补一个字段、换一个参数）。
2. 仍然不过，立即停止改动。禁止继续试错，禁止修改测试用例或断言来"让它变绿"，禁止跳过失败项去做下一项。
3. 按固定格式回报，交给项目方诊断（另一个 AI 或人工）：
   - 失败的检查项编号与名称
   - 期望结果 vs 实际结果，贴原始响应体、HTTP 状态码、日志片段，不要转述、不要概括
   - 已尝试过的改动，以及每次改动后的实际结果
   - 你的怀疑点，以及你认为需要看哪几个文件
4. 收到解决方案后再动手，不要自己再猜一轮。

理由：试错是消耗式的，诊断是收敛式的。AI 在原地猜十次，不如把原始日志交出去让人看一眼。

---

## 四、可直接贴入 Trae CN 的提示词片段

```text
【本项目强制约定 — 注释】
1. 每个类必须有文件头注释：英文 summary 一行 + 中文说明一行，写清这个类的用途与所属业务流程。
2. 每个 public 方法必须有 /** */ 块：英文 summary + 中文说明 + @param/@return 含义 + @throws 触发条件。
3. 关键分支与反直觉实现必须有双语行内注释，写"为什么"而不是"做了什么"。
4. 禁止：复述代码的无信息量注释、注释掉的大段死代码、只有英文或只有中文的 public 方法注释。
5. 示例格式：
   /**
    * Validate an uploaded document before it enters the OCR pipeline.
    * 校验上传单据是否可进入 OCR 流程：格式、体积、页数、是否重复上传。
    */
6. 代码标识符、表名、字段名、路由名、错误码常量一律英文；注释英文在前、中文在后。

【本项目强制约定 — Services 分层】
目录：
  app/Services/Orchestration/<业务>/<业务><动作>Service.php   —— 业务编排层
  app/Services/Actions/<业务>/<动词><对象>Action.php          —— 原子功能层
（目录叫 Orchestration，类名仍以 Service 结尾；不要把类改名成 Orchestrator）

职责：
- Service 只写：流程顺序、条件分支、事务边界（DB::transaction 只在 Service 里）、
  跨 Action 的数据传递、结果组装。禁止出现 DB:: 查询、Storage::、Http::、
  模型 ->save()、文件读写、具体算法。
- Action 只做一件事（一次校验/一次落盘/一次建档/一次外部调用/一次计算），
  暴露单个 execute() 方法；禁止调用其他 Action、禁止开事务、禁止编排流程。
- 依赖单向：Controller → Service → Action → Model/外部客户端。
  Controller 不得直接调 Action；Action 不得调 Service。
- 事务只在 Service 开，Action 保持事务无关。
- 命名：Service 后缀 Service，Action 后缀 Action 且动词开头；一个文件一个类，类名=文件名。
- 跨业务复用：优先在各自业务目录内新建 Action；确需共享时放到 Actions/Common/，
  但不得让 A 业务的 Service 直接依赖 B 业务的 Action。

提交前自查（这些必须是 0 条）：
  app/Services/Orchestration/** 中出现 DB:: | Storage:: | Http:: | ->save( | ->store(
  app/Services/Actions/**       中出现 DB::transaction | 注入其他 Action 作为依赖
```

---

## 五、和已有约定的关系

- 本文档取代 `骨架初始化提示词.md` 中"app/Services 空目录"的简单约定，目录已按本文档重建（编排层为 `app/Services/Orchestration`）。
- 与 `表与字段注释清单.md` 不冲突：那边管数据库注释，这边管代码注释。
- 每完成一个模块，`docs/dev-log/` 下的实现记录要写清"新增了哪些 Service、哪些 Action、分别负责什么"——这条已并入实现记录模板的「变更文件」节。

---

## 六、密钥与配置脱敏

贴代码给外部（Trae、对话、文档、issue、截图）时，`.env` 类配置一律脱敏：

```ini
# 正确：值留空或写占位
ALIYUN_OCR_API_KEY=<已脱敏>
DEEPSEEK_API_KEY=<已脱敏>

# 禁止：贴出真实值，哪怕是"只截一段"
ALIYUN_OCR_API_KEY=sk-ws-DEMO.DEMO.not-a-real-key-000000
```

规则三条：

1. **不贴原值。** 交付片段里 `API_KEY` / `SECRET` / `TOKEN` 后面只留空或 `<已脱敏>`，需要证明"已配置"就写长度（"116 字符，`sk-ws-` 前缀"）。
2. **脚本打印必须截断。** 探活与验证脚本 echo key 时用 `substr($k, 0, 6) . '...' . substr($k, -4)`，不许 `echo $key`。
3. **泄露即轮换。** 一旦真实 key 出现在任何外部可见的载体（GitHub、对话附件、公网链接、截图），立即在供应商控制台删除并重建，同步更新 `.env`，再跑一次探活确认。

配套约束：`.env`、`.env.bak-*` 必须在 `.gitignore` 内；一次性验证脚本用完即删，不入库。
