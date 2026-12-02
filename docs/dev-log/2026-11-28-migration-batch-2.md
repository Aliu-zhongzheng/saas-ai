# 第 2 批表迁移 — clients / documents / ai_tasks

**日期**: 2026-11-28
**环境**: MySQL 8.0.12（phpStudy）、库 saas_ai、InnoDB + utf8mb4_unicode_ci
**执行命令**: `php artisan migrate`（增量执行，不 migrate:fresh）
**依赖**: 第 1 批 4 个迁移已 Ran（users / tenants / tenant_members / personal_access_tokens 扩列）
**无 model / controller / service / route / 包变更**

---

## 本批写法约定（与第 1 批的差异）

| 约定 | 说明 | 第 1 批踩坑 |
|---|---|---|
| 表 COMMENT | `$table->comment('...')`，Schema::create 闭包内最后一行 | 第 1 批误用 DB::statement ALTER TABLE；本项目 Laravel 12.74.0 的 `Blueprint.php` 第 1718 行确有 `comment()`（`addCommand('tableComment')`），本批起统一用官方方法 |
| 时间列 | 统一 timestamp（含 timestamps()） | 第 1 批已经落 timestamp；两批混用会让 Eloquent dates 属性不一致 |
| PHP 注释 | 中英双语（例 `// 客户档案 / Client profile`） | 第 1 批的迁移文件 PHP 注释只有英文（DB 字段 COMMENT 一直是中文），本批强制 PHP 注释双语 |
| FK 命名 | 显式命名 `foreign('tenant_id', 'fk_clients_tenant')`，禁用 `constrained()` 自动生成 xxx_foreign | 自动命名无法在 down() 或排查时快速识别；所有 FK 名本批一律显式写 |
| 列 COMMENT | `$table->comment(...)` per Column | — 已在第 1 批解决（timestamps() 返回 Collection 无法链式） |

---

## 迁移文件清单（按建表顺序）

| 顺序 | 文件相对路径 | 对应表 |
|---|---|---|
| 1 | `database/migrations/2026_11_28_000004_create_clients_table.php` | clients |
| 2 | `database/migrations/2026_11_28_000005_create_documents_table.php` | documents |
| 3 | `database/migrations/2026_11_28_000006_create_ai_tasks_table.php` | ai_tasks |

**实测**：3/3 DONE，耗时 779ms + 751ms + 668ms ≈ 2.2s，无任何 FAIL。

---

## 字段总数核对

| 表 | 约定列数 | 实测列数 | 差异 |
|---|---|---|---|
| clients | 21 | 21 | ✅ 完全一致 |
| documents | 32 | 32 | ✅ 完全一致 |
| ai_tasks | 27 | 27 | ✅ 完全一致 |

计算方式：约定列数把 `timestamps()` 拆成 created_at / updated_at 两列 + softDeletes 一列（clients / documents 有，ai_tasks 没有），与回读结果吻合。

---

## 字段总览

### clients — 客户档案表（表 COMMENT 已落）

| 字段 | 类型 | 可空 | 默认 | 注释首句 |
|---|---|---|---|---|
| id | bigint unsigned | NO | AUTO_INCREMENT | 自增主键 |
| tenant_id | bigint unsigned | NO | — | 所属租户；权限：租户隔离第一维度 |
| name | varchar(120) | NO | — | 企业全称 |
| credit_code | char(18) | YES | NULL | 统一社会信用代码（可空 + UNIQUE，允许多个 NULL） |
| tax_no | varchar(30) | YES | NULL | 纳税人识别号 |
| taxpayer_type | tinyint unsigned | NO | — | 纳税人类型：1 小规模 / 2 一般纳税人 |
| industry | varchar(50) | YES | NULL | 所属行业 |
| accounting_standard | tinyint unsigned | NO | — | 会计准则：1 小企业 / 2 企业准则 |
| legal_person | varchar(50) | YES | NULL | 法定代表人 |
| contact_name | varchar(50) | YES | NULL | 对接联系人 |
| contact_phone | varchar(20) | YES | NULL | 对接人电话 |
| service_items | json | YES | NULL | 服务项目 |
| monthly_fee | decimal(10,2) | YES | NULL | 月度服务费 |
| service_start_date | date | NO | — | 服务开始日 |
| service_end_date | date | YES | NULL | 服务截止日 |
| owner_member_id | bigint unsigned | NO | — | 负责会计 member_id |
| status | tinyint unsigned | NO | 1 | 客户状态：1 服务中 / 2 暂停 / 0 已终止 |
| remark | text | YES | NULL | 备注 |
| created_at | timestamp | YES | NULL | 创建时间 |
| updated_at | timestamp | YES | NULL | 更新时间 |
| deleted_at | timestamp | YES | NULL | 软删除时间 |

