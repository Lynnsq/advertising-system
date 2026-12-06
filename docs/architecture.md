# 企业级跨境电商多平台广告管理后台系统 — 架构设计文档

> **版本**：v1.1（纳入 Walmart Connect 深度业务特性、智能风控引擎、审批对账与 DSS 规划）  
> **状态**：待评审确认（Phase 0 实施前基线）  
> **定位**：多租户 SaaS 跨境电商广告运营工作台（多平台 Adapter 可扩展架构，V1 深度覆盖 **Walmart Connect SP / SB / SV / DSS**）

---

## 1. 架构总览与核心设计原则

### 1.1 技术栈与运行环境
| 层级 | 技术选型 | 强制约束 |
| :--- | :--- | :--- |
| **后端** | PHP 8.4 + Laravel 12 | 全量启用 `declare(strict_types=1);`；Laravel Sanctum（Bearer Token 鉴权）；`spatie/laravel-permission`（`teams=true`）；OpenSpout 异步导出；BCMath 金额与指标计算 |
| **前端** | Vue 3 (`<script setup>`) + TypeScript + Vite | Pinia + Vue Router 4 + Ant Design Vue v4 + Apache ECharts + Axios + Day.js (`utc`/`timezone`) + `vue-i18n`（中/英双语）+ 亮/暗双主题（AntD Theme Algorithm） |
| **存储与中间件** | MySQL 8.0 (`InnoDB`, `utf8mb4_unicode_ci`) + Redis 7 | 金额/预算 `DECIMAL(14,2)`，出价/乘数/汇率/CPC `DECIMAL(12,4)`；Redis 承载缓存、异步队列（`exports` / `bulk_ops` / `automation` / `sync` / `alerts`）、限流桶与分布式锁 |
| **本地容器编排** | Docker Compose（7 服务） | `nginx`、`php-fpm`、`queue-worker`、`scheduler`、`mysql`、`redis`、`frontend`；PHP 预装 `pdo_mysql`、`redis`、`bcmath`、`zip`、`pcntl` |

### 1.2 核心架构决策（已确认）
1. **多租户 SaaS + 组织架构与多维数据权限**：
   - 采用「共享数据库 + `tenant_id` 行级硬隔离」模式，所有租户业务表强制挂载 `TenantScope` 与写入自动填充。
   - RBAC 启用 `spatie/laravel-permission` 的 `teams` 模式（`team_foreign_key = 'tenant_id'`）；支持**平台超级管理员**跨租户管理与切换（`X-Tenant-Id`）及**租户管理员/运营**锁定本租户上下文。
   - 租户内部支持 **部门/小组组织架构** 与二级数据权限隔离：支持按 **广告平台 / 店铺 / 广告账号**（并扩展支持至 **SKU / Campaign** 精细授权），遵循「角色/部门默认范围 + 用户显式覆盖」，由后端 `AdDataScope` 在查询层强制注入过滤；支持**敏感操作主管审批流**（Phase 5）。
2. **多平台统一抽象 + 重度 Walmart Connect 全生态建模**：
   - 统一核心模型：`Platform -> Store -> AdAccount (3P Seller / 1P Supplier) -> Campaign -> AdGroup -> PromotedItem / Keyword / NegativeKeyword`，并通过 `AdPlatformAdapterInterface` 隔离平台差异。
   - 深度覆盖 Walmart Connect 专属能力：
     - **商品与零售就绪度联动**：SKU 库存水位、Buy Box 归属监控与自动启停联动；自然搜索排名 Top 128 准入校验与 Retail Readiness（评分、评论数、Listing 完整度）。
     - **竞价乘数可视化核算**：版位（Search In-grid / Buy Box / Item Page / Home Page / Carousels）× 设备（Desktop / Mobile / App）乘数配置 + **叠加后最高实际出价（Max Effective CPC）实时试算与红线预警**。
     - **双预算与最低门槛前置校验**：Daily Budget + Total Budget 双控量，SP / SB / SV 差异化最低出价与预算校验。
     - **搜词-拓词-否词闭环**：搜索词报告（Search Term Report）直连手动广告组一键拓词（Exact/Phrase/Broad）与一键否词；关键词采用「全局关键词页 + 广告组内关键词 Tab」双入口。
     - **创意提审闭环与 DSS**：SB / SV 素材库规范校验与提审流转（Phase 4）；DSS（Display Self-Serve 站内自助展示广告，Phase 5）。
3. **高密度作业体验 + 异步弹性底层**：
   - 表格单元格支持**极速内联编辑**（出价、预算、状态），前端乐观更新并维护行级同步状态机（`pending` / `synced` / `failed` + 一键重试）。
   - 批量操作支持固定值/百分比调价、调预算、启停及**跨活动复制结构**；`<= 100` 条同步快速汇总，`> 100` 条自动转 Redis Queue 异步任务。
   - Adapter 底层内置 **Redis 令牌桶限流（Rate Limit）+ 指数退避重试 + `idempotency_key` 幂等控制**；大表导出严禁同步阻塞，强制 OpenSpout + Redis Queue 流式生成 CSV/XLSX。
4. **多币种 BCMath 折算、全量归因指标与智能风控**：
   - 事实表按广告账号**原始币种**与**站点本地时区日期**落库；跨账号汇总按 `exchange_rates` 表使用 **BCMath** 实时折算至展示币种；操作与日志时间 UTC 存库、前端 Day.js 按偏好时区格式化。
   - 完整支持 **3D / 14D / 30D 归因窗口切换**，明确拆分 **Advertised SKU Sales（直接转化）** 与 **Other SKU Sales（关联带动转化）**，结合店铺总销售额核算 **ROAS / ACOS / TACoS / CTR / CPC / CVR**。
   - 趋势折线图支持**操作与异动打点（Event Annotations）**（人工调价、规则执行、Listing 改价、断货/丢 Buy Box），并分阶段交付自动化规则引擎（Dry-run + 审批确认）、PST/EST 分时调价（Dayparting）、预算熔断与钉钉 Webhook 告警、双边操作对账机制。
