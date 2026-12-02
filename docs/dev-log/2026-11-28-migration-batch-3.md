# 第 3 批表迁移 — risk_rules / kb_documents / usage_records / risk_flags / audit_logs

**日期**: 2026-11-28
**环境**: MySQL 8.0.12、库 saas_ai、InnoDB + utf8mb4_unicode_ci
**执行命令**: `php artisan migrate`（增量执行，未 migrate:fresh）
**依赖**: 第 1 批（7 个）与第 2 批（3 个）均已 Ran
**无 model / controller / service / route / 包变更**

---

## 本批三个例外（强制理解）

| # | 例外 | 说明 |
|---|---|---|
| 1 | **risk_rules.tenant_id 可空** | 全项目唯一允许租户字段为空的业务表。NULL = 平台内置规则，对所有租户生效。外键仍要建（tenant_id → tenants RESTRICT），MySQL 对 NULL 值不做 FK 校验，内置规则的 NULL 不会被约束挡住 |
| 2 | **audit_logs 零外键** | 合规留存表，数据量大 + 要按月分区/冷热归档/跨库搬迁。外键会让这些 DDL 受阻。tenant_id 由 ResolveTenant 中间件强制填充，完整性靠应用层。反向验收必须 audit_fk_count=0 |
| 3 | **usage_records 与 audit_logs 无 updated_at / deleted_at** | 两张都是只追加表（append-only）：usage_records 是计费事实表，audit_logs 是操作审计表——都不修改、不软删。用手写单列 `$table->timestamp('created_at')->nullable(false)` |

---

## 迁移文件清单与建表顺序

| 顺序 | 文件相对路径 | 表 | 依赖（同批） |
|---|---|---|---|
| 1 | `database/migrations/2026_11_28_000007_create_risk_rules_table.php` | risk_rules | 无 |
| 2 | `database/migrations/2026_11_28_000008_create_kb_documents_table.php` | kb_documents | 无（依赖 batch=2 clients） |
| 3 | `database/migrations/2026_11_28_000009_create_usage_records_table.php` | usage_records | 无（依赖 batch=2 ai_tasks） |
| 4 | `database/migrations/2026_11_28_000010_create_risk_flags_table.php` | risk_flags | **依赖** risk_rules（rule_id FK）、documents、clients |
| 5 | `database/migrations/2026_11_28_000011_create_audit_logs_table.php` | audit_logs | 无 |

**实测**：5/5 DONE，总耗时 ~2.9s（325ms + 625ms + 786ms + 1s + 124ms），无 FAIL。

---

## 字段总数核对

| 表 | 约定列数 | 实测列数 | 差异 |
|---|---|---|---|
| risk_rules | 21 | 21 | ✅ |
| kb_documents | 21 | 21 | ✅ |
| usage_records | 18 | 18 | ✅（手写 created_at，无 updated_at/deleted_at） |
| risk_flags | 16 | 16 | ✅ |
| audit_logs | 11 | 11 | ✅（手写 created_at，无 updated_at/deleted_at） |

---

## 字段总览

### risk_rules — 风险规则配置表（表 COMMENT 已落）