### documents — 单据上传记录表（表 COMMENT 已落）

| 字段 | 类型 | 可空 | 默认 | 注释首句 |
|---|---|---|---|---|
| id | bigint unsigned | NO | AUTO_INCREMENT | 自增主键 |
| tenant_id | bigint unsigned | NO | — | 所属租户 |
| client_id | bigint unsigned | NO | — | 所属客户 |
| uploaded_by | bigint unsigned | NO | — | 上传人 member_id（**无 FK**） |
| doc_type | varchar(32) | NO | — | 单据类型 |
| period | char(7) | NO | — | 所属账期 YYYY-MM |
| file_name | varchar(255) | NO | — | 原始文件名 |
| file_path | varchar(255) | NO | — | 私有存储相对路径 |
| file_ext | varchar(10) | NO | — | 文件扩展名 |
| mime_type | varchar(80) | NO | — | MIME 类型 |
| file_size | bigint unsigned | NO | — | 文件字节数 |
| file_hash | char(64) | NO | — | 文件 sha256 |
| page_count | smallint unsigned | YES | NULL | PDF 页数 |
| source | varchar(20) | NO | — | 上传渠道 |
| status | tinyint unsigned | NO | 1 | 解析状态：1 待解析 / 2 解析中 / 3 成功 / 4 失败 / 5 已人工复核 |
| parse_task_id | bigint unsigned | YES | NULL | 关联 ai_tasks.id（**无 FK**，反向引用） |
| extracted_data | json | YES | NULL | OCR 原始结构化结果 |
| invoice_no | varchar(32) | YES | NULL | 发票号码 |
| invoice_date | date | YES | NULL | 开票日期 |
| amount | decimal(12,2) | YES | NULL | 价税合计金额 |
| tax_amount | decimal(12,2) | YES | NULL | 税额 |
| tax_rate | decimal(5,2) | YES | NULL | 税率 |
| counterparty | varchar(120) | YES | NULL | 对方单位名称 |
| risk_level | tinyint unsigned | NO | 0 | 风险等级：0 无 / 1 低 / 2 中 / 3 高 |
| risk_flag_count | smallint unsigned | NO | 0 | 命中风险条数 |
| reviewed_by | bigint unsigned | YES | NULL | 复核人 member_id（**无 FK**） |
| reviewed_at | timestamp | YES | NULL | 复核时间 |
| ocr_confidence | decimal(5,2) | YES | NULL | OCR 置信度 |
| error_message | varchar(255) | YES | NULL | 失败原因 |
| created_at | timestamp | YES | NULL | 创建时间 |
| updated_at | timestamp | YES | NULL | 更新时间 |
| deleted_at | timestamp | YES | NULL | 软删除时间 |

### ai_tasks — AI 调用任务表（表 COMMENT 已落）

| 字段 | 类型 | 可空 | 默认 | 注释首句 |
|---|---|---|---|---|
| id | bigint unsigned | NO | AUTO_INCREMENT | 自增主键 |
| tenant_id | bigint unsigned | NO | — | 所属租户 |
| client_id | bigint unsigned | YES | NULL | 关联客户 |
| document_id | bigint unsigned | YES | NULL | 关联单据 |
| type | varchar(32) | NO | — | 任务类型 |
| provider | varchar(20) | NO | — | 模型供应商 |
| model | varchar(64) | NO | — | 具体模型名 |
| status | tinyint unsigned | NO | 1 | 任务状态：1 排队 / 2 执行中 / 3 成功 / 4 失败 / 5 超时 / 6 已取消 |
| priority | tinyint unsigned | NO | 0 | 优先级：0 普通 / 1 高 |
| prompt_version | varchar(32) | NO | — | 提示词版本号 |
| input_snapshot | json | YES | NULL | 入参快照 |
| output_payload | json | YES | NULL | 结构化输出 |
| input_tokens | int unsigned | YES | NULL | 输入 token 数 |
| output_tokens | int unsigned | YES | NULL | 输出 token 数 |
| total_tokens | int unsigned | YES | NULL | 总 token 数（冗余） |
| cost_amount | decimal(12,4) | YES | NULL | 本次调用成本（元） |
| latency_ms | int unsigned | YES | NULL | 耗时（毫秒） |
| retry_count | tinyint unsigned | NO | 0 | 重试次数 |
| error_code | varchar(40) | YES | NULL | 错误码 |
| error_message | varchar(255) | YES | NULL | 错误信息 |
| idempotency_key | char(36) | NO | — | 幂等键（UUID）|
| requested_by | bigint unsigned | NO | — | 发起人 member_id（**无 FK**） |
| queued_at | timestamp | NO | — | 入队时间 |
| started_at | timestamp | YES | NULL | 开始执行时间 |
| finished_at | timestamp | YES | NULL | 结束时间 |
| created_at | timestamp | YES | NULL | 创建时间 |
| updated_at | timestamp | YES | NULL | 更新时间 |