5. **高密度 B2B 工作台 UI/UX**：
   - 内置 **简体中文 / English** 双语切换与 **亮色 / 暗黑** 双主题（AntD Theme Algorithm 与 ECharts 主题联动）。
   - 数值列与 KPI 指标统一启用 `font-variant-numeric: tabular-nums` 且右对齐；复杂编辑/乘数试算/创意提审/详情优先使用右侧 **Drawer**。

---

## 2. 系统架构与模块划分

### 2.1 逻辑拓扑图
```mermaid
flowchart TB
    Browser["Browser (Vue 3 + AntD Vue 4 + ECharts + i18n + Dark/Light)"]
    Nginx["Nginx (Reverse Proxy / API Gateway)"]
    Frontend["frontend (Vite Dev / Static Assets)"]
    PHP["php-fpm (Laravel 12 API / Sanctum / RBAC / BCMath)"]
    Worker["queue-worker (Redis Queues: exports, bulk_ops, automation, sync, alerts)"]
    Scheduler["scheduler (Dayparting / Rules / BuyBox Check / Reconciliation / Cleanup)"]
    MySQL[("MySQL 8.0 (InnoDB utf8mb4)")]
    Redis[("Redis 7 (Cache / Queue / Rate Limiter / Lock)")]
    Adapter["AdPlatformAdapterInterface (WalmartConnectMockAdapter + RateLimit/Retry)"]
    DingTalk["DingTalk Webhook (Real / Mock Alert Sink)"]

    Browser --> Nginx
    Nginx -->|"/"| Frontend
    Nginx -->|"/api/*"| PHP
    PHP --> MySQL
    PHP --> Redis
    PHP --> Adapter
    Worker --> Redis
    Worker --> MySQL
    Worker --> Adapter
    Worker --> DingTalk
    Scheduler --> Redis
    Scheduler --> MySQL
```

### 2.2 业务模块划分
1. **租户、组织与权限中心（`Auth, Tenancy & IAM`）**
   - Sanctum Bearer Token 鉴权、平台超管多租户切换（`X-Tenant-Id`）
   - 部门/小组管理、用户管理、角色与菜单/按钮权限树（Spatie Teams + 动态路由 + `v-permission`）
   - 多维数据权限（平台 / 店铺 / 广告账号 / SKU / Campaign 级 Scope 过滤）
   - 全量审计日志（区分 `human` / `rule` / `external_sync`、前后快照、`diff`、执行结果、`api_latency_ms`）
   - 敏感操作主管审批流（Phase 5）
2. **系统设置与商品主数据（`Settings & Catalog`）**
   - 平台注册表（`ad_platforms`）、店铺（`stores`）、广告账号（`ad_accounts`：3P Seller / 1P Supplier、品牌、负责人、产品线）
   - API 凭证管理（`platform_credentials` 加密落库 + 脱敏回显 + 连通性测试）、汇率、租户默认币种/时区、系统字典、钉钉机器人 Webhook 配置
   - Walmart 商品主数据与 Retail Readiness 监控（`catalog_products`：Item ID、SKU、库存、Buy Box 状态、自然搜索排名、评分/评论数、Listing 完整度、品牌/产品线）
3. **多平台广告工作台（`Ad Operations` — 深度 Walmart Connect）**
   - 多账号聚合筛选（3P/1P、站点、店铺、品牌、负责人、产品线）
   - Campaign（SP Auto/Manual、SB、SV；双预算 + 最低出价前置校验 + 乘数最高实际出价实时试算）、AdGroup、Promoted Items、**关键词双入口**（全局关键词页 + AdGroup 下钻 Tab）、Negative Keywords
   - **极速内联编辑**（乐观更新 + `pending`/`synced`/`failed` 状态机 + 一键重试）
   - **跨层级批量操作**（固定值/百分比调价、调预算、启停、跨活动复制结构）
   - **搜词-拓词-否词闭环**（Search Term Report 筛选 → 一键拓词至指定 Manual AdGroup / 一键加否词）
   - **SB / SV 品牌与视频素材库及提审闭环**（Phase 4）
   - **DSS 站内自助展示广告**（Campaign / Line Item / 受众定向 / CPM 创意，Phase 5）
4. **自动化规则与风控智能层（`Automation & Risk Control` — Phase 4）**
   - 条件触发规则引擎（支持 **Dry-run 预演**与**审批确认模式**）
   - Buy Box & 库存自动联动引擎（断货/丢 Buy Box 自动暂停、恢复自动开启）
   - 分时调价与分时预算（Dayparting，按 PST/EST 24 小时矩阵执行）
   - 预算熔断与异常告警监控（消耗速率、CPC 飙升、CVR 断崖、API 同步失败 → 钉钉 Webhook 推送）
   - 双边操作对账引擎（Phase 5：定时同步外部 Ad Center 变更、冲突覆盖与外部变更标记）
5. **归因报表与数据分析（`Dashboard & Analytics` — Phase 3）**
   - 数据看板：8 大核心 KPI（Spend、Sales[直接+关联]、ROAS、ACOS、TACoS、CTR、CPC、CVR + 环比）、3D/14D/30D 归因切换、ECharts 多指标趋势图（日/周/月 + 对比期 + **操作/断货/改价事件自动打点**）
   - 多维下钻分析：平台 → 站点/店铺 → 3P/1P 账号 → 品牌/产品线/负责人 → Campaign → AdGroup → Keyword
   - Walmart 专项视图：Placement & Device 表现矩阵、效率象限散点图、转化漏斗
