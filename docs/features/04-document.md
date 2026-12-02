# 单据（Unit 04）— 接口手册

**版本**：2026-11-28 v1
**Base URL**：`/api/v1`
**全局响应 envelope**（同 Unit 01/02/03）：所有接口除 `GET /documents/{id}/file` 成功路径外，全部返回标准 JSON 信封。

> **唯一信封例外**：文件流接口成功时返回二进制流（`BinaryFileResponse`），无法被信封包裹。失败路径仍回标准信封 + 错误码。

---

## 模块定位

单据是代账服务的核心数据——客户票据（发票、银行回单、费用票、凭证、其他）的影像统一入口。每个客户可以有多张单据，每张单据关联一个票据文件（PDF / JPG / PNG）。

本单元引入两张表的分工模型：
- `documents`：一张票**一行**，记录票据当前态（client_id / period / file_hash / status…），有唯一索引保证同租户 hash 不重复
- `document_uploads`：append-only **事件表**，记录这张票"每次被碰过"（上传/重复命中/归属变更/删除/恢复），用于对账与纠纷回溯

---

## 两张表的分工

| 表 | 语义 | 行数 | 可更新 | 说明 |
|---|---|---|---|---|
| documents | 一张票的**当前态** | 1 | 是（client_id 可改、status 可改） | UNIQUE(tenant_id, file_hash) 保证同租户 hash 不重复 |
| document_uploads | 一张票的**事件轨迹** | N（每次操作一行） | **永不更新** | append-only：只有 created_at、无 updated_at、无软删；修正=新增一行 |

> **关键约束**：归属变更（PUT /documents/{id}/client）必须把 `documents.client_id` 更新 + `document_uploads` reassigned 事件行写在同一个 DB::transaction 内，否则时间线会断。本单元 04c 已实现。

---

## 接口清单

| # | 方法 | 路径 | 中间件 | 成功码 | 响应类型 | 说明 |
|---|---|---|---|---|---|---|
| 1 | POST | /documents | auth:sanctum → tenant → perm:document.manage | **恒 200**（批量语义） | JSON envelope | 批量上传（≤4 文件），逐文件独立处理 |
| 2 | GET | /documents | auth:sanctum → tenant → perm:document.view | 200 | JSON envelope 分页 | 列表筛选 |
| 3 | GET | /documents/{id} | auth:sanctum → tenant → perm:document.view | 200 | JSON envelope | 详情 + 完整事件时间线 |
| 4 | DELETE | /documents/{id} | auth:sanctum → tenant → perm:document.manage | 200 | JSON envelope | 软删 + deleted 事件（同事务） |
| 5 | PUT | /documents/{id}/client | auth:sanctum → tenant → perm:document.manage | 200 | JSON envelope | 归属变更 + reassigned 事件（同事务） |
| 6 | GET | /documents/{id}/file | auth:sanctum → tenant → perm:document.view | 200/206 **例外** | BinaryFileResponse | 二进制流（文件下载/预览） |

> **路径段数**：`/{id}` 与 `/{id}/file` 段数不同，不冲突；`whereNumber('id')` 防静态路径段干扰。

---

## 权限矩阵

本单元新增 3 个权限点：`document.view` / `document.manage` / `document.review`（已在 Permissions.php 注册但本单元未实现 review 接口）。

**角色→单据权限矩阵**（来自 `Permissions.php::ROLE_DEFAULTS`，实际值）：

| 角色 | document.view | document.manage |
|---|---|---|
| owner | ✅（通配 `*`） | ✅ |
| admin | ✅ | ✅ |
| accountant | ✅ | ✅ |
| reviewer | ✅ | ❌ |
| viewer | ✅ | ❌ |

---

## 接口详情

### 1. POST /documents — 批量上传

**中间件链路**：auth:sanctum → tenant → perm:document.manage

**关键语义——批量 + 逐文件独立处理**：请求成功返回 HTTP 200（批量语义，不用 201），每个文件在 `data.items[]` 里独立返回 status/code/message，单个文件失败不阻断其他文件。