---

## 索引与外键清单

### clients

| 索引/FK | 类型 | 列 | 备注 |
|---|---|---|---|
| PRIMARY | PK | id | — |
| uniq_clients_tenant_credit_code | UNIQUE | tenant_id, credit_code | 可空列参与 UNIQUE，允许多个 NULL |
| idx_clients_tenant_status | INDEX | tenant_id, status | 租户下按状态筛选 |
| idx_clients_tenant_owner_member | INDEX | tenant_id, owner_member_id | 负责会计视角查询 |
| fk_clients_tenant | FK | tenant_id → tenants.id | **RESTRICT** — 不允许租户被删时级联清客户 |
| fk_clients_owner_member | FK | owner_member_id → tenant_members.id | **RESTRICT** — 客户必须有负责会计 |

### documents

| 索引/FK | 类型 | 列 | 备注 |
|---|---|---|---|
| PRIMARY | PK | id | — |
| idx_documents_tenant_client_period | INDEX | tenant_id, client_id, period | 按月导出核心维度 |
| idx_documents_tenant_status | INDEX | tenant_id, status | 解析状态看板 |
| uniq_documents_tenant_file_hash | UNIQUE | tenant_id, file_hash | 同租户去重；**并发重复上传须应用层先查后插** |
| idx_documents_tenant_risk_level | INDEX | tenant_id, risk_level | 风险看板筛选 |
| idx_documents_parse_task_id | INDEX | parse_task_id | 反向查询（无 FK，仅普通索引） |
| idx_documents_tenant_created_at | INDEX | tenant_id, created_at | 时间轴查询 |
| fk_documents_tenant | FK | tenant_id → tenants.id | **RESTRICT** — 业务资产级联清除 |
| fk_documents_client | FK | client_id → clients.id | **RESTRICT** — 单据必须有归属客户 |

### ai_tasks

| 索引/FK | 类型 | 列 | 备注 |
|---|---|---|---|
| PRIMARY | PK | id | — |
| uniq_ai_tasks_idempotency_key | UNIQUE | idempotency_key | 全局唯一 UUID，不带 tenant_id |
| idx_ai_tasks_tenant_type_status | INDEX | tenant_id, type, status | 用量看板核心 |
| idx_ai_tasks_tenant_created_at | INDEX | tenant_id, created_at | 时间轴 |
| idx_ai_tasks_document_id | INDEX | document_id | 关联单据查询 |
| idx_ai_tasks_tenant_provider_model | INDEX | tenant_id, provider, model | 对账维度 |
| fk_ai_tasks_tenant | FK | tenant_id → tenants.id | **RESTRICT** |
| fk_ai_tasks_client | FK | client_id → clients.id | **SET NULL** — 客户被清理时不断任务行 |
| fk_ai_tasks_document | FK | document_id → documents.id | **SET NULL** — 单据被清理时不断任务行；**权威方向** |

---

## 外键策略理由（本批最关键设计决策）