6. **导出与异步任务中心（`Async Tasks & Exports`）**
   - OpenSpout 流式异步导出（CSV / XLSX）与大批量变更/对账任务统一进度监控与鉴权下载

---

## 3. 数据库设计与核心 ER 表结构

### 3.1 核心 ER 关系图
```mermaid
erDiagram
    tenants ||--o{ departments : "organizes"
    tenants ||--o{ users : "has"
    tenants ||--o{ stores : "owns"
    tenants ||--o{ ad_accounts : "owns"
    tenants ||--o{ catalog_products : "manages"
    tenants ||--o{ automation_rules : "defines"
    tenants ||--o{ approval_requests : "governs"

    ad_platforms ||--o{ stores : "hosts"
    ad_platforms ||--o{ ad_accounts : "hosts"
    stores ||--o{ ad_accounts : "links"
    stores ||--o{ catalog_products : "lists"
    stores ||--o{ store_daily_sales : "earns"

    ad_accounts ||--o{ ad_campaigns : "contains"
    ad_campaigns ||--o{ ad_groups : "contains"
    ad_groups ||--o{ ad_items : "promotes"
    catalog_products ||--o{ ad_items : "maps"
    ad_groups ||--o{ ad_keywords : "targets"
    ad_campaigns ||--o{ ad_negative_keywords : "excludes_c"
    ad_groups ||--o{ ad_negative_keywords : "excludes_g"
    ad_campaigns ||--o{ ad_creatives : "uses_sb_sv"

    ad_accounts ||--o{ ad_daily_metrics : "aggregates"
    ad_campaigns ||--o{ ad_placement_daily_metrics : "breaks_down"
    ad_groups ||--o{ ad_search_term_metrics : "generates"
    ad_accounts ||--o{ ad_event_annotations : "marks"
```

### 3.2 数据库通用规范
- 引擎与字符集：`InnoDB`，`utf8mb4` / `utf8mb4_unicode_ci`。
- 精度规范：花费、销售额、预算 `DECIMAL(14,2)`；出价、CPC、CPM、出价乘数、汇率 `DECIMAL(12,4)`；评分 `DECIMAL(3,2)`。
- 幂等性约束：所有迁移可安全回滚重放；所有 Seeder 均通过自然业务键 `updateOrCreate` / `upsert` 实现严格幂等。

### 3.3 核心表清单（按业务域分层）

#### A. 租户、组织、权限、审批与审计域（Phase 1 / Phase 5）
| 表名 | 核心字段 | 索引与说明 |
| :--- | :--- | :--- |
| `tenants` | `id`, `code` (unique), `name`, `status`, `default_currency` (USD), `default_timezone` (America/Los_Angeles), `settings` (JSON: 熔断阈值、审批阈值、钉钉配置等), `timestamps`, `softDeletes` | 租户主表 |
| `departments` | `id`, `tenant_id`, `parent_id`, `name`, `leader_user_id`, `sort_order`, `timestamps`, `softDeletes` | 部门/小组树 |
| `users` | `id`, `tenant_id` (nullable), `department_id` (nullable), `name`, `email` (unique), `password`, `is_platform_admin`, `status`, `locale` (zh-CN/en-US), `theme` (light/dark), `timezone`, `last_login_at`, `timestamps`, `softDeletes` | `INDEX (tenant_id, department_id, status)` |
| `roles` / `permissions` / `model_has_roles` / `role_has_permissions` | Spatie Teams (`tenant_id`)；`permissions` 扩展 `type` (`menu`/`button`/`api`), `parent_id`, `route_path`, `component`, `icon`, `sort_order`, `i18n_key` | 动态路由与 `v-permission` 元数据 |
| `data_permission_scopes` | `id`, `tenant_id`, `subject_type` (`role`/`department`/`user`), `subject_id`, `scope_mode` (`all`/`custom`), `platform_ids` (JSON), `store_ids` (JSON), `ad_account_ids` (JSON), `sku_list` (JSON nullable), `campaign_ids` (JSON nullable), `timestamps` | `UNIQUE (tenant_id, subject_type, subject_id)` |
| `audit_logs` | `id`, `tenant_id`, `actor_type` (`human`/`rule`/`system`/`external_sync`), `user_id` (nullable), `actor_name`, `module`, `action`, `auditable_type`, `auditable_id`, `before_snapshot` (JSON), `after_snapshot` (JSON), `diff` (JSON), `execution_status` (`success`/`failed`/`pending_approval`), `api_latency_ms` (INT nullable), `error_message` (TEXT nullable), `ip_address`, `trace_id`, `created_at` | `INDEX (tenant_id, created_at)`, `INDEX (tenant_id, auditable_type, auditable_id)`, `INDEX (tenant_id, actor_type)` |
| `approval_requests` *(Phase 5)* | `id`, `tenant_id`, `requester_id`, `approver_id`, `trigger_type` (`sensitive_op`/`rule_action`), `action_type`, `target_summary`, `payload` (JSON), `risk_reason`, `status` (`pending`/`approved`/`rejected`/`executed`/`expired`), `decision_note`, `decided_at`, `executed_at`, `timestamps` | `INDEX (tenant_id, status, created_at)` |