| 字段 | 类型 | 可空 | 默认 | 注释首句 |
|---|---|---|---|---|
| id | bigint unsigned | NO | AUTO_INCREMENT | 自增主键 |
| **tenant_id** | bigint unsigned | **YES** | NULL | **例外 1：可空，NULL = 平台内置规则** |
| code | varchar(50) | NO | — | 规则编码（全局唯一） |
| name | varchar(100) | NO | — | 规则名称 |
| category | varchar(32) | NO | — | 规则类别 |
| scope | tinyint unsigned | NO | — | 判定范围：1 单据 / 2 客户 / 3 期间 |
| match_type | tinyint unsigned | NO | — | 匹配方式：1 关键词 / 2 正则 / 3 字段比较 / 4 阈值 / 5 模型辅助 |
| match_field | varchar(64) | YES | NULL | 匹配字段 |
| match_value | json | NO | — | 匹配参数 |
| severity | tinyint unsigned | NO | — | 风险级别：1 低 / 2 中 / 3 高 |
| action | tinyint unsigned | NO | — | 处理动作：1 提示 / 2 待复核 / 3 阻断导出 |
| prompt_hint | text | YES | NULL | 模型辅助判定说明 |
| is_enabled | boolean | NO | true | 是否启用 |
| priority | smallint unsigned | NO | — | 执行顺序 |
| source | tinyint unsigned | NO | — | 来源：1 内置 / 2 租户自建 |
| version | varchar(16) | NO | — | 规则版本 |
| effective_from | date | YES | NULL | 生效起始日 |
| effective_to | date | YES | NULL | 生效截止日 |
| created_by | bigint unsigned | YES | NULL | 创建人 member_id（无 FK） |
| created_at | timestamp | YES | NULL | 创建时间 |
| updated_at | timestamp | YES | NULL | 更新时间 |

### kb_documents — 知识库文档表（表 COMMENT 已落）

| 字段 | 类型 | 可空 | 默认 | 注释首句 |
|---|---|---|---|---|
| id | bigint unsigned | NO | AUTO_INCREMENT | 自增主键 |
| tenant_id | bigint unsigned | NO | — | 所属租户 |
| title | varchar(200) | NO | — | 文档标题 |
| category | varchar(50) | NO | — | 分类：tax / accounting / registration / qa |
| doc_type | varchar(20) | NO | — | 来源形态：file / qa_pair |
| file_path | varchar(255) | YES | NULL | 原始文件路径 |
| file_ext | varchar(10) | YES | NULL | 文件扩展名 |
| file_size | bigint unsigned | YES | NULL | 文件字节数 |
| content_hash | char(64) | YES | NULL | 内容哈希 |
| chunk_count | int unsigned | NO | 0 | 切片数量 |
| token_count | int unsigned | NO | 0 | 总 token 数 |
| embedding_model | varchar(64) | YES | NULL | 向量模型 |
| status | tinyint unsigned | NO | 1 | 处理状态：1 待处理 / 2 解析中 / 3 可用 / 4 失败 |
| visibility | tinyint unsigned | NO | 1 | 可见范围：1 全租户 / 2 指定客户 |
| client_id | bigint unsigned | YES | NULL | 指定客户（visibility=2 时业务必填） |
| version | smallint unsigned | NO | 1 | 版本号 |
| uploaded_by | bigint unsigned | NO | — | 上传人 member_id（无 FK） |
| error_message | varchar(255) | YES | NULL | 失败原因 |
| created_at | timestamp | YES | NULL | 创建时间 |
| updated_at | timestamp | YES | NULL | 更新时间 |
| deleted_at | timestamp | YES | NULL | 软删除时间 |

### usage_records — 模型用量流水表（表 COMMENT 已落）

**例外 3**：只追加，无 updated_at / deleted_at

| 字段 | 类型 | 可空 | 默认 | 注释首句 |
|---|---|---|---|---|
| id | bigint unsigned | NO | AUTO_INCREMENT | 自增主键 |
| tenant_id | bigint unsigned | NO | — | 所属租户 |
| ai_task_id | bigint unsigned | NO | — | 关联任务 |
| tenant_member_id | bigint unsigned | NO | — | 触发人 member_id（无 FK） |
| provider | varchar(20) | NO | — | 模型供应商 |
| model | varchar(64) | NO | — | 模型名 |
| task_type | varchar(32) | NO | — | 业务类型 |
| input_tokens | int unsigned | NO | — | 输入 token 数 |
| output_tokens | int unsigned | NO | — | 输出 token 数 |
| total_tokens | int unsigned | NO | — | 总 token 数 |
| unit_price_input | decimal(10,6) | NO | — | 输入单价（元/千 token） |
| unit_price_output | decimal(10,6) | NO | — | 输出单价（元/千 token） |
| cost_amount | decimal(12,4) | NO | — | 本笔成本 |
| request_id | varchar(64) | YES | NULL | 上游请求 ID（唯一） |
| is_billable | boolean | NO | true | 是否计费 |
| billing_period | char(7) | NO | — | 账期 YYYY-MM |
| occurred_at | timestamp | NO | — | 实际发生时间 |
| **created_at** | timestamp | **NO** | — | **记录插入时间（手写单列，无 updated_at/deleted_at）** |

