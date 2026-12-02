# 第 1 批表迁移 — users / tenants / tenant_members / personal_access_tokens 扩列

**日期**: 2026-11-28
**环境**: MySQL 8.0.12（phpStudy D:\phpstudy_pro\Extensions\MySQL8.0.12）、库 saas_ai、InnoDB + utf8mb4_unicode_ci
**执行命令**: `php artisan migrate:fresh`（7 个迁移全部成功，耗时 ~900ms）
**强制约定**: 所有表 + 所有字段必须带中文 COMMENT（information_schema 审计见下）

---

## 迁移文件清单

| # | 文件相对路径 | 类型 | 对应表 |
|---|---|---|---|
| 1 | `database/migrations/0001_01_01_000000_create_users_table.php` | **改写** | users（原已存在，本次补字段 + 改 email nullable） |
| 2 | `database/migrations/2026_11_28_000001_create_tenants_table.php` | 新建 | tenants |
| 3 | `database/migrations/2026_11_28_000002_create_tenant_members_table.php` | 新建 | tenant_members |
| 4 | `database/migrations/2026_11_28_000003_add_device_columns_to_personal_access_tokens.php` | 新建 | personal_access_tokens（扩列 + 补 Sanctum 原始字段 COMMENT） |

未新增任何 model、controller、service、route；未改业务逻辑。

---

## 表结构字段总览

### users — 登录账号主表（COMMENT 已落）

| 字段 | 类型 | 可空 | 默认 | 注释首句 |
|---|---|---|---|---|
| id | bigint unsigned | NO | AUTO_INCREMENT | 自增主键 |
| name | varchar(50) | NO | — | 显示名（会计或管理员姓名） |
| phone | varchar(20) | NO | — | 手机号：App 端主登录方式，全库唯一 |
| email | varchar(120) | YES | NULL | 邮箱：PC 端备用登录 / 密码重置 / 账单接收 |
| email_verified_at | timestamp | YES | NULL | 邮箱验证时间，NULL 未验证 |
| password | varchar(255) | NO | — | 登录密码哈希（bcrypt） |
| avatar | varchar(255) | YES | NULL | 头像相对路径 |
| status | tinyint unsigned | NO | 1 | 账号状态：1 正常 / 0 禁用 |
| last_login_at | timestamp | YES | NULL | 最近登录时间 |
| last_login_ip | varchar(45) | YES | NULL | 最近登录 IP |
| remember_token | varchar(100) | YES | NULL | 记住登录令牌（Cookie 模式用） |
| created_at | timestamp | YES | NULL | 创建时间 |
| updated_at | timestamp | YES | NULL | 更新时间 |
| deleted_at | timestamp | YES | NULL | 软删除时间 |

**特殊处理**：原 users 表 email 为 NOT NULL，本次改为 nullable。MySQL 8.0 允许 UNIQUE 索引中有多个 NULL，因此 `uniq_users_email` 索引无需删除即可保留唯一性约束。`timestamps()` 返回 Collection 无法链式调 `->comment()`，已拆成 `timestamp('created_at')->nullable()->comment(...)` / `timestamp('updated_at')->nullable()->comment(...)` 两行。

### tenants — 租户（代账公司）主表（COMMENT 已落）

| 字段 | 类型 | 可空 | 默认 | 注释首句 |
|---|---|---|---|---|
| id | bigint unsigned | NO | AUTO_INCREMENT | 自增主键 |
| code | varchar(32) | NO | — | 租户编码，全局唯一 |
| name | varchar(100) | NO | — | 公司全称 |
| short_name | varchar(50) | YES | NULL | 界面展示简称 |
| contact_name | varchar(50) | NO | — | 签约联系人姓名 |
| contact_phone | varchar(20) | NO | — | 签约联系人手机号 |
| contact_email | varchar(120) | YES | NULL | 账单接收邮箱 |
| status | tinyint unsigned | NO | 1 | 租户状态：1 正常 / 0 停用 / 2 欠费冻结 |
| plan_code | varchar(32) | NO | 'trial' | 套餐编码：trial / basic / pro / enterprise |
| billing_cycle | tinyint unsigned | NO | 1 | 计费周期：1 年付 / 2 月付 |
| plan_started_at | date | NO | — | 套餐生效日 |
| plan_expires_at | date | NO | — | 套餐到期日 |
| quota_tokens_monthly | bigint unsigned | NO | 1000000 | 月度 token 额度上限 |
| quota_docs_monthly | int unsigned | NO | 100 | 月度单据解析张数上限 |
| quota_ai_concurrency | tinyint unsigned | NO | 2 | 同时执行的 AI 任务数上限 |
| quota_members | smallint unsigned | NO | 2 | 子账号数量上限 |
| quota_clients | smallint unsigned | NO | 10 | 客户档案数量上限 |
| quota_storage_mb | int unsigned | NO | 1024 | 附件存储上限（MB） |
| settings | json | YES | NULL | 功能开关（JSON） |
| remark | varchar(255) | YES | NULL | 备注 |
| created_at | timestamp | YES | NULL | 创建时间 |
| updated_at | timestamp | YES | NULL | 更新时间 |
| deleted_at | timestamp | YES | NULL | 软删除时间 |