**请求字段**（StoreDocumentRequest）：

| 字段 | 类型 | 必填 | 规则 | 说明 |
|---|---|---|---|---|
| files | array | ✅ | min:1, max:4 | 文件数组，**单次上限 4**（推算见下文） |
| files.* | file | ✅ | — | 文件对象，单文件校验在 Action 层（不是 Request） |
| client_id | int | ✅ | — | 归属客户；Service 层 CheckClientBelongsToTenantAction 校验跨租户 |
| period | string | ✅ | regex:/^\d{4}-(0[1-9]\|1[0-2])$/ | 账期 YYYY-MM |
| doc_type | string | ❌ | in:invoice,bank_receipt,expense,voucher,other | 单据类型，缺省 other |
| source | string | ✅ | in:pc,app,app_camera,api | 上传渠道 |

**为什么不在 Request 层做单文件校验**（类型/大小）：一条不合格整批 422，破坏了"逐文件独立返回"的批量语义。单文件校验挪到 StoreDocumentFileAction 内部——只把失败的那条标 failed，不影响其他。

**单次 4 文件上限的推算**：
- `php.ini post_max_size = 100M`（整个请求体，不是单文件）
- 单文件上限 20MB × 4 = 80MB，留 20% 余量（表单字段 + POST 头 + base64 开销）
- 5 个及以上会撞 post_max_size，PHP 丢弃 $_FILES/$_POST，前端看到"请至少选择一个文件"422，**不是**预期错误
- App 端建议 1-2 个（移动网络上行慢，会撞 `max_input_time = 60s`）

**单文件处理流程**（StoreDocumentFileAction——严格顺序，不允许调换）：

```
1) 逐文件校验（在这里做，不在 Request）
   → $ext = strtolower($file->extension())     // fileinfo 推断，不用 getClientOriginalExtension()
   → 白名单 ['pdf','jpg','jpeg','png']          → 不在 → failed + 40001
   → size > 20*1024*1024                        → 超限 → failed + 40001
   → $mime = $file->getMimeType()

2) $hash = hash_file('sha256', $file->getRealPath())  // 流式，禁止 file_get_contents

3) 查重（必须 withTrashed）
   Document::withTrashed()->where('tenant_id',$tid)->where('file_hash',$hash)->first()

   3a) 命中 + deleted_at IS NULL → 事务内写 duplicate_hit 事件
       → 若本次 client_id ≠ 单据 client_id：事件 from_client_id/to_client_id 双填
       → reason = 'duplicate upload attempt'（固定）
       → 返回 status='duplicate', code=40003, message="该票据已存在，当前挂在客户 {name} 名下"
       → ★ 不更新归属（只记录意图，由业务决定是否 reassign）

   3b) 命中 + deleted_at IS NOT NULL → 事务内：
       → $doc->restore() + $doc->update([client_id, period])
       → 写 restored 事件（from=旧, to=新）
       → 返回 status='restored', code=0

4) 未命中 → 事务内先落盘再入库：
   $path = "tenants/{$tid}/documents/" . now()->format('Y/m') . "/" . Str::uuid() . ".{$ext}"
   Storage::disk('local')->putFileAs(dirname($path), $file, basename($path))
   // ↑ 落盘失败 → failed + 40002（不走事务，直接返回）

   DB::transaction {
     Document::create(...)            // 13 列：tenant_id, client_id, uploaded_by, doc_type, period, file_name, file_path, file_ext, mime_type, file_size, file_hash, source, status=PENDING
     DocumentUpload::create(...)      // action=created
   }
   // ↑ created 事件已合并入同一事务（原实现在第二个独立事务——已修复）

   返回 status='created', code=0

5) 并发撞唯一索引（QueryException 23000/1062）
   → Storage::delete($path)   // 先清孤儿文件
   → 重查已有单据
   → 命中 live → duplicate 路径
   → 命中 trashed → restore 路径

6) 任何其他 DB 抛错
   → Storage::delete($path)   // 若文件已落盘
   → 返回 status='failed', code=40002
```

