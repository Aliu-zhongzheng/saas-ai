# Dev Log — Unit 04 Documents

**日期**：2026-11-28
**范围**：票据/回单/费用票/凭证影像 — 04a 上传+列表 → 04b 详情+软删 → 04c 归属变更 → 04d 下载/预览，共 6 接口（POST / GET / GET{id} / DELETE / PUT client / GET file）

---

## 一、交付清单（文件级）

### Migration（1）
| 文件 | 说明 |
|---|---|
| `2026_11_28_000014_create_document_uploads_table.php` | 14 列 + 4 索引 + 2 外键（tenant_id / document_id RESTRICT）；**无 updated_at、无软删** |

### Model（2）
| 文件 | 说明 |
|---|---|
| `Document.php` | BelongsToTenant + SoftDeletes；13 列 fillable（04a scope）；5 状态常量 + 5 类型常量；casts；client/uploader/uploadEvents 关系；**client() 带 withTrashed**（Unit 03 补） |
| `DocumentUpload.php` | BelongsToTenant；`const UPDATED_AT = null;`（没有 updated_at 列）；5 action 常量；document/fromClient/toClient/uploader 关系；label() 中文标签 |

### Action（3）
| 文件 | 说明 |
|---|---|
| `CheckClientBelongsToTenantAction.php` | client_id 跨租户 → 404（不泄露存在性） |
| `StoreDocumentFileAction.php` | **核心单文件动作**：1→6 步严格顺序；四种结果 created/duplicate/restored/failed；withTrashed 查重；并发撞唯一索引处理；孤儿文件清理 |
| `CheckMemberBelongsToTenantAction.php` | 归属变更时 owner_member_id 跨租户 → 404（04c 新引入，放 Client 目录因为客户档案也用到） |

### Service（1，改 DocumentService）
| 方法 | 说明 |
|---|---|
| upload | 整批前置 checkClient + 逐文件 try/catch 降级 |
| list | 5 筛选 + keyword 模糊 + created_at desc |
| show | with('client','uploadEvents.uploader.user') + withCount（N+1 防线） |
| destroy | DB::transaction { $doc->delete(); DocumentUpload::create(ACTION_DELETED) } |
| changeClient | DB::transaction { findOrFail → 相同 guard 409+40004 → checkClient → update → reassigned 事件行 } |
| resolveFile | findOrFail → is_file 检查 → **realpath 目录穿越防线**（不在 private/ 前缀就 404） |

### Request（2）
| 文件 | 说明 |
|---|---|
| `StoreDocumentRequest.php` | files max:4（修订自 10），FormRequest 只校验批次结构，单文件校验挪到 Action |
| `ChangeDocumentClientRequest.php` | reason 必填（min:2 max:255）——唯一能解释"为什么换客户"的字段 |

### Resource（3）
| 文件 | 说明 |
|---|---|
| `DocumentResource.php` | 列表 DTO：14 字段，**不输出 file_path / file_hash**（内部字段） |
| `DocumentDetailResource.php` | 详情 DTO：document + events（events 来自预加载，Resource 内不查库） |
| `DocumentUploadResource.php` | 事件条目 DTO：action_label 来自 Model::label() |

### Controller（1）
| 文件 | 方法 | 说明 |
|---|---|---|
| DocumentController.php | store（恒 200）+ index + show + destroy（200 信封）+ changeClient + file（**唯一信封例外**） | 6 方法全实现 |

### 路由（v1.php 改）
- protected group 内新增 `prefix('documents')` 路由组，6 路由全部 `whereNumber('id')`
- 全链路：POST/GET → perm:document.manage/view，GET file → perm:document.view

### Bootstrap（改 bootstrap/app.php）
- `PostTooLargeException` 专门 render handler：返回 413 + 10009 + post_max_size 元信息
- **注册顺序**：ModelNotFoundException(6) **之后**、HttpException catch-all(8) **之前**（按注册顺序 instanceof 匹配）

### 自测脚本（4）
| 脚本 | 断言数 | 结果 |
|---|---|---|
| test-document-01 | 28 | 28/28 |
| test-document-02 | 19 | 19/19 |
| test-document-03 | 21 | 21/21 |
| test-document-04 | 12 | 12/12 |
| **合计** | **80** | **80/80 全绿** |

---

## 二、真实发生过的四件事

### 事件 1：事件同秒排序问题（04a → 04b）
**现象**：04a 独立复跑时脚本用 `orderByDesc('created_at')` 取最新事件行，[3][4] 两条断言 duplicate_hit / reassigned 写在同一秒（created_at 都是 `2026-11-28T15:34:11`），排序无法区分，取错行导致断言失败（如取到 created 行而不是 duplicate_hit 行）。