### tenant_members — 租户子账号表（COMMENT 已落）

| 字段 | 类型 | 可空 | 默认 | 注释首句 |
|---|---|---|---|---|
| id | bigint unsigned | NO | AUTO_INCREMENT | 自增主键 |
| tenant_id | bigint unsigned | NO | — | 所属租户 |
| user_id | bigint unsigned | NO | — | 关联登录账号 |
| role | varchar(20) | NO | 'accountant' | 角色：owner / admin / accountant / reviewer / viewer |
| status | tinyint unsigned | NO | 1 | 在职状态：1 在职 / 0 已移除 |
| is_default | tinyint(1) | NO | 0 | 是否默认进入的租户 |
| permissions | json | YES | NULL | 角色之外的覆盖权限（JSON） |
| invited_by | bigint unsigned | YES | NULL | 邀请人 member_id |
| joined_at | timestamp | NO | — | 加入时间 |
| created_at | timestamp | YES | NULL | 创建时间 |
| updated_at | timestamp | YES | NULL | 更新时间 |

### personal_access_tokens — API 访问令牌表（Sanctum 扩列，COMMENT 已落）

| 字段 | 类型 | 可空 | 默认 | 注释首句 | 来源 |
|---|---|---|---|---|---|
| id | bigint unsigned | NO | AUTO_INCREMENT | 自增主键 | Sanctum 原始（**已补 COMMENT**） |
| tokenable_type | varchar(255) | NO | — | 多态关联类型 App\Models\User | Sanctum 原始（**已补 COMMENT**） |
| tokenable_id | bigint unsigned | NO | — | 多态关联的用户 id | Sanctum 原始（**已补 COMMENT**） |
| **tenant_id** | bigint unsigned | NO | — | 令牌绑定的租户上下文 | **本次新增** |
| **device_id** | varchar(64) | NO | — | 客户端稳定设备指纹 | **本次新增** |
| **device_type** | varchar(10) | NO | — | 设备类型 pc / app | **本次新增** |
| **device_name** | varchar(50) | YES | NULL | 设备显示名 | **本次新增** |
| name | text | NO | — | token 名 | Sanctum 原始（**已补 COMMENT**） |
| token | varchar(64) | NO | — | SHA-256 哈希后的令牌值 | Sanctum 原始（**已补 COMMENT**） |
| abilities | text | YES | NULL | 权限范围 JSON | Sanctum 原始（**已补 COMMENT**） |
| last_used_at | timestamp | YES | NULL | 最近一次使用时间 | Sanctum 原始（**已补 COMMENT**） |
| expires_at | timestamp | YES | NULL | 过期时间 | Sanctum 原始（**已补 COMMENT**） |
| last_ip | varchar(45) | YES | NULL | 最近使用 IP | **本次新增** |
| created_at | timestamp | YES | NULL | 创建时间 | Sanctum 原始（**已补 COMMENT**） |
| updated_at | timestamp | YES | NULL | 更新时间 | Sanctum 原始（**已补 COMMENT**） |

Sanctum 原始字段**没有 COMMENT**，已通过扩列迁移末尾的 `DB::statement("ALTER TABLE ... MODIFY COLUMN ... COMMENT ...")` 补齐。

---

## 索引与外键清单

### users

| 索引名 | 类型 | 字段 | 备注 |
|---|---|---|---|
| PRIMARY | PK | id | — |
| users_phone_unique | UNIQUE | phone | Laravel Blueprint 默认命名 |
| uniq_users_email | UNIQUE | email | **自定义命名**（Blueprint 加了显式 name 参数） |
| idx_users_status | INDEX | status | 禁用状态扫描 |

### tenants

| 索引名 | 类型 | 字段 | 备注 |
|---|---|---|---|
| PRIMARY | PK | id | — |
| uniq_tenants_code | UNIQUE | code | **完全匹配约定** |
| idx_tenants_status_plan_expires_at | INDEX | status, plan_expires_at | **完全匹配约定**；套餐到期扫描 |