#### B. 平台接入、系统设置与商品 Retail Readiness 域（Phase 1 / Phase 2）
| 表名 | 核心字段 | 索引与说明 |
| :--- | :--- | :--- |
| `ad_platforms` | `id`, `code` (unique), `name`, `is_enabled`, `capabilities` (JSON), `adapter_class`, `timestamps` | 全局平台注册表（首批启用 `walmart_connect`） |
| `stores` | `id`, `tenant_id`, `platform_id`, `code`, `name`, `marketplace` (`US`/`CA`/`MX`), `seller_type` (`3p_seller`/`1p_supplier`), `seller_id`, `currency`, `timezone`, `status`, `timestamps`, `softDeletes` | `UNIQUE (tenant_id, platform_id, code)` |
| `platform_credentials` | `id`, `tenant_id`, `platform_id`, `name`, `auth_type`, `credentials_encrypted` (TEXT, `encrypted:array`), `status`, `expires_at`, `last_verified_at`, `timestamps`, `softDeletes` | 密文落库、脱敏展示 |
| `ad_accounts` | `id`, `tenant_id`, `platform_id`, `store_id`, `credential_id`, `external_id`, `name`, `account_type` (`3p_seller`/`1p_supplier`), `brand`, `product_line`, `owner_user_id`, `marketplace`, `currency`, `timezone`, `status`, `sync_status`, `last_synced_at`, `extra_attributes` (JSON), `timestamps`, `softDeletes` | `UNIQUE (tenant_id, platform_id, external_id)`, `INDEX (tenant_id, account_type, brand, owner_user_id)` |
| `exchange_rates` | `id`, `tenant_id` (nullable), `from_currency`, `to_currency`, `rate` (`DECIMAL(12,4)`), `effective_date`, `timestamps` | `UNIQUE (tenant_id, from_currency, to_currency, effective_date)` |
| `system_dictionaries` | `id`, `tenant_id` (nullable), `group_code`, `item_key`, `label_zh`, `label_en`, `sort_order`, `is_active`, `extra` (JSON), `timestamps` | `UNIQUE (tenant_id, group_code, item_key)` |
| `catalog_products` | `id`, `tenant_id`, `store_id`, `item_id` (Walmart Item ID), `sku`, `title`, `brand`, `product_line`, `category_name`, `image_url`, `price` (`DECIMAL(14,2)`), `inventory_qty` (INT), `stock_status` (`in_stock`/`low_stock`/`out_of_stock`), `has_buy_box` (bool), `buy_box_price` (`DECIMAL(14,2)` nullable), `organic_rank` (INT nullable, `<= 128` 具备 Search In-grid 资格), `category_match` (bool), `rating` (`DECIMAL(3,2)`), `review_count` (INT), `listing_score` (`TINYINT`, 0-100), `retail_ready` (bool), `auto_pause_on_stockout` (bool), `last_checked_at`, `timestamps` | `UNIQUE (tenant_id, store_id, item_id)`, `INDEX (tenant_id, sku)`, `INDEX (tenant_id, has_buy_box, stock_status)` |

#### C. 广告业务核心实体域（Phase 2 / Phase 4 / Phase 5）
| 表名 | 核心字段 | 索引与说明 |
| :--- | :--- | :--- |
| `ad_campaigns` | `id`, `tenant_id`, `platform_id`, `ad_account_id`, `external_id`, `name`, `campaign_type` (`sponsored_products`/`sponsored_brands`/`sponsored_videos`/`dss`), `targeting_type` (`auto`/`manual`/`audience`), `status` (`enabled`/`paused`/`scheduled`/`ended`/`proposal`), `daily_budget` (`DECIMAL(14,2)`), `total_budget` (`DECIMAL(14,2)` nullable), `budget_rollover` (bool), `start_date`, `end_date`, `sync_state` (`synced`/`pending`/`failed`), `sync_error` (VARCHAR nullable), `last_synced_at`, `external_updated_at` (nullable), `extra_attributes` (JSON: `placement_multipliers`, `platform_multipliers`, `bidding_strategy`, `dayparting_enabled`), `timestamps`, `softDeletes` | `UNIQUE (ad_account_id, external_id)`, `INDEX (tenant_id, ad_account_id, status, campaign_type)` |
| `ad_groups` | `id`, `tenant_id`, `ad_account_id`, `campaign_id`, `external_id`, `name`, `status`, `default_bid` (`DECIMAL(12,4)`), `sync_state`, `sync_error`, `extra_attributes` (JSON), `timestamps`, `softDeletes` | `UNIQUE (ad_account_id, external_id)`, `INDEX (tenant_id, campaign_id, status)` |
| `ad_items` | `id`, `tenant_id`, `ad_account_id`, `campaign_id`, `ad_group_id`, `catalog_product_id` (nullable), `external_id`, `item_id`, `sku`, `title`, `bid` (`DECIMAL(12,4)` nullable), `status`, `paused_by_guard` (bool, 标记由 Buy Box/库存联动自动暂停以便恢复开启), `sync_state`, `sync_error`, `extra_attributes` (JSON), `timestamps`, `softDeletes` | `INDEX (tenant_id, ad_group_id, status)`, `INDEX (tenant_id, catalog_product_id)` |
| `ad_keywords` | `id`, `tenant_id`, `ad_account_id`, `campaign_id`, `ad_group_id`, `external_id`, `keyword_text`, `match_type` (`exact`/`phrase`/`broad`), `bid` (`DECIMAL(12,4)`), `status`, `sync_state`, `sync_error`, `extra_attributes` (JSON), `timestamps`, `softDeletes` | `INDEX (tenant_id, ad_group_id, match_type, status)`, `INDEX (tenant_id, ad_account_id, keyword_text)` |
| `ad_negative_keywords` | `id`, `tenant_id`, `ad_account_id`, `campaign_id`, `ad_group_id` (nullable), `external_id`, `keyword_text`, `match_type` (`negative_exact`/`negative_phrase`), `status`, `sync_state`, `timestamps`, `softDeletes` | `INDEX (tenant_id, campaign_id, ad_group_id)` |
| `ad_creatives` *(Phase 4)* | `id`, `tenant_id`, `ad_account_id`, `campaign_id` (nullable), `creative_type` (`sb_banner`/`sv_video`/`dss_display`), `name`, `headline`, `brand_name`, `logo_url`, `media_url`, `media_meta` (JSON: 尺寸/时长/大小校验结果), `click_url`, `review_status` (`draft`/`pending_review`/`approved`/`rejected`), `rejection_reason` (TEXT nullable), `submitted_at`, `reviewed_at`, `timestamps`, `softDeletes` | `INDEX (tenant_id, ad_account_id, review_status)` |
| `dss_line_items` *(Phase 5)* | `id`, `tenant_id`, `ad_account_id`, `campaign_id`, `external_id`, `name`, `billing_model` (`cpm`), `cpm_bid` (`DECIMAL(12,4)`), `budget` (`DECIMAL(14,2)`), `audience_segments` (JSON), `placement_slots` (JSON), `creative_id`, `status`, `sync_state`, `timestamps`, `softDeletes` | DSS 站内自助展示广告投放单元 |