> **顺序强制**：查重（步骤 3）必须在落盘（步骤 4）之前——不允许"先落盘后查重"，否则并发下留孤儿文件。

**成功响应**（HTTP 200）：

```json
{
  "code": 0,
  "message": "ok",
  "data": {
    "total": 3,
    "created": 2,
    "duplicate": 0,
    "restored": 0,
    "failed": 1,
    "items": [
      {
        "index": 0,
        "file_name": "invoice-A.pdf",
        "status": "created",
        "document_id": 11,
        "code": 0,
        "message": null
      },
      {
        "index": 2,
        "file_name": "notadoc.txt",
        "status": "failed",
        "document_id": null,
        "code": 40001,
        "message": "文件类型不支持，仅允许 PDF / JPG / PNG"
      }
    ]
  }
}
```

**四种 status**：

| status | 含义 | code | 说明 |
|---|---|---|---|
| created | 新单入库 + created 事件 | 0 | 正常新建 |
| duplicate | 同租户同 hash 已存在（live 或 trashed 重传命中但 client 未变） | **40003** | **非错误**，仅提示前端："该票据已存在，当前挂在客户 {name} 名下"。40003 语义是非致命重复 |
| restored | 重传软删票据 → 自动 restore + restored 事件 | 0 | 软删票据的"重新启用"路径 |
| failed | 单文件处理失败（类型/大小/落盘/DB） | 40001/40002 | 其他文件不受影响 |

> **重复命中的归属意图记录**：3a 步骤里若本次 client_id ≠ 已有单据 client_id，事件行里 from/to 双填，但**不执行归属变更**。理由：归属变更是有审计责任的操作（Service 层会强校验 + 必填 reason），自动归属太危险。只记录意图提示前端"这张票已存在于另一个客户名下，是否需要 reassign？"。

**异常用例**（整批级）：

| 场景 | HTTP | code |
|---|---|---|
| 无 token | 401 | 10002 |
| 角色无 document.manage | 403 | 10003 |
| client_id 跨租户 | 404 | 10004 |
| 请求体超过 post_max_size | 413 | **10009** |
| files 缺失 / 0 个 | 422 | 10001 |
| files > 4 | 422 | 10001 |
| period 格式错 | 422 | 10001 |

---

### 2. GET /documents — 列表

**中间件链路**：auth:sanctum → tenant → perm:document.view

**查询参数**：

| 参数 | 类型 | 必填 | 说明 |
|---|---|---|---|
| client_id | int | ❌ | 按客户筛选 |
| period | string | ❌ | 按账期筛选 |
| status | int | ❌ | 按状态筛选（1-5） |
| doc_type | string | ❌ | 按类型筛选 |
| keyword | string | ❌ | 模糊匹配 file_name 或 invoice_no |
| per_page | int | ❌ | 默认 15 |

**排序**：`created_at DESC`。

**成功响应**（HTTP 200）：ApiResponse::paginated 信封。

```json
{
  "code": 0,
  "message": "ok",
  "data": {
    "items": [
      {
        "id": 11,
        "client_id": 19,
        "client_name": "Alpha",
        "doc_type": "invoice",
        "period": "2026-11",
        "file_name": "invoice-A.pdf",
        "file_ext": "pdf",
        "mime_type": "application/pdf",
        "file_size": 512000,
        "source": "pc",
        "status": 1,
        "risk_level": 0,
        "invoice_no": null,
        "created_at": "2026-11-28T15:34:11+08:00"
      }
    ],
    "total": 1,
    "page": 1,
    "per_page": 15,
    "last_page": 1
  }
}
```

> **DocumentResource 不输出 file_path / file_hash**：这两个是内部字段（存储路径与 hash 查重键），前端不需要也不应该拿到。

---

### 3. GET /documents/{id} — 详情 + 时间线

**中间件链路**：auth:sanctum → tenant → perm:document.view

**成功响应**（HTTP 200）：