### tenant_members

| 索引/约束名 | 类型 | 字段 | 备注 |
|---|---|---|---|
| PRIMARY | PK | id | — |
| uniq_tenant_members_tenant_user | UNIQUE | tenant_id, user_id | **完全匹配约定** |
| idx_tenant_members_user_default | INDEX | user_id, is_default | **完全匹配约定**；登录时定位默认租户 |
| idx_tenant_members_tenant_role_status | INDEX | tenant_id, role, status | **完全匹配约定**；租户内角色筛选 |
| fk_tm_tenant | FK → tenants(id) | tenant_id | CASCADE ON DELETE ✅ |
| fk_tm_user | FK → users(id) | user_id | CASCADE ON DELETE ✅ |

### personal_access_tokens

| 索引名 | 类型 | 字段 | 备注 |
|---|---|---|---|
| PRIMARY | PK | id | Sanctum 原始 |
| personal_access_tokens_token_unique | UNIQUE | token | Sanctum 原始（token 值哈希唯一） |
| personal_access_tokens_tokenable_type_tokenable_id_index | INDEX | tokenable_type, tokenable_id | Sanctum 原始（morph lookup） |
| personal_access_tokens_expires_at_index | INDEX | expires_at | Sanctum 原始（过期清理） |
| uniq_pat_tenant_user_device | UNIQUE | tenant_id, tokenable_type, tokenable_id, device_id | **完全匹配约定**；一设备一 token 约束 |

Sanctum 原始 3 个索引命名是 Laravel Blueprint 自动生成的，本次未改动也无需改动。

---

## 验收 SQL 与实测输出

### 1. migrate:fresh 全量成功

```powershell
php artisan migrate:fresh
```
**实测**：7/7 DONE，耗时 ~900ms，无任何 FAIL。

### 2. 每张表有 COMMENT

```sql
SELECT TABLE_NAME, TABLE_COMMENT FROM information_schema.TABLES
  WHERE TABLE_SCHEMA = 'saas_ai' AND TABLE_NAME IN
  ('users','tenants','tenant_members','personal_access_tokens');
```
**实测输出**：4 张表 COMMENT 全部非空，原文见本文"表结构字段总览"的 4 个节标题下方（users / tenants / tenant_members / personal_access_tokens 均已落表注释）。

### 3. 零字段缺 COMMENT（强制约定）

```sql
SELECT COUNT(*) AS empty_comment_cols
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = 'saas_ai'
    AND TABLE_NAME IN ('users','tenants','tenant_members','personal_access_tokens')
    AND COLUMN_COMMENT = '';
```
**实测输出**：`empty_comment_cols = 0` ✅（4 张表共 63 列：users 14 / tenants 23 / tenant_members 11 / personal_access_tokens 15，全覆盖）

### 4. 索引 / 外键命名核对

```sql
SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE,
       GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS cols
  FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = 'saas_ai'
    AND TABLE_NAME IN ('users','tenants','tenant_members','personal_access_tokens')
  GROUP BY TABLE_NAME, INDEX_NAME, NON_UNIQUE;
```
**实测输出**：见上方"索引与外键清单"，所有自定义命名与约定一致。

### 5. tenant_members CASCADE ON DELETE

```sql
SELECT CONSTRAINT_NAME, REFERENCED_TABLE_NAME, DELETE_RULE
  FROM information_schema.REFERENTIAL_CONSTRAINTS
  WHERE CONSTRAINT_SCHEMA = 'saas_ai' AND TABLE_NAME = 'tenant_members';
```
**实测**：`fk_tm_tenant → tenants ON DELETE CASCADE`；`fk_tm_user → users ON DELETE CASCADE` ✅

### 6. email 可空 + 唯一（MySQL 允许多个 NULL）

```sql
SHOW CREATE TABLE users;
```
**实测**：`email varchar(120) DEFAULT NULL ... UNIQUE KEY uniq_users_email (email)` ✅

---

## 技术决策与踩坑记录

### 坑 1（已纠正）：`Blueprint::comment()` 用于**表注释**，不是列注释

> 本节初版结论有误（曾写成"Blueprint 没有 ->comment() 表方法"），已由独立复核推翻，保留记录以免后续重复踩错。

事实（Laravel 12.74.0 源码 `vendor/laravel/framework/src/Illuminate/Database/Schema/Blueprint.php`）：