#### D. 日粒度事实表、搜索词报告与趋势打点域（Phase 2 / Phase 3）
| 表名 | 核心字段 | 索引与说明 |
| :--- | :--- | :--- |
| `ad_daily_metrics` | `id`, `tenant_id`, `platform_id`, `account_id`, `metric_date`, `entity_type` (`account`/`campaign`/`ad_group`/`item`/`keyword`/`dss_line_item`), `entity_id`, `currency`, `impressions`, `clicks`, `spend` (`DECIMAL(14,2)`), `advertised_sales_3d`, `other_sales_3d`, `sales_3d`, `orders_3d`, `units_3d`, `advertised_sales_14d`, `other_sales_14d`, `sales_14d`, `orders_14d`, `units_14d`, `advertised_sales_30d`, `other_sales_30d`, `sales_30d`, `orders_30d`, `units_30d`, `timestamps` | **强制复合索引**：`INDEX (account_id, metric_date, entity_type)`；`UNIQUE (account_id, metric_date, entity_type, entity_id)`；`INDEX (tenant_id, metric_date, entity_type)`；完整区分 Advertised SKU Sales 与 Other SKU Sales |
| `ad_placement_daily_metrics` | `id`, `tenant_id`, `account_id`, `campaign_id`, `metric_date`, `placement_type` (`search_ingrid`/`buy_box`/`item_page`/`home_page`/`search_carousel`), `device_type` (`desktop`/`mobile`/`app`), `currency`, `impressions`, `clicks`, `spend`, `advertised_sales_3d`, `other_sales_3d`, `sales_3d`, `orders_3d`, `advertised_sales_14d`, `other_sales_14d`, `sales_14d`, `orders_14d`, `advertised_sales_30d`, `other_sales_30d`, `sales_30d`, `orders_30d`, `timestamps` | `UNIQUE (account_id, campaign_id, metric_date, placement_type, device_type)` |
| `ad_search_term_metrics` | `id`, `tenant_id`, `account_id`, `campaign_id`, `ad_group_id`, `metric_date`, `search_term`, `source_type` (`auto`/`keyword`), `source_keyword_id` (nullable), `currency`, `impressions`, `clicks`, `spend`, `sales_3d`, `orders_3d`, `sales_14d`, `orders_14d`, `sales_30d`, `orders_30d`, `harvested_status` (`none`/`harvested`/`negated`), `timestamps` | `INDEX (tenant_id, account_id, metric_date)`, `INDEX (tenant_id, ad_group_id, search_term)`；支撑「搜词-拓词-否词」闭环 |
| `store_daily_sales` | `id`, `tenant_id`, `store_id`, `metric_date`, `currency`, `total_sales` (`DECIMAL(14,2)`), `total_orders`, `organic_sales` (`DECIMAL(14,2)`), `timestamps` | `UNIQUE (store_id, metric_date)`；用于精确核算 **TACoS = Ad Spend / Store Total Sales** |
| `ad_event_annotations` | `id`, `tenant_id`, `account_id`, `entity_type`, `entity_id` (nullable), `event_date` (DATE), `event_at` (TIMESTAMP), `event_type` (`manual_bid_change`/`budget_change`/`rule_executed`/`listing_price_change`/`stockout`/`lost_buy_box`/`external_sync`), `title`, `detail` (JSON), `actor_name`, `timestamps` | `INDEX (tenant_id, account_id, event_date)`；自动在 ECharts 趋势图叠加事件打点 |

#### E. 自动化规则、分时调价、告警、对账与异步任务域（Phase 2 / Phase 4 / Phase 5）
| 表名 | 核心字段 | 索引与说明 |
| :--- | :--- | :--- |
| `async_tasks` *(Phase 2)* | `id`, `tenant_id`, `user_id`, `task_type`, `format`, `idempotency_key` (nullable), `status`, `progress`, `total_rows`, `processed_rows`, `payload` (JSON), `result_summary` (JSON), `file_path`, `file_name`, `file_size`, `error_message`, `started_at`, `finished_at`, `expires_at`, `timestamps` | 统一承载 OpenSpout 导出、大批量变更与对账任务 |
| `automation_rules` *(Phase 4)* | `id`, `tenant_id`, `name`, `entity_type` (`campaign`/`ad_group`/`keyword`/`search_term`/`item`), `scope_filter` (JSON), `conditions` (JSON: 窗口天数、指标、比较符、阈值), `actions` (JSON: 调价%/固定值、调预算%、加否词、启停), `execution_mode` (`auto`/`approval`/`dry_run`), `schedule_cron`, `cooldown_hours`, `is_enabled`, `last_run_at`, `timestamps`, `softDeletes` | 规则配置主表 |
| `automation_rule_runs` *(Phase 4)* | `id`, `tenant_id`, `rule_id`, `run_mode` (`auto`/`approval`/`dry_run`), `matched_count`, `executed_count`, `skipped_count`, `preview_items` (JSON), `status`, `started_at`, `finished_at`, `timestamps` | Dry-run 预演与执行历史追踪 |
| `dayparting_schedules` *(Phase 4)* | `id`, `tenant_id`, `ad_account_id`, `campaign_id`, `timezone` (`America/Los_Angeles`/`America/New_York`), `mode` (`bid_multiplier`/`budget_pacing`), `hourly_matrix` (JSON: `7 x 24` 系数矩阵), `is_enabled`, `last_applied_hour`, `timestamps` | 分时调价与分时预算计划 |
| `alert_rules` & `alert_logs` *(Phase 4)* | 告警规则（`burn_rate`/`cpc_spike`/`cvr_drop`/`api_failure`、阈值、钉钉 Webhook URL 加密存储）+ 告警触发记录与发送回执 | 预算熔断与钉钉实时告警 |
| `reconciliation_logs` *(Phase 5)* | `id`, `tenant_id`, `ad_account_id`, `sync_mode` (`incremental`/`full`), `external_changes_count`, `overwritten_count`, `conflicts` (JSON), `status`, `started_at`, `finished_at`, `timestamps` | 双边操作对账日志与外部变更追踪 |