```json
{
  "code": 0,
  "message": "ok",
  "data": {
    "document": { /* DocumentResource，同列表 */ },
    "events": [
      {
        "id": 17,
        "action": "created",
        "action_label": "创建",
        "client_id": 19,
        "from_client_id": null,
        "to_client_id": null,
        "uploaded_by": 220,
        "uploader_name": "Owner",
        "source": "pc",
        "reason": null,
        "ip": "127.0.0.1",
        "created_at": "2026-11-28T15:34:11+08:00"
      }
    ]
  }
}
```

**Service 预加载**：`Document::with(['client', 'uploadEvents.uploader.user'])->findOrFail($id)`。

**uploader_name 用 whenLoaded**：成员离职后 tenant_members 行仍在（status=0），所以 uploader 关系还能拿到，但业务上成员可能已不在。用 `whenLoaded('uploader')` 安全访问避免 N+1。

**events 按 id 升序**（`uploadEvents() -> orderBy('id')`）。事件同秒写入时排序键必须用 id，用 created_at 会取错行（已在 04d 开发过程中踩过坑——见 dev-log）。

**ClientDetailResource.output_events**：events 来自 `$this->whenLoaded('uploadEvents')`，Resource 内不查库。

---

### 4. DELETE /documents/{id} — 软删

**中间件链路**：auth:sanctum → tenant → perm:document.manage

**同事务保证**（`DocumentService::destroy`）：`DB::transaction` 内 `$doc->delete()` + `DocumentUpload::create([action=deleted])`。事件写失败则单据不删——不留"删了但查不到谁删的"断裂轨迹。

**不做**：
- 不删物理文件（软删可恢复）
- 不级联删 client 侧引用（Document 模型只 BelongsTo Client，无反向级联）

**成功响应**（HTTP 200）：`{ "id": 11, "deleted": true }`。

---

### 5. PUT /documents/{id}/client — 归属变更

**中间件链路**：auth:sanctum → tenant → perm:document.manage

**关键约束——reason 必填**（ChangeDocumentClientRequest）：这是唯一能在事后解释"这张票为什么换了客户"的字段。没有理由的归属变更，三个月后没人说得清，对账失去依据。规则：`required | min:2 | max:255`。

**Service 层校验顺序**（DocumentService::changeClient，全部在一个 DB::transaction 内）：

1. `Document::findOrFail($id)` → 软删 / 跨租户 / 不存在 → 404
2. `$doc->client_id === $newClientId`（严格比较）→ 409 + 40004，且**不写事件行**（避免 from=to 的噪声事件）
3. `CheckClientBelongsToTenantAction(tenantId, newClientId)` → 目标客户必须属于本租户且未软删（跨租户一律 404，不泄露客户存在性）
4. `$doc->update(['client_id' => $newClientId])`
5. `DocumentUpload::create([... from_client_id => 旧, to_client_id => 新, reason => 必填 ...])`

**不做**：不改 period、file_hash、file_path——同一张票只是换了归属，身份未变。

**成功响应**（HTTP 200）：DocumentResource。

**异常用例**：

| 场景 | HTTP | code |
|---|---|---|
| 无 token | 401 | 10002 |
| 角色无 document.manage | 403 | 10003 |
| 单据不存在 / 跨租户 / 软删 | 404 | 10004 |
| 目标客户跨租户 / 软删 | 404 | 10004 |
| reason 缺失 | 422 | 10001 |
| reason < 2 字符 | 422 | 10001 |
| 目标客户 = 当前客户 | 409 | 40004 |

---

### 6. GET /documents/{id}/file — 下载/预览

**中间件链路**：auth:sanctum → tenant → perm:document.view

**唯一信封例外**：成功返回 BinaryFileResponse（二进制流，无法被信封包裹）；失败（单据不存在 / 跨租户 / 软删 / 磁盘文件缺失）仍回标准 JSON 信封 + 错误码。

**查询参数**：