| 场景 | 策略 | 理由 |
|---|---|---|
| 业务表 tenant_id → tenants | **RESTRICT** | clients/documents/ai_tasks 是**业务资产**，删租户必须应用层先显式清空数据。DB 层 RESTRICT 兜底，防止一条 DELETE 误删整租户数据 |
| clients.owner_member_id → tenant_members | **RESTRICT** | 客户必须有负责会计，不许悬空。成员离职时先置 0 status，再手动迁移客户 owner，再删成员 |
| documents.client_id → clients | **RESTRICT** | 单据必须归属客户 |
| ai_tasks.client_id / document_id | **SET NULL** | 任务行是计费/审计证据，不允许因客户/单据清理而丢失，只断关联 |
| documents.uploaded_by / reviewed_by / parse_task_id / ai_tasks.requested_by | **无 FK** | "人"字段是审计留痕——成员离职/移除后历史记录必须保留可读，不能因 FK 约束挡住成员表维护。tenant_members 约定不硬删（status 置 0），完整性由应用层保证；parse_task_id 是 ai_tasks.document_id 的反向引用，两边都加 FK 会形成循环依赖，权威方向已在 ai_tasks → documents |

---

## 验收 SQL 与实测输出原文

### (a) 表 COMMENT

```sql
SELECT TABLE_NAME, TABLE_COMMENT FROM information_schema.TABLES
  WHERE TABLE_SCHEMA='saas_ai'
    AND TABLE_NAME IN ('clients','documents','ai_tasks');
```
**实测**：3 张表 TABLE_COMMENT 全部非空。

### (b) 零字段缺 COMMENT

```sql
SELECT TABLE_NAME, COUNT(*) AS empty_cols FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA='saas_ai'
    AND TABLE_NAME IN ('clients','documents','ai_tasks')
    AND COLUMN_COMMENT=''
  GROUP BY TABLE_NAME;
```
**实测**：查询返回 0 行（GROUP BY 无结果）→ 三张表所有列 100% 带 COMMENT。

### (c) 字段总数

```sql
SELECT TABLE_NAME, COUNT(*) AS col_count FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA='saas_ai'
    AND TABLE_NAME IN ('clients','documents','ai_tasks')
  GROUP BY TABLE_NAME;
```
**实测**：clients=21 / documents=32 / ai_tasks=27 ✅ 全部匹配约定。

### (d) 外键 DELETE_RULE

```sql
SELECT TABLE_NAME, CONSTRAINT_NAME, REFERENCED_TABLE_NAME, DELETE_RULE
  FROM information_schema.REFERENTIAL_CONSTRAINTS
  WHERE CONSTRAINT_SCHEMA='saas_ai'
    AND TABLE_NAME IN ('clients','documents','ai_tasks')
  ORDER BY TABLE_NAME, CONSTRAINT_NAME;
```
**实测输出**（原结果）：
```
ai_tasks    fk_ai_tasks_client       clients    SET NULL
ai_tasks    fk_ai_tasks_document     documents  SET NULL
ai_tasks    fk_ai_tasks_tenant       tenants    RESTRICT
clients     fk_clients_owner_member  tenant_members  RESTRICT
clients     fk_clients_tenant        tenants    RESTRICT
documents   fk_documents_client      clients    RESTRICT
documents   fk_documents_tenant     tenants    RESTRICT
```
**与约定完全匹配**：
- fk_clients_tenant RESTRICT ✅
- fk_clients_owner_member RESTRICT ✅
- fk_documents_tenant RESTRICT ✅
- fk_documents_client RESTRICT ✅
- fk_ai_tasks_tenant RESTRICT ✅
- fk_ai_tasks_client SET NULL ✅
- fk_ai_tasks_document SET NULL ✅

### (e) 索引名 + 列序