---

## 4. Walmart Connect 关键业务规则与算法契约

### 4.1 竞价乘数最高实际出价（Max Effective CPC）实时核算公式
Walmart Connect 允许对单个 Campaign 同时配置 **Placement Multiplier（版位乘数）** 与 **Platform/Device Multiplier（设备乘数）**，两者按**复利叠乘**生效：

$$\text{Max Effective Bid} = \text{Base Bid} \times \left(1 + \frac{\max(\text{Placement Multipliers})}{100}\right) \times \left(1 + \frac{\max(\text{Platform Multipliers})}{100}\right)$$

- **示例**：基准出价 `\$1.50`，`Search In-grid +50%`，`Mobile +40%`，则最高实际出价为 `1.50 × 1.50 × 1.40 = \$3.15`（涨幅 `+110%`）。
- **前后端双校验**：
  - 前端配置 Drawer 实时展示「各版位 × 各设备」交叉实际出价矩阵，并高亮最高实际出价；当实际出价超过基准出价 `2.5x` 或租户安全红线时弹出醒目预警。
  - 后端使用 **BCMath** 校验 Walmart 规则：单个乘数范围 `0% ~ 900%`；SP 最低出价 `\$0.20`（Auto）/ `\$0.30`（Manual），SB 最低出价 `\$0.50`；SP 最低日预算 `\$10.00`、最低总预算 `\$50.00`（可随字典配置调整）。

### 4.2 Retail Readiness 与自然排名 Top 128 准入校验
- 选品创建 Campaign / 添加 Promoted Item 时，校验 `catalog_products`：
  1. `stock_status === 'in_stock'` 且 `has_buy_box === true`（否则提示「无 Buy Box 或断货，投放将无曝光」）
  2. `organic_rank <= 128 && category_match === true`（否则提示「自然排名未进前 128 或类目不匹配，不满足 Search In-grid 准入条件」）
  3. `rating >= 3.5 && review_count >= 10 && listing_score >= 80`（综合 Retail Readiness 红/黄/绿灯评估）

### 4.3 极速内联编辑与异步状态机 + API 限流重试
- 列表页内联修改出价/预算/状态时：
  1. 前端生成 `idempotency_key`（UUID），立即乐观更新 UI 并将该行状态置为 `pending`（微加载指示器）。
  2. 后端校验权限 + 限流桶（Redis Sliding Window / Token Bucket，按 `ad_account_id` 限制每秒写入配额），调用 `AdPlatformAdapterInterface`（内置指数退避重试 `200ms -> 600ms -> 1800ms`），落库并写入 `audit_logs` 与 `ad_event_annotations`。
  3. 成功置 `sync_state = 'synced'`；若模拟/真实限流或平台拒绝则置 `sync_state = 'failed'` 并保存 `sync_error`，前端行尾呈现错误提示与「一键重试」按钮。

### 4.4 BCMath 全量归因指标公式
- `Sales = Advertised SKU Sales + Other SKU Sales`（随当前选中归因窗口 `3d`/`14d`/`30d` 切换）
- `ROAS = Sales / Spend`
- `ACOS = (Spend / Sales) × 100%`
- `TACoS = (Spend / Store Total Sales) × 100%`
- `CTR = (Clicks / Impressions) × 100%`
- `CPC = Spend / Clicks`
- `CVR = (Orders / Clicks) × 100%`

---

## 5. API 契约规范

### 5.1 公共约定
- Base URL：`/api/v1`；鉴权：`Authorization: Bearer <sanctum_token>`
- 公共 Header：`Accept-Language: zh-CN|en-US`、`X-Tenant-Id`（仅平台超管生效）、`X-Display-Currency`、`X-Idempotency-Key`（写操作幂等键）
- 统一响应信封与错误码：
  - 成功：`{ "code": 0, "message": "ok", "data": ..., "meta": { "trace_id": "...", "timestamp": "..." } }`
  - 错误码：`40001` 参数校验、`40101` 未认证、`40301` 越权/数据范围不足、`40401` 不存在、`40901` 幂等/锁冲突、`42901` API 限流、`50001` 内部异常