| 参数 | 类型 | 必填 | 说明 |
|---|---|---|---|
| disposition | string | ❌ | `attachment` 下载；默认 `inline` 浏览器预览（PDF Range 请求） |

**目录穿越防线**（三层）：
1. BelongsToTenant → 单据所属租户隔离
2. SoftDeletes → 软删单据 findOrFail 404
3. Service 层 resolveFile 校验：`realpath($absolute)` 必须以 `realpath(Storage::path(''))` 为前缀。即使 DB file_path 被篡改，也不会泄露 storage/private/ 之外的文件。

**中文文件名处理**（ResponseHeaderBag::makeDisposition）：
- 自动生成 `filename*=utf-8''%E5%8F%91%E7%A5%A8-%E6%B5%8B%E8%AF%95.pdf`（RFC 5987 URL 编码）
- 并附带 ASCII fallback `filename=document.pdf`
- 部分浏览器（Safari 等）中文名不会乱码/变空

**用 response()->file() 而不是 Storage::download()**：前者返回 BinaryFileResponse，原生支持 HTTP Range 请求（PDF 预览可按需分段加载）；后者返回 StreamingDownloadResponse，不支持 Range。

**成功响应**：HTTP 200（或 Range 命中时 206），`Content-Type = documents.mime_type`，`X-Content-Type-Options: nosniff`，`Content-Disposition` 如上。

**异常用例**：

| 场景 | HTTP | code | 响应类型 |
|---|---|---|---|
| 无 token | 401 | 10002 | JSON envelope |
| 角色无 document.view | 403 | 10003 | JSON envelope |
| 单据不存在 / 跨租户 / 软删 | 404 | 10004 | JSON envelope |
| 磁盘文件缺失 | 404 | 10004 | JSON envelope |
| Range 请求（PDF 大文件预览） | 206 | — | BinaryFileResponse |

---

## 事件表 document_uploads

5 种 action：

| action | 含义 | 何时写入 | 触发接口 |
|---|---|---|---|
| created | 首次上传 | StoreDocumentFileAction::handleCreate 与 documents 同事务 | POST |
| duplicate_hit | 重复命中（同 hash 已存在） | StoreDocumentFileAction::handleDuplicateHit（软删或 live） | POST（批量内） |
| reassigned | 归属变更 | DocumentService::changeClient 与 documents.client_id update 同事务 | PUT |
| deleted | 软删 | DocumentService::destroy 与 documents.delete() 同事务 | DELETE |
| restored | 软删票据重传后自动恢复 | StoreDocumentFileAction::handleRestore | POST（软删票据重传） |

**append-only 契约**：只有 created_at，无 updated_at，无软删。修正=新增一行事件，不更新旧行。

**from_client_id / to_client_id 语义**：只在 reassigned 时同时填；duplicate_hit 里也会填（意图记录）；其他 action 为 null。

**reason 语义**：reassigned 时必填（ChangeDocumentClientRequest 强校验）；duplicate_hit 固定 'duplicate upload attempt'；其他 action 为 null。

---

## 软删与恢复语义

| 操作 | 单据状态 | 物理文件 | 事件行 |
|---|---|---|---|
| DELETE /documents/{id} | deleted_at 置时间戳 | **保留** | deleted action |
| GET /documents/{id} | findOrFail（无 withTrashed）→ 404 | — | — |
| GET /documents | SoftDeletes 默认 scope 排除 | — | — |
| 重传同一文件（同 hash） | handleRestore → restore() | 保留 | restored action |
| GET /documents/{id}/file | 软删 findOrFail → 404（重传 restore 后才能下载） | — | — |

---

## 错误码索引