### risk_flags — 风险命中明细表（表 COMMENT 已落）

| 字段 | 类型 | 可空 | 默认 | 注释首句 |
|---|---|---|---|---|
| id | bigint unsigned | NO | AUTO_INCREMENT | 自增主键 |
| tenant_id | bigint unsigned | NO | — | 所属租户 |
| document_id | bigint unsigned | NO | — | 命中单据 |
| client_id | bigint unsigned | NO | — | 所属客户（冗余） |
| rule_id | bigint unsigned | YES | NULL | 命中规则（SET NULL 外键） |
| rule_code | varchar(50) | NO | — | 规则编码（冗余） |
| severity | tinyint unsigned | NO | — | 风险级别：1 低 / 2 中 / 3 高 |
| source | tinyint unsigned | NO | — | 判定来源：1 规则 / 2 模型 |
| matched_field | varchar(64) | YES | NULL | 命中字段 |
| matched_content | varchar(500) | YES | NULL | 命中片段（脱敏） |
| status | tinyint unsigned | NO | 1 | 处理状态：1 待处理 / 2 已确认 / 3 已忽略 |
| handled_by | bigint unsigned | YES | NULL | 处理人 member_id（无 FK） |
| handled_at | timestamp | YES | NULL | 处理时间 |
| remark | varchar(255) | YES | NULL | 会计处理意见 |
| created_at | timestamp | YES | NULL | 创建时间 |
| updated_at | timestamp | YES | NULL | 更新时间 |

### audit_logs — 操作审计表（表 COMMENT 已落）

**例外 2 + 3**：零外键、只追加、无 updated_at / deleted_at

| 字段 | 类型 | 可空 | 默认 | 注释首句 |
|---|---|---|---|---|
| id | bigint unsigned | NO | AUTO_INCREMENT | 自增主键 |
| tenant_id | bigint unsigned | NO | — | 所属租户 |
| member_id | bigint unsigned | YES | NULL | 操作人 member_id（无 FK，未登录场景为空） |
| action | varchar(50) | NO | — | 操作类型 |
| target_type | varchar(50) | YES | NULL | 操作对象类型 |
| target_id | bigint unsigned | YES | NULL | 操作对象 ID |
| ip | varchar(45) | YES | NULL | 客户端 IP |
| user_agent | varchar(255) | YES | NULL | 客户端 UA |
| request_id | varchar(64) | YES | NULL | 请求追踪 ID |
| payload | json | YES | NULL | 变更摘要（脱敏） |
| **created_at** | timestamp | **NO** | — | **操作时间（手写单列，无 updated_at/deleted_at）** |

---

## 索引与外键清单

### risk_rules

| 索引/FK | 类型 | 列 | 备注 |
|---|---|---|---|
| PRIMARY | PK | id | — |
| uniq_risk_rules_code | UNIQUE | code | 全局唯一规则编码 |
| idx_risk_rules_tenant_enabled_priority | INDEX | tenant_id, is_enabled, priority | 规则集加载排序（tenant_id=NULL 的内置规则也能命中） |
| fk_risk_rules_tenant | FK | tenant_id → tenants.id | **RESTRICT** — MySQL 对 NULL 列不做 FK 校验，内置规则安全 |

### kb_documents