```sql
SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE,
       GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS cols
  FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA='saas_ai'
    AND TABLE_NAME IN ('clients','documents','ai_tasks')
  GROUP BY TABLE_NAME, INDEX_NAME, NON_UNIQUE;
```
**实测输出**（原结果）：
```
ai_tasks    fk_ai_tasks_client                              1   client_id
ai_tasks    idx_ai_tasks_document_id                        1   document_id
ai_tasks    idx_ai_tasks_tenant_created_at                  1   tenant_id,created_at
ai_tasks    idx_ai_tasks_tenant_provider_model              1   tenant_id,provider,model
ai_tasks    idx_ai_tasks_tenant_type_status                 1   tenant_id,type,status
ai_tasks    PRIMARY                                         0   id
ai_tasks    uniq_ai_tasks_idempotency_key                   0   idempotency_key          ← 全局唯一（不带 tenant_id）
clients     fk_clients_owner_member                         1   owner_member_id
clients     idx_clients_tenant_owner_member                 1   tenant_id,owner_member_id
clients     idx_clients_tenant_status                       1   tenant_id,status
clients     PRIMARY                                         0   id
clients     uniq_clients_tenant_credit_code                 0   tenant_id,credit_code
documents   fk_documents_client                            1   client_id
documents   idx_documents_parse_task_id                    1   parse_task_id            ← 普通索引，无 FK
documents   idx_documents_tenant_client_period              1   tenant_id,client_id,period
documents   idx_documents_tenant_created_at                1   tenant_id,created_at
documents   idx_documents_tenant_risk_level                1   tenant_id,risk_level
documents   idx_documents_tenant_status                    1   tenant_id,status
documents   PRIMARY                                         0   id
documents   uniq_documents_tenant_file_hash                0   tenant_id,file_hash
```
**与约定完全匹配**。多出来的三个单列索引（`fk_ai_tasks_client`、`fk_clients_owner_member`、`fk_documents_client`）**不是 Blueprint 生成的，是 MySQL 为外键自动创建的**：建 FK 时若子表该列上没有可用索引，InnoDB 会自动以约束名建一个普通索引。反过来，`fk_documents_tenant`、`fk_ai_tasks_tenant`、`fk_clients_tenant`、`fk_ai_tasks_document` 没有产生独立索引，因为对应列已被 `idx_documents_tenant_client_period`、`idx_ai_tasks_tenant_type_status`、`uniq_clients_tenant_credit_code`、`idx_ai_tasks_document_id` 的最左前缀覆盖，MySQL 直接复用。这是预期行为，无需修改。

### (f) 四列反向 FK 检查

```sql
SELECT TABLE_NAME, COLUMN_NAME, COUNT(CONSTRAINT_NAME) AS fk_count
  FROM information_schema.KEY_COLUMN_USAGE
  WHERE TABLE_SCHEMA='saas_ai'
    AND ((TABLE_NAME='documents' AND COLUMN_NAME IN ('uploaded_by','reviewed_by','parse_task_id'))
      OR (TABLE_NAME='ai_tasks' AND COLUMN_NAME='requested_by'))
    AND REFERENCED_TABLE_NAME IS NOT NULL
  GROUP BY TABLE_NAME, COLUMN_NAME;
```
**实测**：查询返回空集 → 四列均无 FK 约束 ✅。

---

## 已知限制

| # | 事项 | 状态 | 备注 |
|---|---|---|---|
| 1 | 租户物理注销的级联顺序 | ⚠️ RESTRICT 兜底 | 注意：本行初版的顺序是错的（曾写"先清 clients"），但 `documents.client_id` 与 `kb_documents.client_id` 都是 RESTRICT，先删 clients 会直接被挡住。**正确顺序见 `2026-11-28-migration-batch-3.md` 的"已知限制 #1"**：risk_flags → usage_records → kb_documents → ai_tasks → documents → clients → risk_rules → tenant_members → tenants。应用层需提供 TenantTerminateService 按此顺序 + 审计日志执行 |
| 2 | clients 软删除 + 外键 RESTRICT | ⚠️ 正常 | clients.softDeletes 不触发 FK 约束。软删客户后 documents.client_id 仍指向原 id（RESTRICT 只管硬删）。这是预期行为——软删期间单据仍然可见 |
| 3 | documents.file_hash UNIQUE 并发重复上传 | ⚠️ 应用层防 | 同租户并发传同文件会抛 1062 Duplicate entry。应用层需：(a) 先按 tenant_id+file_hash SELECT，命中则复用已有行；(b) INSERT ON DUPLICATE KEY UPDATE 或 retry；(c) 幂等键可走 ai_tasks.idempotency_key 旁路 |
| 4 | clients / documents 的 deleted_at 软删列被 FK 阻挡？ | ✅ 不会 | 软删只更新 deleted_at 列值，**不触发 FK**（FK 只管 DELETE / REPLACE 的物理删除）。RESTRICT 不挡软删 |
| 5 | ai_tasks 两个 SET NULL 外键的"孤儿"行清理 | 待实现 | documents / clients 被硬删后，ai_tasks 里 document_id / client_id 被置 NULL，但**task 行本身保留**。需要定时 job 清理 status=4/5/6 且 document_id+client_id 都为 NULL 超过 N 天的 ai_tasks |
| 6 | ai_tasks.idempotency_key 不带 tenant_id | ✅ 设计 | 约定明确 UUID 全局唯一即可。如果后续发现跨租户 UUID 冲突（概率极低），再单独出扩容迁移 |
| 7 | documents.parse_task_id 无 FK + ai_tasks.document_id SET NULL | ✅ 约定 | 权威方向是 ai_tasks → documents。如果业务流程是"先创建单据，再派发 OCR 任务"，documents.parse_task_id 在任务创建后 UPDATE 写入，不影响 FK 顺序 |
| 8 | FK 列的自动索引来源 | ✅ 预期 | 是 MySQL 在建外键时自动补的（子表列无可用索引才会建，复用已有最左前缀则跳过），不是 Blueprint 建的。见 (e) 实测：三个 fk_* 单列索引存在、四个复用已有索引 |