| 码 | 常量 | 含义 | 触发层 | 触发接口 |
|---|---|---|---|---|
| 10001 | PARAM_INVALID | 参数非法 | FormRequest / Service | POST files>4 / PUT reason<2 / PUT end<start |
| 10002 | AUTH_REQUIRED | 无 token | 中间件 | 全部 protected |
| 10003 | FORBIDDEN | 无权限 | perm 中间件 | viewer/reviewer manage 操作 |
| 10004 | NOT_FOUND | 资源不存在 / 跨租户 / 软删 | Service | 全部单单据操作 |
| **10009** | **REQUEST_TOO_LARGE** | **请求体超限（post_max_size）** | **PostTooLargeException handler** | **POST files>4 时撞** |
| **40001** | **DOCUMENT_FILE_INVALID** | 单文件类型不支持或超 20MB | Action | POST 批量内单文件失败 |
| **40002** | **DOCUMENT_STORE_FAILED** | 落盘或入库失败 | Action | POST 批量内单文件失败 |
| **40003** | **DOCUMENT_DUPLICATE** | 重复命中，非错误 | Action | POST 批量内 duplicate（提示用） |
| **40004** | **DOCUMENT_CLIENT_UNCHANGED** | 目标客户 = 当前 | Service | PUT client |

> **10009 的特殊处理**：`ValidatePostSize` 中间件（Laravel 全局）在请求体超限时抛 `PostTooLargeException`。我们在 `bootstrap/app.php` 注册了专门的 render 回调（必须在 HttpException catch-all 之前，按注册顺序 instanceof 匹配），返回 413 + 10009。PHP 层 `display_errors=On` 时可能有 warning HTML 污染响应体——生产必须关。

---

## 数据模型

### documents

| # | 字段 | 类型 | 默认 | 说明 |
|---|---|---|---|---|
| 1 | id | bigint PK | — | 自增 |
| 2 | tenant_id | unsigned bigint NOT NULL | — | 所属租户；FK → tenants.id ON DELETE RESTRICT |
| 3 | client_id | unsigned bigint NOT NULL | — | 归属客户；FK → clients.id ON DELETE RESTRICT |
| 4 | uploaded_by | unsigned bigint NOT NULL | — | 操作人 member_id；**无 FK** |
| 5 | doc_type | varchar(20) NOT NULL default 'invoice' | invoice | 类型常量 DOC_TYPE_* |
| 6 | period | char(7) NOT NULL | — | YYYY-MM |
| 7 | file_name | varchar(255) NOT NULL | — | 原文件名（截断 255） |
| 8 | file_path | varchar(500) NOT NULL | — | tenants/{tid}/documents/{YYYY}/{MM}/{uuid}.{ext} |
| 9 | file_ext | varchar(10) NOT NULL | — | 小写扩展（strtolower 后） |
| 10 | mime_type | varchar(50) NOT NULL | — | fileinfo 推断 |
| 11 | file_size | unsigned int NOT NULL | — | 字节数 |
| 12 | file_hash | char(64) NOT NULL | — | sha256 |
| 13 | source | varchar(20) NOT NULL | — | pc/app/app_camera/api |
| 14 | status | tinyint NOT NULL default 1 | 1 | 1=PENDING / 2=PARSING / 3=SUCCESS / 4=FAILED / 5=REVIEWED |
| 15 | risk_level | tinyint unsigned | — | 风险等级（AI 解析产物） |
| 16 | risk_flag_count | unsigned int | — | 风险标记数 |
| 17 | extracted_data | json | — | 结构化解析数据 |
| 18 | invoice_no | varchar(50) | — | 发票号 |
| 19 | invoice_date | date | — | 开票日 |
| 20 | amount | decimal(14,2) | — | 金额 |
| 21 | tax_amount | decimal(14,2) | — | 税额 |
| 22 | tax_rate | decimal(5,4) | — | 税率 |
| 23 | page_count | tinyint unsigned | — | PDF 页数 |
| 24 | created_at | timestamp nullable | — | — |
| 25 | updated_at | timestamp nullable | — | — |
| 26 | deleted_at | timestamp nullable | null | SoftDeletes |

**唯一索引**：`uniq_documents_tenant_file_hash(tenant_id, file_hash)` — **不含 deleted_at**，软删行仍占索引位，所以 StoreDocumentFileAction 查重必须 `withTrashed()`。