| 索引/FK | 类型 | 列 | 备注 |
|---|---|---|---|
| PRIMARY | PK | id | — |
| idx_kb_tenant_status_category | INDEX | tenant_id, status, category | 知识库可用率看板 |
| idx_kb_tenant_content_hash | INDEX | tenant_id, content_hash | 同租户内容去重 |
| idx_kb_tenant_client_visibility | INDEX | tenant_id, client_id, visibility | 可见性过滤 |
| fk_kb_tenant | FK | tenant_id → tenants.id | **RESTRICT** |
| fk_kb_client | FK | client_id → clients.id | **RESTRICT** — 置 NULL 会让 visibility=2 语义丢失 |

### usage_records

| 索引/FK | 类型 | 列 | 备注 |
|---|---|---|---|
| PRIMARY | PK | id | — |
| uniq_usage_request_id | UNIQUE | request_id | 与供应商账单逐笔核对 |
| idx_usage_tenant_period | INDEX | tenant_id, billing_period | 月度账单聚合 |
| idx_usage_tenant_member_period | INDEX | tenant_id, tenant_member_id, billing_period | 成员用量排行 |
| idx_usage_tenant_provider_model_period | INDEX | tenant_id, provider, model, billing_period | 供应商成本拆解 |
| idx_usage_ai_task_id | INDEX | ai_task_id | 任务→费用追溯 |
| fk_usage_tenant | FK | tenant_id → tenants.id | **RESTRICT** |
| fk_usage_ai_task | FK | ai_task_id → ai_tasks.id | **RESTRICT** — 账单必须永远能追溯到任务 |

### risk_flags

| 索引/FK | 类型 | 列 | 备注 |
|---|---|---|---|
| PRIMARY | PK | id | — |
| idx_rf_tenant_document | INDEX | tenant_id, document_id | 单据→命中详情反向查询 |
| idx_rf_tenant_status_severity | INDEX | tenant_id, status, severity | 风险看板 |
| idx_rf_tenant_rule_code | INDEX | tenant_id, rule_code | 规则效果分析 |
| fk_rf_tenant | FK | tenant_id → tenants.id | **RESTRICT** |
| fk_rf_document | FK | document_id → documents.id | **RESTRICT** — 命中明细必须挂在真实单据 |
| fk_rf_client | FK | client_id → clients.id | **RESTRICT** |
| fk_rf_rule | FK | rule_id → risk_rules.id | **SET NULL** — 规则下线后 rule_code 冗余保留仍可追溯 |

### audit_logs

| 索引/FK | 类型 | 列 | 备注 |
|---|---|---|---|
| PRIMARY | PK | id | — |
| idx_audit_tenant_created_at | INDEX | tenant_id, created_at | 租户审计时间轴 |
| idx_audit_member_created_at | INDEX | member_id, created_at | 成员操作审计 |
| **(零外键)** | — | — | **例外 2：合规留存表，零 FK** |

---

## 验收 SQL 与实测输出（原文）

### (a) 表 COMMENT

```sql
SELECT TABLE_NAME, TABLE_COMMENT FROM information_schema.TABLES
  WHERE TABLE_SCHEMA='saas_ai'
    AND TABLE_NAME IN ('risk_rules','kb_documents','usage_records','risk_flags','audit_logs');
```
**实测**：5 张表 TABLE_COMMENT 全部非空 ✅

### (b) 零字段缺 COMMENT

```sql
SELECT TABLE_NAME, COUNT(*) AS empty_cols FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA='saas_ai'
    AND TABLE_NAME IN ('risk_rules','kb_documents','usage_records','risk_flags','audit_logs')
    AND COLUMN_COMMENT='' GROUP BY TABLE_NAME;
```
**实测**：查询返回空集 → 5 张表所有列 100% 带 COMMENT ✅

### (c) 字段总数

```sql
SELECT TABLE_NAME, COUNT(*) AS col_count FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA='saas_ai'
    AND TABLE_NAME IN ('risk_rules','kb_documents','usage_records','risk_flags','audit_logs')
  GROUP BY TABLE_NAME;
```
**实测**：audit_logs=11 / kb_documents=21 / risk_flags=16 / risk_rules=21 / usage_records=18 —— **100% 匹配约定** ✅