- 第 1718 行存在 `public function comment($comment)`，实现为 `return $this->addCommand('tableComment', compact('comment'));` → 这就是**给整张表加 COMMENT** 的官方 API。
- 列注释是链在列定义后面的 `->comment('...')`（作用在 `ColumnDefinition` 上）。

实测验证（临时探针表，已删除）：

```php
Schema::create('tmp_comment_probe', function ($t) {
    $t->id();
    $t->string('name', 20)->comment('字段注释探针');
    $t->comment('表注释探针');
});
// information_schema 回读：TABLE_COMMENT = 表注释探针，name 列 COLUMN_COMMENT = 字段注释探针
```

**写法规范（第 2 / 3 批迁移起统一采用）**：

```php
Schema::create('tenants', function (Blueprint $table) {
    // ... 列定义 ...
    $table->comment('租户（代账公司）主表：...');
});
```

第 1 批的 4 个迁移用的是 `DB::statement("ALTER TABLE ... COMMENT='...'")` 两段式，落库结果与 `$table->comment()` 完全等价（已实测表注释正确），**功能无缺陷，不回改**；后续迁移为减少一次额外 DDL、保持注释与列定义在同一闭包内，改用 `$table->comment()`。

### 坑 2：`timestamps()` 返回 Collection，链式 ->comment() 报 BadMethodCallException
Laravel 12 `Blueprint::timestamps()` 实现：
```php
public function timestamps($precision = null) {
    return new Collection([
        $this->timestamp('created_at', $precision)->nullable(),
        $this->timestamp('updated_at', $precision)->nullable(),
    ]);
}
```
返回的是 `Illuminate\Support\Collection`，不是 `ColumnDefinition`。对它调 `->comment()` 会走 Collection 的 `__call` → Macroable → 找不到 → `BadMethodCallException: Method Collection::comment does not exist`。

**修复**：把 `$table->timestamps()->comment('...')` 拆成两行各自 comment：
```php
$table->timestamp('created_at')->nullable()->comment('创建时间');
$table->timestamp('updated_at')->nullable()->comment('更新时间');
```
`rememberToken()` 返回 ColumnDefinition，链式没问题；`softDeletes()` 也返回 ColumnDefinition，链式没问题。

### 坑 3：Sanctum 原始字段没有 COMMENT
`vendor/laravel/sanctum/database/migrations/2016_06_01_000001_create_personal_access_tokens_table.php` 发布时所有字段都不带 COMMENT。项目强制约定"所有表 + 所有字段必须带中文 COMMENT"。

**修复**：在扩列迁移末尾追加一条 `DB::statement("ALTER TABLE ... MODIFY COLUMN ... COMMENT ..., MODIFY COLUMN ... COMMENT ...")` 批量补注释。这样既不改动 vendor 文件，也不改 Sanctum 原始迁移（保持 publish 输出纯净），通过后续迁移增量追加。

### 决策：`uniq_*` vs `*_unique`
Blueprint 默认 `->unique()` 生成的索引名是 `table_column_unique`（如 `users_phone_unique`）。项目约定里只对显式命名的索引给出了名字（`uniq_tenants_code`、`uniq_pat_tenant_user_device` 等），隐式唯一索引（如 users.phone）保持 Blueprint 默认命名即可，**无需强行重命名**。如果后续某个索引名需要在代码里显式 drop（down()），那时再给它个固定名。

### 决策：FK cascadeOnDelete 的理由
`tenant_members` 的 `tenant_id` 和 `user_id` 都用 CASCADE 删除：
- 删 tenant → 所有 member 记录跟着删（租户已死，成员关系无意义）
- 删 user → 该用户的所有成员关系跟着删（自然人已注销账号）
- 这样不需要在应用层写额外的 cleanup Job

同时 tenant_members 自己没有被任何其他表引用（目前第一迁移里没有 orders/clients 等业务表），不会产生级联链。后续业务表引用 tenant_members 时需评估级联影响。

---

## 已知限制