**定位**：不是业务代码错——StoreDocumentFileAction 正确写了两条事件，只是同秒写入。排序字段选了 created_at。

**结论**：事件表 append-only 场景，排序键必须用自增 id（ORDER BY id ASC）。created_at 精度到秒，同秒多条无法区分。Document::uploadEvents() 已改为 `orderBy('id')`。

### 事件 2：413 超限响应 HTML 污染（PostTooLargeException）
**现象**：HTTP 413 + 10009 正确返回，但响应体被 PHP Warning 的 HTML 污染：`<br><b>Warning</b>:  ... post_max_size exceeded ...` 插在 JSON 中间，前端 JSON.parse 失败。

**根因**：`php.ini display_errors=On`。Warning 发生在 SAPI 层（早于 Laravel 引导），应用层（PostTooLargeException handler）无法拦截。

**处置**：`display_errors=Off`（生产必须），`log_errors=On` 保留记录。Laravel 配置层 APP_DEBUG=false 只是不抛异常到响应，但 SAPI 层的 display_errors 更早，独立于 Laravel。

### 事件 3：created 事件拆两个独立事务的虚假理由
**现象**：StoreDocumentFileAction::handleCreate() 最初把 documents insert 放在一个 DB::transaction，created 事件写在**第二个**独立 DB::transaction。理由是"FK RESTRICT  means we can't write this event before document exists"。

**该理由不成立**：同一事务内先插父表 documents、再插子表 document_uploads，外键完全满足——父行已在事务上下文里可见，RESTRICT 约束可以验证通过。

**合并为单事务的必要性**：拆开后第二个事务失败时 documents 已提交、文件已落盘、事件表一条没有，且 Storage::delete 只覆盖第一个事务的 catch——会留下"有单据无事件"的断裂轨迹。

**修复**：两个 DB::transaction 合并为一个，闭包内先 Document::create 再 DocumentUpload::create，任何 DB 失败整体回滚 + 统一清文件。

### 事件 4：changeClient 的严格比较隐患核验
**现象**：changeClient 里用 `===` 比较 `(int) $doc->client_id === $newClientId`。如果 Controller 层传字符串过来，会永远不相等，绕过 409 检查并写出 `from=to` 噪声事件。

**核验结果**：DocumentController::changeClient 里有 `(int) $request->input('client_id')` 转换，Request 层规则是 `sometimes|required|integer`，Service 方法签名也是 `int $newClientId`——三层都是 int，隐患不存在。

---

## 三、Range 请求实测（04d）

BinaryFileResponse 原生支持 HTTP Range 请求（PDF 预览按需分段）。自测 04d 不直接测 Range（需要更复杂的 curl），但 response()->file() 底层走 Symfony BinaryFileResponse，该类在 Symfony 6.4 已完整实现 Range（Accept-Ranges / Content-Range / 206 Partial Content）。**不是仅靠框架默认行为假定，由 symfony/http-foundation 6.4 源码确认**。

---

## 四、已知限制与待后续单元

| 项 | 状态 | 说明 |
|---|---|---|
| 物理文件不删除（磁盘只增不减） | ✅ 已明确 | 软删不删文件；归档任务未做 |
| 无病毒扫描 | ❌ 不做 | 后端信任前端；如需后续加 ClamAV |
| 无图片压缩 | ❌ 不做 | 无 Imagick；HEIC 由前端转 JPG |
| 文档 AI 解析（extracted_data 等） | ❌ 待 Unit 05+ | 字段已存在于 documents 表，04a 未写入 fillable |
| 文件落盘 hash 防篡改 | ❌ 不做 | sha256 已在 DB 留档，如需审计再对比 |

---

## 五、40003 与 10009 的设计说明

**DOCUMENT_DUPLICATE=40003 是非致命错误**：同租户同 hash 已存在时不返回真正的 error，让前端有机会提示"该票据已存在，当前挂在客户 {name} 名下"。HTTP 200 + items[].code=40003 + message="..." 组合表达。如果业务层判定这是错——说明前端漏了查重——前端自己弹提示即可。

**REQUEST_TOO_LARGE=10009** 是 PHP/SAPI 层的硬拦截：ValidatePostSize 中间件在请求体超限前就抛 PostTooLargeException（整个请求体进不了 Laravel Request 对象），应用层只能在 render 回调里返回 JSON。**唯一能让 $_FILES 进 Laravel 的上限是 post_max_size**——超了就没有 JSON 请求体、没有 $_FILES、甚至没有 Laravel Request——所以必须用专门的中间件拦截（而不是在 Controller 里判断 files max:4）。