### (d) 9 个 FK + DELETE_RULE

```sql
SELECT TABLE_NAME, CONSTRAINT_NAME, REFERENCED_TABLE_NAME, DELETE_RULE
  FROM information_schema.REFERENTIAL_CONSTRAINTS
  WHERE CONSTRAINT_SCHEMA='saas_ai'
    AND TABLE_NAME IN ('risk_rules','kb_documents','usage_records','risk_flags','audit_logs')
  ORDER BY TABLE_NAME, CONSTRAINT_NAME;
```
**实测输出**：
```
kb_documents     fk_kb_client          clients    RESTRICT  ✅
kb_documents     fk_kb_tenant          tenants    RESTRICT  ✅
risk_flags       fk_rf_client          clients    RESTRICT  ✅
risk_flags       fk_rf_document        documents  RESTRICT  ✅
risk_flags       fk_rf_rule            risk_rules SET NULL  ✅
risk_flags       fk_rf_tenant          tenants    RESTRICT  ✅
risk_rules       fk_risk_rules_tenant  tenants    RESTRICT  ✅
usage_records    fk_usage_ai_task      ai_tasks   RESTRICT  ✅
usage_records    fk_usage_tenant       tenants    RESTRICT  ✅
```

**与约定完全一致**：fk_risk_rules_tenant RESTRICT ✅ / fk_kb_tenant RESTRICT ✅ / fk_kb_client RESTRICT ✅ / fk_usage_tenant RESTRICT ✅ / fk_usage_ai_task RESTRICT ✅ / fk_rf_tenant RESTRICT ✅ / fk_rf_document RESTRICT ✅ / fk_rf_client RESTRICT ✅ / fk_rf_rule SET NULL ✅

### (e) audit_logs 零外键

```sql
SELECT COUNT(*) AS audit_fk_count FROM information_schema.REFERENTIAL_CONSTRAINTS
  WHERE CONSTRAINT_SCHEMA='saas_ai' AND TABLE_NAME='audit_logs';
```
**实测**：`audit_fk_count = 0` ✅

### (f) risk_rules.tenant_id IS_NULLABLE

```sql
SELECT COLUMN_NAME, IS_NULLABLE FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA='saas_ai' AND TABLE_NAME='risk_rules' AND COLUMN_NAME='tenant_id';
```
**实测**：`IS_NULLABLE = YES` ✅

### (g) usage_records / audit_logs 无 updated_at / deleted_at

```sql
SELECT TABLE_NAME, GROUP_CONCAT(COLUMN_NAME ORDER BY ORDINAL_POSITION) AS cols
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA='saas_ai' AND TABLE_NAME IN ('usage_records','audit_logs')
  GROUP BY TABLE_NAME;
```
**实测输出**：
```
audit_logs    id,tenant_id,member_id,action,target_type,target_id,ip,user_agent,request_id,payload,created_at
usage_records id,tenant_id,ai_task_id,tenant_member_id,provider,model,task_type,input_tokens,output_tokens,total_tokens,unit_price_input,unit_price_output,cost_amount,request_id,is_billable,billing_period,occurred_at,created_at
```
两张表**都没有** updated_at、deleted_at ✅

---

## 已知限制

