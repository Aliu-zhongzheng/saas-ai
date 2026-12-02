# Dev Log — Unit 03 Client Archive

**日期**：2026-11-28
**范围**：客户档案 — 最小版（POST+GET）→ 软删补丁（withTrashed）→ 完整版（详情/编辑/软删/恢复），共 6 接口

---

## 一、交付清单（文件级）

### Action（2）
| 文件 | 说明 |
|---|---|
| `CheckCreditCodeUniqueAction.php` | 三次演进：初版 `exists()`（漏判软删）→ 加 `withTrashed()`（Unit 03 补丁）→ 加第三参 `?excludeClientId`（完整版 update 路径排除自身） |
| `CheckMemberBelongsToTenantAction.php` | **新增**：编辑 owner_member_id 时校验负责人属于本租户；跨租户一律 404 |

### Model（1，改 Client.php）
| 文件 | 说明 |
|---|---|
| `Client.php` | 新增 `documents()` HasMany 关系（withCount 用）；已带 BelongsToTenant + SoftDeletes |

### Model（1，改 Document.php）
| 文件 | 说明 |
|---|---|
| `Document.php` | `client()` 关系加 `->withTrashed()` — 客户软删后单据仍显示客户名（★ 关键设计） |

### Service（1）
| 文件 | 说明 |
|---|---|
| `ClientService.php` | 新增 4 方法：show（withCount documents）+ update（部分更新语义 + 日期交叉校验 + excludeClientId）+ destroy（仅软删，不级联）+ restore（带非 trashed guard 409） |

### Request（1）
| 文件 | 说明 |
|---|---|
| `UpdateClientRequest.php` | 全字段 sometimes（部分更新）；不加 after_or_equal（Service 层做交叉校验）；status / owner_member_id 新增 |

### Resource（1）
| 文件 | 说明 |
|---|---|
| `ClientDetailResource.php` | 详情专用：含 document_count / owner_name / updated_at；列表仍用 ClientResource 保持精简 |

### Controller + 路由（改 ClientController + v1.php）
- ClientController 新增 show / update / destroy / restore 四个方法，全部 200+信封
- v1.php clients 路由组追加 4 路由，全部 `whereNumber('id')`

---

## 二、三次演进的关键节点

### 2.1 Unit 03 最小版（已完成，13/13）
- POST /clients（Create + CheckQuota + CheckCreditCodeUnique）
- GET /clients（列表 + 筛选 + 分页）
- CheckCreditCodeUniqueAction 的 `exists()` 未带 withTrashed → **漏掉了软删行的唯一索引位**

### 2.2 Unit 03 补丁（软删漏判修复）
**问题**：`uniq_clients_tenant_credit_code(tenant_id, credit_code)` 不含 deleted_at，软删行仍占索引位。CheckCreditCodeUniqueAction 用 `Client::where(...)->exists()`（SoftDeletes 默认排除软删）→ 软删客户后建同码客户会 1062 → 500。

**改法**（1 处，2 行）：
- 条件追加 `Client::withTrashed()`
- docblock 写明"软删行一直占着唯一索引位"

**验证**（test-client-01 新增第 7 条）：先软删再建同码 → 409 + 30001，不是 500。

### 2.3 Unit 03 完整版（详情+编辑+软删+恢复，30/30）
两个关键风险点：

**★ excludeClientId**：PUT 编辑 credit_code 时，若原样传回当前值，不加 excludeClientId 会误判"已存在"409 —— 把当前行从查重范围里排除。create 路径第三参默认 null，行为不变。

**★ Document::client()->withTrashed()**：软删客户后，其 documents 行全部保留，但 Document::client() 默认带 SoftDeletes scope → 关联不到已软删的 Client → DocumentResource 的 client_name 变 null → 前端看到一堆"无主票据"。加 `->withTrashed()` 保证软删客户的单据仍能显示客户名。

---

## 三、测试结果

| 脚本 | 断言数 | 结果 | 覆盖关键风险点 |
|---|---|---|---|
| test-client-01 | 13 | 13/13 | 配额 20002 / credit_code 重复 30001 / 软删后同码 409 / 跨租户 404 / viewer 403 |
| test-client-02 | 30 | 30/30 | 部分更新语义 / **excludeClientId 排除自身** / owner_member_id 跨租户 404 / end < start / 软删不级联单据 / **软删后单据 client_name 非空 withTrashed** / restore 未删 409 |
| test-document-01 | 28 | 28/28 | 零回归（Document::client() 改动） |
| test-document-02 | 19 | 19/19 | 零回归 |

本单元直接相关回归 90/90（client-01 13 + client-02 30 + document-01 28 + document-02 19）；
全量 6 脚本另跑一次 123/123，含 document-03 21 与 document-04 12。

---

## 四、过程中发现的真实问题

### 问题 1：CheckCreditCodeUniqueAction 的两次演进
- 最小版：`exists()` 无 withTrashed → 漏判软删行 → 1062 → 500
- 补丁：加 `withTrashed()` → 修了软删重建，但编辑时原样传回 code 会误判
- 完整版：加第三参 `?excludeClientId` → create 传 null 查全局，update 传当前 id 排除自身

### 问题 2：测试脚本 SoftDeletes scope 的坑
test-client-02 里用 `DB::table('clients')->where('id',$cid)->whereNotNull('deleted_at')->exists()` 查软删状态 — **Query Builder 绕过了 Eloquent SoftDeletes scope**，所以即便表里真有 deleted_at，Model 层 findOrFail 还是找不到（会被 scope 过滤掉返回 null）。这个"绕过 scope 查 DB"是正确做法——Eloquent 用 Model::findOrFail 测，DB::table 直接查表测。

### 问题 3：tenant_members 表结构记忆偏差
写 test-client-02 时直接 insert 了 `removed_at` 字段（以为有），SQL 报 Unknown column。查迁移 000002 发现实际结构是 `status tinyint default 1`（1=在职 / 0=已移除），没有 removed_at。**教训**：不要凭记忆写测试脚本里的 DB::table insert，先 grep 迁移文件确认真实字段。

---

## 五、未做 / 待后续单元

- 客户档案导出 CSV → 待 export 单元
- 客户名下单据数实时缓存 → 直接 withCount，不做缓存
- credit_code 为空时的唯一校验 → CheckCreditCodeUniqueAction 对 null 直接 return（多个空值合法）