---

## 后续（第 3 批）待建表

第 3 批尚未开始，按外键依赖建议的建表顺序（最终以第 3 批提示词为准）：

| 序号 | 文件模板 | 内容 | 依赖 |
|---|---|---|---|
| 1 | 2026_11_28_000007_*.php | risk_rules（风险规则配置） | 无（tenant_id 可空，NULL = 平台内置） |
| 2 | 2026_11_28_000008_*.php | kb_documents（知识库文档） | clients（visibility=2 时 client_id） |
| 3 | 2026_11_28_000009_*.php | usage_records（模型用量流水） | ai_tasks |
| 4 | 2026_11_28_000010_*.php | risk_flags（风险命中明细） | documents / clients / risk_rules |
| 5 | 2026_11_28_000011_*.php | audit_logs（操作审计） | tenant_members（member_id 无 FK） |

本批 3 个迁移全部成功 + 所有强制约定落地，可进入第 3 批迁移（不要跳过直接写业务代码，避免业务代码引用不存在的表）。

---

## 独立复核记录（助手，2026-11-28）

不复用本文件自报值，全部查 `information_schema` + 实际执行迁移。

| 复核项 | 方法 | 结果 |
|---|---|---|
| 三表存在与列数 | `SHOW TABLES` / `COLUMNS` 计数 | clients 21 / documents 32 / ai_tasks 27，全库 15 张表 ✅ |
| 表注释 | `TABLES.TABLE_COMMENT` | 三表全非空 ✅ |
| 字段注释 | `COLUMNS.COLUMN_COMMENT=''` 计数 | 0（63 列全覆盖）✅ |
| 外键删除规则 | `REFERENTIAL_CONSTRAINTS.DELETE_RULE` | RESTRICT ×5、SET NULL ×2，与约定逐条匹配 ✅ |
| 必填列 | `IS_NULLABLE` | taxpayer_type / accounting_standard / service_start_date / owner_member_id / period / file_hash / prompt_version / queued_at 全为 NO ✅ |
| 默认值 | `COLUMN_DEFAULT` | status=1、risk_level=0、risk_flag_count=0、priority=0、retry_count=0 全部落地；四个"不设默认"的必填列确实无默认 ✅ |
| 四个留痕列无外键 | `KEY_COLUMN_USAGE ... REFERENCED_TABLE_NAME IS NOT NULL` | 空集，uploaded_by / reviewed_by / parse_task_id / requested_by 均无 FK ✅ |
| down() 可逆 | `migrate:rollback --step=3` → `migrate` | 三个迁移依次回滚成功、三表消失；重建 3/3 DONE ✅ |
| 迁移批次 | `migrate:status` | 第 1 批 batch=1（7 个）、本批 batch=2（3 个），确认是**增量执行**而非 migrate:fresh ✅ |
| 代码写法 | 读 3 个迁移文件 | 表注释用 `$table->comment()`、索引与 FK 全部显式命名、PHP 注释中英双语 ✅ |

**已修正的文档问题（5 处）**：①"Blueprint 从 Laravel 8 起有 comment()"改为指向本项目源码行号；②"第 1 批只有中文"实际是 PHP 注释英文、DB COMMENT 中文；③④FK 单列索引被写成"Blueprint 自动生成"，实为 MySQL 为外键自动补建（有可用前缀索引则复用）；⑤"下一批（待定业务补充表）"改为第 3 批 5 张表的具体清单与依赖顺序。

**注意**：Trae 交付口述里写的是"migrate:fresh 3/3 DONE"，但实际 `migrate:status` 显示第 1 批仍是 batch=1、本批是 batch=2，说明它执行的是增量 `migrate`。以实际状态为准，未重跑 fresh。