| # | 事项 | 状态 | 备注 |
|---|---|---|---|
| 1 | 租户物理注销的删除顺序 | ⚠️ 必须按序 | RESTRICT 是链式的，顺序错了任何一步都会被挡。正确顺序（放在同一事务内）：**risk_flags → usage_records → kb_documents → ai_tasks → documents → clients → risk_rules → tenant_members → tenants**。依据：risk_flags 引用 documents/clients/risk_rules，必须最先删；usage_records 引用 ai_tasks，必须早于 ai_tasks；kb_documents、documents 都引用 clients，必须早于 clients；clients 引用 tenant_members，必须早于 tenant_members。ai_tasks 的 client_id/document_id 是 SET NULL，删 documents 时自动置 NULL，不会挡。audit_logs 不在链上（无 FK），按留存策略单独归档，不随租户删除 |
| 2 | risk_rules 内置规则 tenant_id=NULL 的 FK 行为 | ✅ 预期 | MySQL 对 FK 中引用列是 NULL 的行**不做**约束校验，所以 tenant=NULL 的平台规则即使 tenants 表为空也能 INSERT |
| 3 | kb_documents.client_id RESTRICT on delete 与 visibility=2 | ⚠️ 语义 | visibility=2 时 client_id 是必填业务字段。客户被删会被 FK 挡住。如果业务要求"客户终止后知识改为全租户可见"，需应用层先 UPDATE visibility=1 并 SET client_id=NULL，再删除客户——这时候 RESTRICT 才能放行 |
| 4 | usage_records 只追加表的唯一索引 uniq_usage_request_id | ⚠️ 并发 | request_id 由前端生成，重复提交会抛 1062。应用层必须用 INSERT ... ON DUPLICATE KEY UPDATE 或先 SELECT 后 INSERT |
| 5 | risk_flags SET NULL rule_id 的语义 | ✅ 预期 | 规则被软删（is_enabled=0）不会影响 rule_id（没软删外键）；规则被硬删（Rule::delete）才触发 SET NULL。**建议应用层不要硬删 risk_rules，而是置 is_enabled=0**——这样历史命中行的 rule_id 仍可追溯 |
| 6 | audit_logs 无 FK 导致的 tenant 归属可靠性 | ✅ 应用层保证 | ResolveTenant 中间件必须对所有 API 请求强制写入 auth 上下文，audit_logs.tenant_id 由应用层保证不依赖 FK。可在 CI 里加"最近 1000 条 audit_logs 无 tenant_id=0"的守护查询 |
| 7 | usage_records 与 ai_tasks 的 1:N 关系 | ⚠️ 完整性 | 一个 ai_task 可能被拆成多条 usage_records（多次重试、分段输出），ai_task_id FK RESTRICT 是对的。应用层禁止 DELETE ai_tasks（应该永远只保留） |
| 8 | kb_documents.client_id nullable + RESTRICT 组合 | ✅ 正确 | visibility=1 全租户可见时 client_id=NULL，FK RESTRICT 对 NULL 不校验；visibility=2 指定客户时 client_id 非空，此时 RESTRICT 生效 |
| 9 | risk_flags.rule_code 冗余 vs rule_id SET NULL 的平衡 | ✅ 设计 | rule_id SET NULL 后靠 rule_code 冗余追溯——但 rule_code 是字符串不是外键，如果 risk_rules 被批量改 code 会导致旧命中记录失去关联。**建议：risk_rules.code 一旦写入永不修改** |
| 10 | audit_logs 无 timestamps() 手写 created_at | ✅ 正确 | 手写单列是故意的（例外 3）。`nullable(false)` 让列 NOT NULL 且无默认值，插入时必须由应用层显式赋值（`Carbon::now()`），**不依赖框架自动填充**——因为这两张表不走 Eloquent 的 timestamps 机制 |

---

## 外键策略整体回顾（3 批共 18 个 FK）

| 场景 | 策略 | 次数 | 适用表 |
|---|---|---|---|
| 业务资产 tenant_id → tenants | RESTRICT | **7** | clients, documents, ai_tasks, risk_rules, kb_documents, usage_records, risk_flags |
| 关系表 tenant_id / user_id | **CASCADE** | **2** | tenant_members.tenant_id→tenants、tenant_members.user_id→users（第 1 批决定：关系表随父表消失无损失） |
| 业务引用（必须挂在真实父表上） | RESTRICT | **5** | clients.owner_member→tenant_members、documents.client→clients、kb_documents.client→clients、risk_flags.document→documents、risk_flags.client→clients |
| 可清理的引用（父表可被清理，子表行保留为审计证据） | SET NULL | **3** | ai_tasks.client→clients, ai_tasks.document→documents, risk_flags.rule→risk_rules |
| 账单溯源 | RESTRICT | **1** | usage_records.ai_task→ai_tasks |
| **零外键**（例外 2） | — | **1 张表** | audit_logs |