### 5.2 核心端点总览
| 域 | 关键端点 | 所属阶段 |
| :--- | :--- | :--- |
| **健康检查** | `GET /health` | Phase 0 |
| **鉴权与租户** | `POST /auth/login`, `POST /auth/logout`, `GET /auth/me`, `PATCH /auth/preferences`, `CRUD /admin/tenants` | Phase 1 |
| **IAM & 审计** | `CRUD /iam/departments`, `/iam/users`, `/iam/roles`, `GET /iam/permissions/tree`, `GET/PUT /iam/data-scopes`, `GET /audit-logs` | Phase 1 |
| **系统设置** | `GET /settings/platforms`, `CRUD /settings/stores`, `/settings/credentials` (+ `POST /{id}/test`), `/settings/ad-accounts`, `GET/PUT /settings/exchange-rates`, `GET/PUT /settings/tenant`, `CRUD /settings/dictionaries` | Phase 1 |
| **商品与就绪度** | `GET /catalog/products`, `POST /catalog/products/check-readiness`, `PATCH /catalog/products/{id}/guard` | Phase 2 / 4 |
| **广告核心列表** | `CRUD /ads/campaigns`, `PATCH /ads/campaigns/{id}/inline`, `POST /ads/campaigns/{id}/retry-sync`, `PUT /ads/campaigns/{id}/multipliers`, `POST /ads/campaigns/batch`, `POST /ads/campaigns/{id}/clone` | Phase 2 |
| | `CRUD /ads/ad-groups`, `CRUD /ads/items`, `CRUD /ads/keywords`（全局 + 按 `ad_group_id` 下钻）, `CRUD /ads/negative-keywords`（均支持 `/inline`、`/batch`、`/retry-sync`） | Phase 2 |
| **搜词闭环** | `GET /ads/search-terms`, `POST /ads/search-terms/harvest`, `POST /ads/search-terms/negate` | Phase 2 |
| **导出与任务** | `POST /exports`, `GET /tasks`, `GET /tasks/{id}`, `GET /tasks/{id}/download` | Phase 2 |
| **看板与分析** | `GET /dashboard/kpi`, `GET /dashboard/trends`（含 `annotations` 事件打点）, `GET /analytics/drilldown`, `GET /analytics/placements`, `GET /analytics/quadrant`, `GET /analytics/funnel` | Phase 3 |
| **智能与创意** | `CRUD /automation/rules` (+ `POST /{id}/dry-run`), `GET /automation/rule-runs`, `CRUD /automation/dayparting`, `CRUD /alerts/rules` (+ `POST /test-dingtalk`), `GET /alerts/logs`, `CRUD /ads/creatives` (+ `POST /{id}/submit`, `POST /{id}/mock-review`) | Phase 4 |
| **审批、对账与 DSS** | `GET /approvals`, `POST /approvals/{id}/approve`, `POST /approvals/{id}/reject`, `POST /reconciliation/run`, `GET /reconciliation/logs`, `CRUD /ads/dss/line-items` | Phase 5 |

---

## 6. Monorepo 目录树规划

```text
advertising-system/
├── .github/workflows/ci.yml             # Pint + PHPUnit & vue-tsc + Vite build
├── .gitattributes                       # 强制源码/YAML/Dockerfile/sh 为 LF
├── .gitignore
├── README.md
├── docker-compose.yml                   # 7 服务编排
├── docs/architecture.md                 # 本文档
├── docker/
│   ├── nginx/default.conf
│   └── php/{Dockerfile,php.ini}         # PHP 8.4-FPM + pdo_mysql,redis,bcmath,zip,pcntl
├── backend/                             # Laravel 12 (strict_types=1)
│   ├── app/
│   │   ├── Console/Commands/            # Mock 日同步、规则调度、Dayparting、熔断检测、对账、清理
│   │   ├── Domain/
│   │   │   ├── AdPlatform/              # Contracts, WalmartConnectMockAdapter, RateLimiter, MultiplierCalculator
│   │   │   ├── Analytics/               # KPI(含TACoS/拆分销售), 趋势打点, 下钻, Placement, 象限, 漏斗
│   │   │   ├── Approval/                # 敏感操作审批引擎 (Phase 5)
│   │   │   ├── Audit/                   # AuditLogger & EventAnnotationRecorder
│   │   │   ├── Automation/              # RuleEngine(Dry-run), BuyBoxGuard, Dayparting, CircuitBreaker, DingTalk
│   │   │   ├── Export/                  # OpenSpout 流式导出工厂
│   │   │   ├── Reconciliation/          # 双边同步对账引擎 (Phase 5)
│   │   │   └── Tenancy/                 # TenantContext, DataScopeResolver
│   │   ├── Http/{Controllers/Api/V1,Middleware,Requests,Resources}
│   │   ├── Jobs/                        # GenerateAdExportJob, ProcessBulkAdMutationJob, RunAutomationRuleJob 等
│   │   ├── Models/{Concerns,Scopes}     # TenantScope, AdDataScope
│   │   └── Support/                     # ApiResponse, MetricsCalculator(BCMath), CurrencyConverter
│   ├── database/{migrations,seeders}
│   └── tests/Feature/
└── frontend/                            # Vue 3 + TS + Vite + AntD Vue v4 + ECharts + vue-i18n
    └── src/
        ├── api/
        ├── components/
        │   ├── ProTable/                # 多条件筛选、列自定义、内联编辑、同步状态机、批量工具栏、导出
        │   ├── MultiplierCalculator/    # Walmart 版位×设备最高实际出价实时核算矩阵
        │   ├── RetailReadinessBadge/    # Top128/BuyBox/库存/评分就绪度提示组件
        │   ├── MetricNumber/            # tabular-nums 数值与环比组件
        │   └── Charts/                  # ECharts 双主题自适应 + Event Annotations 打点组件
        ├── directives/permission.ts
        ├── i18n/{zh-CN,en-US}
        ├── layouts/
        ├── router/
        ├── stores/
        └── views/
            ├── auth/
            ├── dashboard/               # 8 大 KPI + 归因/币种切换 + 带打点趋势图
            ├── analytics/               # 多维下钻、Placement 矩阵、效率象限、转化漏斗
            ├── ads/                     # Campaigns, AdGroups, Items, Keywords(全局+下钻), NegativeKeywords, SearchTerms, Creatives, DSS
            ├── automation/              # 规则引擎(含Dry-run), Dayparting 24×7 矩阵, 熔断告警中心
            ├── approvals/               # 主管审批中心与双边对账日志
            ├── tasks/                   # 导出与异步任务中心
            ├── iam/                     # 部门/用户/角色/数据权限/审计日志
            └── settings/                # 租户/平台/店铺/3P-1P账号/加密凭证/汇率时区/字典/钉钉配置
```