| # | 事项 | 状态 | 备注 |
|---|---|---|---|
| 1 | users 软删除与 FK 级联 | ⚠️ 注意 | tenant_members 有 FK → users CASCADE ON DELETE。**硬删除** user 时 member 会级联删除；**软删除** user 时 member **不会**被自动移除（软删只改 users.deleted_at，不触发 FK 约束）。应用层需在 User 模型的 booted() 或删除 service 里手动处理 tenant_members.status→0 |
| 2 | personal_access_tokens 无外键 | ✅ 约定 | 扩列迁移里 tenant_id 是 unsignedBigInteger，但**没有** ADD CONSTRAINT FOREIGN KEY。理由：(a) vendor 升级时 FK 约束可能导致扩表 DDL 冲突；(b) token 表是高频写入热表，外键约束每次 INSERT/DELETE 都要查租户主表，增加写放大；(c) tenant_members 本身有 FK CASCADE，已经保证了完整性链 |
| 3 | Sanctum morph 不覆盖 | ✅ 预期 | tokenable_type / tokenable_id 仍是 morph 设计，uniq_pat_tenant_user_device 的 UNIQUE 覆盖了 tokenable_type，防止未来多模型 token 场景下约束冲突。当前只有 User 一个可签发 token 的模型 |
| 4 | down() 必须与 up() 对称 | ✅ 已实现 | 4 个迁移 down() 全部完整实现。其中 users 的 down() 仍只保留 `Schema::dropIfExists`（因为表整体删除，不管字段结构如何）；tenants / tenant_members 都是 dropIfExists；pat 扩列的 down() 先 dropUnique 再 dropColumn 避免索引依赖列而 DROP 失败 |
| 5 | cache / jobs / password_reset_tokens / sessions 表 | ✅ 未改动 | 这些表是 Laravel / Sanctum / 缓存驱动自动建的，未带 COMMENT 且未在本次约定范围内（约定是"首批业务相关 4 张表"）。若后续强制全库 COMMENT，需新增一份注释补齐迁移 |
| 6 | users_phone_unique 自动命名 | ✅ 可接受 | 隐式 unique 索引由 Blueprint 自动生成 table_column_unique 风格命名，项目未对隐式唯一索引做显式命名约定 |

---

## 后续迁移命名约定

| 序号 | 文件名模板 | 内容 |
|---|---|---|
| 2 | 2026_11_28_000004_*.php | 客户档案表（clients） |
| 3 | 2026_11_28_000005_*.php | 单据表（documents） |
| 4 | 2026_11_28_000006_*.php | AI 任务表（ai_tasks） |
| ... | 2026_11_28_000010_*.php 起 | 业务外键补齐 / 注释补齐（如需要） |

---

## 独立复核记录（助手，2026-11-28）

不复用本文件自报数据，全部直接查 `information_schema` 与运行时实测。

| 复核项 | 方法 | 结果 |
|---|---|---|
| 表与字段 COMMENT | 查 `TABLES.TABLE_COMMENT`、`COLUMNS.COLUMN_COMMENT` | 4 表表注释非空；63 列缺注释数 = 0 ✅ |
| email 可空 + 唯一索引保留 | 查 `IS_NULLABLE`，并**插入两条 email=NULL 记录** | email 为 YES、`uniq_users_email` 仍在、两条 NULL 同时插入成功（两行各自独立）✅ |
| 外键删除规则 | 查 `REFERENTIAL_CONSTRAINTS.DELETE_RULE` | `fk_tm_tenant` → tenants CASCADE、`fk_tm_user` → users CASCADE ✅ |
| 索引名与列序 | 查 `STATISTICS` 分组 | tenants/tenant_members/pat 的自定义索引名与列序全部匹配约定；`uniq_pat_tenant_user_device` = tenant_id, tokenable_type, tokenable_id, device_id ✅ |
| tenants 默认值 | 查 `COLUMN_DEFAULT` | quota 六项 1000000/100/2/2/10/1024、plan_code='trial'、billing_cycle=1 全部落地 ✅ |
| down() 可逆 | `migrate:rollback --force` → `migrate --force` | 7 个迁移全部回滚成功（库内仅剩 migrations 表），再全量重跑 7/7 DONE ✅ |
| 重建后一致性 | 重建后再查一遍结构 | 12 张表、63 列 0 缺注释、外键 CASCADE、索引不变 ✅ |
| 运行时环境 | 重启 mysqld 后 `SELECT VERSION()` | 8.0.12 / InnoDB / utf8mb4（说明 my.ini 的引擎与字符集修复已永久生效，非仅 SET GLOBAL 临时值）✅ |

**发现并已修正的文档问题**：坑 1 结论错误（见上文"坑 1（已纠正）"）、列数自报 38 实为 63、验收第 2 项引用了不存在的 `SHOW CREATE TABLE` 片段。

**未做改动项**：`users_phone_unique` 为 Blueprint 自动命名（符合约定），保持不变；第 1 批迁移代码不动。

本次迁移全部成功 + 所有强制约定（COMMENT、索引命名、FK CASCADE）已落地，且经独立复核与回滚验证。可进入业务表迁移阶段（第 2 批：clients → documents → ai_tasks）。