**不写入 fillable 的字段**（04a scope）：extracted_data / risk_level / risk_flag_count / page_count / invoice_no / invoice_date / amount / tax_amount / tax_rate。解析产物属后续单元。

### document_uploads

| # | 字段 | 类型 | 默认 | 说明 |
|---|---|---|---|---|
| 1 | id | bigint PK | — | 自增 |
| 2 | tenant_id | unsigned bigint NOT NULL | — | 所属租户；FK → tenants.id ON DELETE RESTRICT |
| 3 | document_id | unsigned bigint NOT NULL | — | 所属单据；FK → documents.id ON DELETE RESTRICT |
| 4 | file_hash | char(64) NOT NULL | — | 关联 file_hash（回溯检索键） |
| 5 | client_id | unsigned bigint NOT NULL | — | 本次归属（无 FK） |
| 6 | period | char(7) NOT NULL | — | 本次账期 |
| 7 | action | varchar(20) NOT NULL | — | created/duplicate_hit/reassigned/deleted/restored |
| 8 | from_client_id | unsigned bigint nullable | null | 变更前客户（仅 reassigned / duplicate_hit 意图） |
| 9 | to_client_id | unsigned bigint nullable | null | 变更后客户 |
| 10 | uploaded_by | unsigned bigint NOT NULL | — | 操作人 member_id（无 FK） |
| 11 | source | varchar(20) NOT NULL | — | 渠道 |
| 12 | reason | varchar(255) nullable | null | reassigned 必填；其他 null |
| 13 | ip | varchar(45) nullable | null | IPv4/IPv6 |
| 14 | created_at | timestamp nullable | — | **无 updated_at、无软删** |

**Model 约束**：`DocumentUpload::const UPDATED_AT = null;` — 表没有 updated_at 列，不设这行 insert 时报 Unknown column。

**FK 策略**：只加 tenant_id / document_id 两个（RESTRICT）。client_id / from_client_id / to_client_id / uploaded_by 全部裸列——事件表是历史留档，客户可能已被软删或终止，加 RESTRICT 会让"删除客户"被历史事件挡住；操作人同理。

**4 个显式命名索引**：
- `idx_docuploads_tenant_hash(tenant_id, file_hash)` — 按票追溯主查询
- `idx_docuploads_document_id` — 单据详情时间线
- `idx_docuploads_tenant_created_at(tenant_id, created_at)` — 时间回溯
- `idx_docuploads_tenant_client(tenant_id, client_id)` — 按客户看"谁动过我的票"

---

## 已知限制

| 项 | 状态 | 说明 |
|---|---|---|
| 物理文件不删除（磁盘只增不减） | ✅ 已明确 | 软删不删文件；归档任务未做 |
| 无病毒扫描 | ❌ 不做 | 后端不校验文件内容，依赖前端信任 |
| 无图片压缩 | ❌ 不做 | 无 Imagick 扩展；HEIC 由前端转 JPG 后传 |
| 文档 AI 解析（结构化提取） | ❌ 待 Unit 05+ | extracted_data 等字段在文档表但未写入 fillable |
| Period 在归属变更时不变 | ✅ 已实现 | 不重算账期，否则历史对账口径被篡改 |
| duplicate_hit 不自动归属变更 | ✅ 已实现 | 只记录意图（from/to 双填），归属变更单独走 PUT 接口 |

---

## 测试覆盖

| 脚本 | 覆盖点 | 结果 |
|---|---|---|
| test-document-01 | 批量上传 + 列表（含软删重传→restored 回归） | 28 个断言 \| 28/28 |
| test-document-02 | 详情 + 软删（含事件时间线按 id 排序） | 19 个断言 \| 19/19 |
| test-document-03 | 归属变更（含 reason 必填 / 目标=当前 409+40004 / file_hash 不变） | 21 个断言 \| 21/21 |
| test-document-04 | 下载/预览（含 RFC 5987 中文名 / realpath 目录穿越防线） | 12 个断言 \| 12/12 |

**合计 80/80 全绿**。