---

## 7. 六阶段实施计划与验收标准

每个 Phase 在独立特性分支开发，按原子子任务遵循 Conventional Commits 提交；完成后自检迁移/Seeder 幂等性、PHPUnit、Pint、`vue-tsc` 与前端构建，经您确认后合并回 `main`。

### Phase 0：基础工程与环境基座（`feat/phase-0-foundation`）
- 仓库必备文件（`.gitignore`、`.gitattributes`、`.github/workflows/ci.yml`、`README.md`）。
- 7 服务 `docker-compose.yml` 与 PHP 8.4 Dockerfile（`pdo_mysql`、`redis`、`bcmath`、`zip`、`pcntl`）。
- Laravel 12 后端脚手架（`strict_types`、Sanctum、Spatie Permission、OpenSpout、Pint、`ApiResponse`、`TraceIdMiddleware`、`GET /api/v1/health`）。
- Vue 3 + TS + AntD Vue v4 + ECharts + Day.js + `vue-i18n`（中/英双语）+ 亮/暗双主题脚手架与健康联调页。

### Phase 1：多租户基座、组织权限、数据隔离、审计与系统设置（`feat/phase-1-rbac`）
- 多租户 `TenantScope` + `ResolveTenantContext` + Spatie Teams + 平台超管租户切换。
- 部门/小组、用户、角色、菜单/按钮权限树、前端动态路由与 `v-permission`。
- 多维数据权限隔离（平台 / 店铺 / 广告账号 + 预留 SKU / Campaign 扩展）与 `AdDataScope`。
- 增强审计日志（区分 `human`/`rule`/`external_sync`、前后快照、`diff`、`api_latency_ms`）。
- 系统设置：租户管理、平台注册表、店铺、3P Seller / 1P Supplier 广告账号（含品牌/负责人/产品线）、API 凭证加密管理与脱敏测试、汇率/币种/时区、字典管理、前端高密度 B2B 主框架与幂等基础 Seeder。

### Phase 2：Walmart Connect 核心工作台、90 天仿真引擎与异步导出（`feat/phase-2-walmart-ads`）
- `AdPlatformAdapterInterface` + `WalmartConnectMockAdapter`（内置 Redis 限流、指数退避重试、`idempotency_key`）。
- 核心表迁移与 90 天高仿真幂等 Seeder（2 租户、3P/1P 账号、US/CA/MX 多币种、`catalog_products` 库存/Buy Box/Top128 排名、`ad_daily_metrics` 直接/关联销售、店铺总销售、`ad_placement_daily_metrics`、`ad_search_term_metrics`、模拟事件打点）。
- 统一 `ProTable` + **极速内联编辑（乐观更新 + `pending`/`synced`/`failed` 状态机 + 一键重试）**。
- Campaign（双预算 + 最低出价前置校验 + **竞价乘数最高实际出价实时试算矩阵** + 跨活动复制结构）、AdGroup、Promoted Items（选品 **Retail Readiness 与自然排名 Top 128 校验**）、**关键词双入口**（全局页 + AdGroup 下钻 Tab）、Negative Keywords、**搜索词报告（一键拓词 / 一键否词）**。
- 批量操作（固定值/百分比调价、调预算、启停；`<= 100` 同步 / `> 100` 异步）+ OpenSpout 流式 CSV/XLSX 导出与「导出与任务中心」。

### Phase 3：归因数据看板、事件打点与多维分析（`feat/phase-3-analytics`）
- 数据看板：8 大核心 KPI（Spend、Sales[Advertised + Other SKU 拆分]、ROAS、ACOS、TACoS、CTR、CPC、CVR + 环比）、3D/14D/30D 归因切换、展示币种切换。
- ECharts 多指标叠加趋势图（日/周/月切换、对比周期叠加、**自动叠加人工调价/规则执行/Listing 改价/断货事件打点**、双主题同步）。
- 多维下钻分析（平台 → 站点/店铺 → 3P/1P 账号 → 品牌/产品线/负责人 → Campaign → AdGroup → Keyword）、Walmart Placement & Device 表现矩阵、效率象限散点图、转化漏斗。

### Phase 4：自动化风控智能层、Buy Box 联动与 SB/SV 创意提审（`feat/phase-4-automation`）
- **Buy Box & 库存联动引擎**：定时巡检与手动触发模拟，实现断货/丢失 Buy Box 自动暂停广告、恢复后自动开启，并记录审计与趋势图打点。
- **自动化规则引擎**：可视化规则配置器、**Dry-run 预演模式**（查看命中清单与预计改动但不落库）、审批确认模式与自动执行调度。
- **分时调价与分时预算（Dayparting）**：PST/EST 24×7 小时系数矩阵编辑器与定时调度执行。
- **预算熔断与异常告警**：消耗速率、CPC 飙升、CVR 骤降、API 失败监控 + 钉钉 Webhook 机器人推送（支持真实 Webhook 与本地 Mock 推送日志）。
- **SB / SV 品牌与视频创意素材库及提审闭环**：素材规范前置校验 → 提审状态追踪 → 驳回原因透出 → 修改重提。

### Phase 5：企业级审批、双边对账与 DSS 展示广告（`feat/phase-5-enterprise-dss`）
- **敏感操作主管审批流**：超阈值上调预算、批量暂停核心计划等高风险动作自动进入审批中心，主管批准后执行并写入审计链；细化至 SKU / Campaign 级数据权限开关。
- **双边操作对账机制**：定时全量/增量同步外部 Ad Center 变更，覆盖本地脏数据、标注外部变更徽标并记录对账冲突日志。
- **DSS（Display Self-Serve 站内自助展示广告）**：CPM 计费模型、Line Item / 受众定向 / 展示创意管理及专属报表并入统一看板。