合计 7 + 2 + 5 + 3 + 1 = **18 个 FK**，与 `REFERENTIAL_CONSTRAINTS` 实测条数一致。

---

## 后续迁移命名约定延续

| 序号 | 文件模板 | 内容 |
|---|---|---|
| 5+ | 2026_11_28_000012_*.php 起 | 业务补充 / 索引优化 / 注释补齐 |

本批 5 个迁移全部成功 + 三个例外（nullable tenant_id / audit_logs 零 FK / 两张只追加表无 updated_at）全部正确落地 + 9 个 FK 删除规则与约定完全匹配。

---

## 独立复核记录（助手，2026-11-28）

不复用本文件自报值。除查 `information_schema`，本批额外做了 4 个**写操作探针**，把三个例外从"结构上对"验到"行为上对"。

| 复核项 | 方法 | 结果 |
|---|---|---|
| 全库表数 | `TABLES` 计数 | 20 张 = 12 业务表 + 8 框架表 ✅ |
| 列数与注释 | `COLUMNS` 计数 / `COLUMN_COMMENT=''` | 21 / 21 / 18 / 16 / 11，缺注释 **0**（87 列全覆盖）✅ |
| 表注释 | `TABLE_COMMENT` | 5 张表全非空 ✅ |
| 外键 | `REFERENTIAL_CONSTRAINTS` 全库 | 共 **18 个**，本批 9 个（RESTRICT ×8 + SET NULL ×1）逐条匹配 ✅ |
| audit_logs 零外键 | 同一查询中 audit_logs 是否出现 | 不出现 ✅ |
| 例外 1（可空租户外键）**行为验证** | 插入 `tenant_id=NULL` 的平台规则 | 插入成功（id=1），说明内置规则不被 FK 挡 ✅ |
| 例外 1 反向 | 插入 `tenant_id=999`（不存在的租户） | **报 1452** `fk_risk_rules_tenant` 约束失败 ✅（说明可空但非 NULL 时仍严格校验） |
| 例外 2 行为验证 | 向 audit_logs 插入 `tenant_id=999` | **插入成功** ✅（证明确无 FK，也说明完整性完全依赖应用层） |
| 唯一索引 | 重复插入同一 `code` | **报 1062** `uniq_risk_rules_code` ✅ |
| 例外 3 | 查两表列清单 / `created_at.IS_NULLABLE` | 均无 updated_at、deleted_at；created_at 为 **NO**（NOT NULL）✅ |
| 索引 | `STATISTICS` 分组 | 5 表索引名与列序全部匹配；FK 单列索引由 MySQL 自动补建，有可用前缀的复用 ✅ |
| down() 可逆 | `rollback --step=5` → `migrate` | 5 个迁移按 000011→000007 倒序回滚成功、5 表消失；重建 5/5 DONE ✅ |
| 探针数据清理 | 删除后计数 | risk_rules=0、audit_logs=0，库内无残留测试数据 ✅ |

**已修正的文档问题（3 处）**：①租户物理注销的删除顺序写错（原写"先清 clients"，但 `documents.client_id` 与 `kb_documents.client_id` 都是 RESTRICT，会先把这一步挡死），已改为完整可执行顺序；②外键统计表写成"共 17 个"且把 `tenant_members` 的 CASCADE 误计入 RESTRICT 行、漏计 `kb_documents.client_id`，已更正为 18 个、7+2+5+3+1；③"依赖框架自动填充"自相矛盾，改为"不依赖自动填充"。

**这个错误值得记住**：RESTRICT 是链式的，删租户不是"删一张主表"那么简单，任何一张子表没先清就会把整条 DELETE 卡住。这直接决定了后面 `TenantTerminateService` 的实现顺序，写错会在真实注销时才发现。
