# 企业级跨境电商多平台广告管理后台系统 — 架构设计文档

> **版本**：v1.0  
> **状态**：待评审确认（Phase 0 实施前基线）  
> **定位**：多租户 SaaS 跨境广告运营工作台（多平台 Adapter 可扩展架构，V1 深度接入 **Walmart Connect**）

---

## 1. 架构总览与核心设计原则

### 1.1 技术栈与运行环境
| 层级 | 技术选型 | 强制约束 |
| :--- | :--- | :--- |
| **后端** | PHP 8.4 + Laravel 12 | 全量启用 `declare(strict_types=1);`；Laravel Sanctum（Bearer Token 鉴权）；`spatie/laravel-permission`（`teams=true`）；OpenSpout 异步导出；BCMath 金额与指标运算 |
| **前端** | Vue 3 (`<script setup>`) + TypeScript + Vite | Pinia + Vue Router 4 + Ant Design Vue v4 + Apache ECharts + Axios + Day.js (`utc`/`timezone`) + `vue-i18n`（中/英双语）+ 亮/暗双主题（AntD Theme Algorithm） |
| **存储与中间件** | MySQL 8.0 (`InnoDB`, `utf8mb4_unicode_ci`) + Redis 7 | 金额/预算 `DECIMAL(14,2)`，出价/乘数/汇率/CPC `DECIMAL(12,4)`；Redis 承载缓存、队列（`exports` / `bulk_ops` / `default`）与分布式锁 |
| **本地容器编排** | Docker Compose（7 服务） | `nginx`、`php-fpm`、`queue-worker`、`scheduler`、`mysql`、`redis`、`frontend`；PHP 预装 `pdo_mysql`、`redis`、`bcmath`、`zip`、`pcntl` |

### 1.2 核心架构决策（已确认）
1. **多租户 SaaS 隔离 + 租户内三维数据权限**：
   - 采用「共享数据库 + `tenant_id` 行级硬隔离」模式，所有租户业务表强制挂载 `TenantScope`（Global Scope）及写入自动填充。
   - RBAC 启用 `spatie/laravel-permission` 的 `teams` 模式（`team_foreign_key = 'tenant_id'`），角色与权限天然按租户隔离。
   - 支持 **平台超级管理员（Platform Super Admin）** 管理多租户、全局广告平台与全局字典，并可通过请求头 `X-Tenant-Id` 显式切换操作租户；普通租户用户登录即锁定所属 `tenant_id`，无需子域名配置。
   - 租户内部提供二级数据权限隔离：支持按 **广告平台（Platform）/ 店铺（Store）/ 广告账号（AdAccount）** 配置「角色默认范围 + 用户显式覆盖」，由后端 `AdDataScope` 在查询层强制注入过滤。
2. **多平台统一抽象 + V1 重度 Walmart Connect**：
   - 主干统一模型：`Platform -> Store -> AdAccount -> Campaign -> AdGroup -> PromotedItem / Keyword / NegativeKeyword`。
   - 通过 `AdPlatformAdapterInterface` + `PlatformAdapterManager` 解耦平台差异，V1 启用并深度实现 **Walmart Connect**（SP Auto/Manual、SB、Promoted Items、Keywords、Negative Keywords、Placement/Device 出价乘数、Placement 独立日粒度统计表、3/14/30 天归因窗口切换）。
   - 无真实沙箱凭证时，通过 `MockPlatformAdapter` + 高仿真 90 天幂等 Seeder 提供完整闭环体验。
3. **多币种 BCMath 折算与多时区口径**：
   - `ad_daily_metrics` 与 `ad_placement_daily_metrics` 均按广告账号**原始币种**存储金额；跨账号汇总与看板查询时，按币种分组聚合后再依据 `exchange_rates` 表通过 **BCMath** 实时折算至租户默认展示币种（或前端当前切换币种），杜绝浮点精度误差。
   - 事实表 `metric_date` 严格按广告账号所属**站点本地时区**落日（如 Walmart US: `America/Los_Angeles`、CA: `America/Toronto`、MX: `America/Mexico_City`）；操作日志、异步任务与系统时间统一按 UTC 存库，前端使用 Day.js 按租户/用户偏好时区格式化展示。
4. **写操作同步与异步任务统一调度**：
   - 单条编辑（改价、调预算、启停、修改位置乘数、增删否定词）走同步数据库事务 + `AdPlatformAdapterInterface` 同步 + 审计日志落库。
   - 批量操作（批量启停/调预算/调出价）在 `<= 100` 条时同步执行并返回逐条结果汇总；超过阈值（`> 100` 条）自动转入 Redis Queue 异步任务，在「任务中心」查看进度与明细。
   - 大表导出严禁同步阻塞，强制走 Redis Queue + OpenSpout 流式生成 CSV/XLSX，在「导出与任务中心」轮询进度与下载。
5. **高密度 B2B 运营工作台 UI/UX**：
   - 全站支持 **简体中文 / English** 实时切换与 **亮色 / 暗黑** 双主题（ECharts 主题与 AntD Token 同步）。
   - 所有表格数值列与 KPI 指标统一启用 `font-variant-numeric: tabular-nums` 且右对齐。
   - 复杂新建/编辑/Walmart 出价乘数/详情视图统一使用右侧 **Drawer**，避免拥挤 Modal。

---

## 2. 系统架构与模块划分

### 2.1 逻辑拓扑图
```mermaid
flowchart TB
    Browser["Browser (Vue 3 + AntD Vue 4 + ECharts + i18n + Dark/Light)"]
    Nginx["Nginx (Reverse Proxy / Static / API Gateway)"]
    Frontend["frontend (Vite Dev Server / Built Assets)"]
    PHP["php-fpm (Laravel 12 API / Sanctum / RBAC / BCMath)"]
    Worker["queue-worker (Redis Queue: exports, bulk_ops, default)"]
    Scheduler["scheduler (Laravel Schedule: Mock Daily Sync / Cleanup)"]
    MySQL[("MySQL 8.0 (InnoDB utf8mb4)")]
    Redis[("Redis 7 (Cache / Queue / Distributed Lock)")]
    Adapter["AdPlatformAdapterInterface (WalmartMockAdapter / Future Real Adapters)"]

    Browser --> Nginx
    Nginx -->|"/"| Frontend
    Nginx -->|"/api/*"| PHP
    PHP --> MySQL
    PHP --> Redis
    PHP --> Adapter
    Worker --> Redis
    Worker --> MySQL
    Worker --> Adapter
    Scheduler --> Redis
    Scheduler --> MySQL
```

### 2.2 业务模块划分（DDD 风格轻分层）
1. **租户与身份认证模块（`Auth & Tenancy`）**
   - Sanctum Bearer Token 登录/登出/刷新/当前用户信息
   - 多租户管理（仅平台超管：创建/启停租户、切换租户上下文 `X-Tenant-Id`）
   - 全局上下文解析中间件：`ResolveTenantContext`
2. **权限中心与审计模块（`IAM & Audit`）**
   - 用户管理、角色管理、菜单与按钮权限树（`spatie/laravel-permission` teams 模式）
   - 数据权限管理（平台 / 店铺 / 广告账号授权策略 + `AdDataScope`）
   - 操作审计日志（`audit_logs`：操作人、动作、实体快照 `before`/`after`/`diff`、追踪 ID）
3. **系统设置模块（`System Settings`）**
   - 平台接入注册表（`ad_platforms`，首批启用 `walmart_connect`，预留 `amazon_ads` / `tiktok_ads` / `meta_ads` 元数据）
   - 店铺与广告账号管理（`stores`、`ad_accounts`）
   - 平台 API 凭证管理（`platform_credentials`，Laravel `encrypted:array` 密文落库、脱敏回显、连通性测试）
   - 币种/汇率配置（`exchange_rates`）、默认时区与展示币种（`tenant_settings`）、系统字典管理（`system_dictionaries`）
4. **多平台广告核心模块（`Ad Management` — V1 深度 Walmart Connect）**
   - 统一五层 + 商品/否定词实体管理：
     - `Campaign`（SP Auto/Manual、SB；总预算/日预算、起止日期、Rollover、Placement & Platform 出价乘数）
     - `AdGroup`（状态、默认出价）
     - `PromotedItem`（Walmart Item ID / SKU、商品名称、出价、状态）
     - `Keyword`（关键词文本、匹配类型 `exact`/`phrase`/`broad`、出价、状态）
     - `NegativeKeyword`（Campaign / AdGroup 层级、`negative_exact` / `negative_phrase`）
   - 批量操作引擎（同步小批 `<= 100` / 异步大批 `> 100`）
   - `AdPlatformAdapterInterface` 与 `WalmartConnectMockAdapter`
   - 90 天高仿真幂等数据引擎（Seeder + 定时增量模拟任务）
5. **异步任务与导出中心（`Async Tasks & Exports`）**
   - 统一异步任务表 `async_tasks`（支持 `export_csv`、`export_xlsx`、`bulk_update`、`sync_report`）
   - OpenSpout 流式导出（分块查询 Cursor/Chunk，低内存占用，带进度百分比与防重复提交分布式锁）
   - 安全鉴权文件下载（校验租户归属与过期清理）
6. **数据看板与多维分析模块（`Dashboard & Analytics`）**
   - 总览看板：核心 KPI 卡片（Spend、Sales、ROAS、ACOS、CTR、CPC、CVR + 环比变化）、支持 **3D / 14D / 30D 归因窗口切换**、展示币种切换、多指标叠加 ECharts 趋势图（日/周/月粒度 + 区间对比）
   - 多维下钻分析：按站点/店铺/广告账号/Campaign/AdGroup/Keyword 层级下钻
   - Walmart 特有分析视图：
     - **投放位置表现分析（Placement Breakdown）**：Search In-grid / Buy Box / Item Page / Home Page 的曝光、点击、花费、归因销售、ROAS/ACOS 对比与乘数联动建议
     - **投放效率象限分析（Quadrant Scatter）**：横轴 Spend / 纵轴 ROAS 或 ACOS，划分「明星放量 / 高效潜力 / 高耗低效 / 待观察」四象限
     - **转化漏斗分析（Conversion Funnel）**：Impressions → Clicks → Orders（附 CTR / CVR 转化率）

---

## 3. 数据库设计与核心 ER 表结构

### 3.1 ER 关系图
```mermaid
erDiagram
    tenants ||--o{ users : "has"
    tenants ||--o{ stores : "owns"
    tenants ||--o{ ad_accounts : "owns"
    tenants ||--o{ platform_credentials : "owns"
    tenants ||--o{ exchange_rates : "configures"
    tenants ||--o{ audit_logs : "records"
    tenants ||--o{ async_tasks : "tracks"

    ad_platforms ||--o{ stores : "hosts"
    ad_platforms ||--o{ ad_accounts : "hosts"
    ad_platforms ||--o{ platform_credentials : "auths"

    stores ||--o{ ad_accounts : "links"
    platform_credentials ||--o{ ad_accounts : "authorizes"

    users ||--o{ data_permission_scopes : "assigned"
    ad_accounts ||--o{ ad_campaigns : "contains"
    ad_campaigns ||--o{ ad_groups : "contains"
    ad_groups ||--o{ ad_items : "promotes"
    ad_groups ||--o{ ad_keywords : "targets"
    ad_campaigns ||--o{ ad_negative_keywords : "excludes_campaign"
    ad_groups ||--o{ ad_negative_keywords : "excludes_group"

    ad_accounts ||--o{ ad_daily_metrics : "aggregates"
    ad_campaigns ||--o{ ad_placement_daily_metrics : "breaks_down"
```

### 3.2 数据库通用规范
- 引擎与字符集：`InnoDB`，`utf8mb4` / `utf8mb4_unicode_ci`。
- 主键：统一自增 `BIGINT UNSIGNED` (`id`)；外部平台 ID 存 `external_id VARCHAR(64)`。
- 金额与数值精度：
  - 花费、销售额、预算：`DECIMAL(14, 2)`
  - 出价、CPC、出价乘数（百分比或系数）、汇率：`DECIMAL(12, 4)`
  - 曝光、点击、订单数、销量件数：`BIGINT UNSIGNED` / `INT UNSIGNED`
- 软删除与时间戳：核心业务实体启用 `deleted_at`；时间戳存 UTC `TIMESTAMP`。
- 幂等性要求：迁移脚手架标准可重放；Seeder 全部基于自然业务键执行 `updateOrCreate` / `upsert`，重复运行不产生脏数据。

### 3.3 核心表结构定义

#### A. 租户、权限与数据隔离域
| 表名 | 核心字段 | 索引与说明 |
| :--- | :--- | :--- |
| `tenants` | `id`, `code` (unique), `name`, `status`, `default_currency` (USD), `default_timezone` (America/Los_Angeles), `settings` (JSON), `timestamps`, `softDeletes` | 租户主表 |
| `users` | `id`, `tenant_id` (nullable, 超管为空), `name`, `email` (unique), `password`, `is_platform_admin` (bool), `status`, `locale` (zh-CN/en-US), `theme` (light/dark), `timezone`, `last_login_at`, `timestamps`, `softDeletes` | `INDEX (tenant_id, status)` |
| `roles` / `permissions` / `model_has_roles` / `role_has_permissions` | Spatie Permission 标准表，开启 `teams = true`（`tenant_id` 列） | `permissions` 扩展 `type` (`menu`/`button`/`api`), `parent_id`, `route_path`, `component`, `icon`, `sort_order`, `i18n_key` |
| `data_permission_scopes` | `id`, `tenant_id`, `subject_type` (`role`/`user`), `subject_id`, `scope_mode` (`all`/`custom`), `platform_ids` (JSON), `store_ids` (JSON), `ad_account_ids` (JSON), `timestamps` | `UNIQUE (tenant_id, subject_type, subject_id)`；用户存在记录时覆盖角色默认范围 |
| `audit_logs` | `id`, `tenant_id`, `user_id`, `user_name`, `module`, `action`, `auditable_type`, `auditable_id`, `before_snapshot` (JSON), `after_snapshot` (JSON), `diff` (JSON), `ip_address`, `user_agent`, `trace_id`, `created_at` | `INDEX (tenant_id, created_at)`, `INDEX (tenant_id, auditable_type, auditable_id)` |

#### B. 平台接入、店铺与系统设置域
| 表名 | 核心字段 | 索引与说明 |
| :--- | :--- | :--- |
| `ad_platforms` | `id`, `code` (unique: `walmart_connect`, `amazon_ads`...), `name`, `is_enabled`, `capabilities` (JSON), `adapter_class`, `timestamps` | 全局平台注册表（非租户隔离） |
| `stores` | `id`, `tenant_id`, `platform_id`, `code`, `name`, `marketplace` (`US`/`CA`/`MX`), `seller_id`, `currency`, `timezone`, `status`, `timestamps`, `softDeletes` | `UNIQUE (tenant_id, platform_id, code)` |
| `platform_credentials` | `id`, `tenant_id`, `platform_id`, `name`, `auth_type` (`oauth2`/`api_key`), `credentials_encrypted` (TEXT, Laravel `encrypted:array`), `status`, `expires_at`, `last_verified_at`, `timestamps`, `softDeletes` | `INDEX (tenant_id, platform_id)`；API 返回永不输出明文密钥 |
| `ad_accounts` | `id`, `tenant_id`, `platform_id`, `store_id` (nullable), `credential_id` (nullable), `external_id`, `name`, `marketplace`, `currency` (`USD`/`CAD`/`MXN`), `timezone`, `status`, `sync_status`, `last_synced_at`, `extra_attributes` (JSON), `timestamps`, `softDeletes` | `UNIQUE (tenant_id, platform_id, external_id)`, `INDEX (tenant_id, store_id)` |
| `exchange_rates` | `id`, `tenant_id` (nullable, 全局默认+租户覆盖), `from_currency`, `to_currency`, `rate` (`DECIMAL(12,4)`), `effective_date`, `timestamps` | `UNIQUE (tenant_id, from_currency, to_currency, effective_date)` |
| `system_dictionaries` | `id`, `tenant_id` (nullable), `group_code`, `item_key`, `label_zh`, `label_en`, `sort_order`, `is_active`, `extra` (JSON), `timestamps` | `UNIQUE (tenant_id, group_code, item_key)` |

#### C. 广告业务核心实体域（统一模型 + Walmart Connect 深度特性）
| 表名 | 核心字段 | 索引与说明 |
| :--- | :--- | :--- |
| `ad_campaigns` | `id`, `tenant_id`, `platform_id`, `ad_account_id`, `external_id`, `name`, `campaign_type` (`sponsored_products`/`sponsored_brands`), `targeting_type` (`auto`/`manual`), `status` (`enabled`/`paused`/`scheduled`/`ended`/`proposal`), `daily_budget` (`DECIMAL(14,2)`), `total_budget` (`DECIMAL(14,2)` nullable), `budget_rollover` (bool), `start_date`, `end_date`, `extra_attributes` (JSON: `placement_multipliers`, `platform_multipliers`, `bidding_strategy`), `last_synced_at`, `timestamps`, `softDeletes` | `UNIQUE (ad_account_id, external_id)`, `INDEX (tenant_id, ad_account_id, status)` |
| `ad_groups` | `id`, `tenant_id`, `ad_account_id`, `campaign_id`, `external_id`, `name`, `status` (`enabled`/`paused`/`archived`), `default_bid` (`DECIMAL(12,4)`), `extra_attributes` (JSON), `timestamps`, `softDeletes` | `UNIQUE (ad_account_id, external_id)`, `INDEX (tenant_id, campaign_id, status)` |
| `ad_items` | `id`, `tenant_id`, `ad_account_id`, `campaign_id`, `ad_group_id`, `external_id`, `item_id` (Walmart Item ID), `sku`, `title`, `image_url`, `bid` (`DECIMAL(12,4)` nullable), `status` (`enabled`/`paused`/`archived`), `extra_attributes` (JSON), `timestamps`, `softDeletes` | `INDEX (tenant_id, ad_group_id, status)`, `INDEX (tenant_id, item_id)` |
| `ad_keywords` | `id`, `tenant_id`, `ad_account_id`, `campaign_id`, `ad_group_id`, `external_id`, `keyword_text`, `match_type` (`exact`/`phrase`/`broad`), `bid` (`DECIMAL(12,4)`), `status` (`enabled`/`paused`/`archived`), `extra_attributes` (JSON), `timestamps`, `softDeletes` | `INDEX (tenant_id, ad_group_id, match_type, status)`, `INDEX (tenant_id, ad_account_id, keyword_text)` |
| `ad_negative_keywords` | `id`, `tenant_id`, `ad_account_id`, `campaign_id`, `ad_group_id` (nullable, 空表示 Campaign 级否定), `external_id`, `keyword_text`, `match_type` (`negative_exact`/`negative_phrase`), `status` (`enabled`/`archived`), `timestamps`, `softDeletes` | `INDEX (tenant_id, campaign_id, ad_group_id)` |

#### D. 日粒度报表事实表与异步任务域
| 表名 | 核心字段 | 索引与说明 |
| :--- | :--- | :--- |
| `ad_daily_metrics` | `id`, `tenant_id`, `platform_id`, `account_id`, `metric_date` (DATE, 站点本地日), `entity_type` (`account`/`campaign`/`ad_group`/`item`/`keyword`), `entity_id`, `currency` (`CHAR(3)`), `impressions`, `clicks`, `spend` (`DECIMAL(14,2)`), `sales_3d` (`DECIMAL(14,2)`), `orders_3d`, `units_3d`, `sales_14d` (`DECIMAL(14,2)`), `orders_14d`, `units_14d`, `sales_30d` (`DECIMAL(14,2)`), `orders_30d`, `units_30d`, `timestamps` | **强制复合索引**：`INDEX idx_metrics_acct_date_type (account_id, metric_date, entity_type)`；`UNIQUE uq_daily_metric (account_id, metric_date, entity_type, entity_id)`；`INDEX idx_metrics_tenant_date (tenant_id, metric_date, entity_type)` |
| `ad_placement_daily_metrics` | `id`, `tenant_id`, `account_id`, `campaign_id`, `metric_date`, `placement_type` (`search_ingrid`/`buy_box`/`item_page`/`home_page`), `device_type` (`desktop`/`mobile`/`app`), `currency`, `impressions`, `clicks`, `spend` (`DECIMAL(14,2)`), `sales_3d` (`DECIMAL(14,2)`), `orders_3d`, `sales_14d` (`DECIMAL(14,2)`), `orders_14d`, `sales_30d` (`DECIMAL(14,2)`), `orders_30d`, `timestamps` | `UNIQUE uq_placement_metric (account_id, campaign_id, metric_date, placement_type, device_type)`；`INDEX idx_placement_tenant_date (tenant_id, account_id, metric_date)` |
| `async_tasks` | `id`, `tenant_id`, `user_id`, `task_type` (`export_campaigns`/`export_keywords`/`export_items`/`bulk_update`/`mock_sync`), `format` (`csv`/`xlsx`/null), `status` (`pending`/`processing`/`completed`/`failed`), `progress` (`TINYINT`, 0-100), `total_rows`, `processed_rows`, `payload` (JSON), `result_summary` (JSON), `file_path`, `file_name`, `file_size`, `error_message`, `started_at`, `finished_at`, `expires_at`, `timestamps` | `INDEX (tenant_id, user_id, created_at)`, `INDEX (tenant_id, status)` |

> **为什么将 `3d`/`14d`/`30d` 归因指标设计为同一行内的列而非拆分为 3 倍行数？**  
> 同一投放实体的曝光（Impressions）、点击（Clicks）、花费（Spend）在三种归因窗口下完全一致，仅归因销售额、订单数、件数不同。同列存储可将 `ad_daily_metrics` 行数缩减为 1/3，查询切换归因窗口时无需额外 `WHERE attribution_window = ?` 索引过滤，且彻底避免 Spend/Clicks 被误加总。

---

## 4. 多平台 Adapter 抽象与 Walmart Connect 深度设计

### 4.1 `AdPlatformAdapterInterface` 契约
```php
<?php

declare(strict_types=1);

namespace App\Domain\AdPlatform\Contracts;

use App\Domain\AdPlatform\DTO\CampaignPayload;
use App\Domain\AdPlatform\DTO\BatchOperationResult;
use App\Domain\AdPlatform\DTO\SyncReportResult;
use App\Models\AdAccount;
use App\Models\AdCampaign;
use App\Models\PlatformCredential;
use Carbon\CarbonImmutable;

interface AdPlatformAdapterInterface
{
    public function platformCode(): string;

    /** 校验平台凭证连通性 */
    public function testConnection(PlatformCredential $credential): bool;

    /** Campaign CRUD 与 Walmart 乘数更新 */
    public function createCampaign(AdAccount $account, CampaignPayload $payload): array;
    public function updateCampaign(AdCampaign $campaign, CampaignPayload $payload): array;

    /** 统一批量状态/预算/出价更新 */
    public function batchMutate(AdAccount $account, string $entityType, string $action, array $items): BatchOperationResult;

    /** 否定词同步 */
    public function syncNegativeKeyword(AdAccount $account, string $operation, array $payload): array;

    /** 拉取指定日期区间日粒度与 Placement 统计报表 */
    public function fetchDailyMetrics(AdAccount $account, CarbonImmutable $from, CarbonImmutable $to): SyncReportResult;

    /** 平台特有字段校验规则（如 Walmart 乘数范围 0~900%、最低日预算 $10 等） */
    public function extraAttributesRules(string $entityType): array;
}
```

### 4.2 Walmart Connect `extra_attributes` 结构规范
- **Campaign `extra_attributes`**：
```json
{
  "bidding_strategy": "dynamic",
  "placement_multipliers": {
    "search_ingrid": 25.00,
    "buy_box": 15.00,
    "item_page": 10.00,
    "home_page": 0.00
  },
  "platform_multipliers": {
    "desktop": 10.00,
    "mobile": 20.00,
    "app": 15.00
  },
  "placement_inclusions": {
    "search_carousel": true,
    "item_buybox": true,
    "item_carousel": true
  }
}
```
- **核心指标 BCMath 计算公式（`App\Support\MetricsCalculator`）**：
  - `ROAS = Sales / Spend`（保留 2 位小数，Spend = 0 返回 `0.00`）
  - `ACOS = (Spend / Sales) * 100`（百分比，保留 2 位小数，Sales = 0 返回 `null` 或 `0.00`）
  - `CTR = (Clicks / Impressions) * 100`（保留 2 位小数）
  - `CPC = Spend / Clicks`（保留 4 位内部精度，前端展示 2 位）
  - `CVR = (Orders / Clicks) * 100`（保留 2 位小数）
  - 环比变化率：`((Current - Previous) / Previous) * 100`（Previous = 0 返回 `null`，前端展示 `--`）

### 4.3 高仿真 90 天 Mock 数据引擎（Seeder）
- **租户隔离演示数据**：预置 2 个租户：
  - `tenant_alpha`（Alpha Cross-Border Commerce）：3 个 Walmart 站点店铺（US / CA / MX）、4 个 AdAccount（美元/加元/比索）、24 个 Campaign（覆盖 SP Auto、SP Manual、SB，状态涵盖 `enabled`/`paused`/`scheduled`/`ended`）、~60 个 AdGroup、~150 个 Promoted Items、~260 个 Keywords、~40 个 Negative Keywords。
  - `tenant_beta`（Beta Global Retail）：1 个 Walmart US 店铺、2 个 AdAccount、6 个 Campaign，专用于验证多租户数据完全隔离。
- **90 天连续趋势仿真**：
  - 按确定性随机种子（`mt_srand`）生成最近 90 天数据，包含：周末流量波峰、近 30 天促销脉冲（如大促日 Spend/Sales 飙升）、长尾低效词（高 Spend 低 ROAS，便于象限分析识别）、各 Placement（Search In-grid / Buy Box / Item Page / Home Page）与设备（Desktop / Mobile / App）差异化转化率，以及严格的 `3d <= 14d <= 30d` 归因单调递增关系。
  - **严格幂等**：重复执行 `php artisan db:seed` 使用业务唯一键 `upsert`，不会产生重复行。

---

## 5. 权限中心与数据隔离机制

### 5.1 请求鉴权与多租户解析链路
1. 客户端携带 `Authorization: Bearer <sanctum_token>`（平台超管切换租户时可附带 `X-Tenant-Id: <id>`）。
2. 中间件 `auth:sanctum` 校验 Token 有效性并注入 `User`。
3. 中间件 `ResolveTenantContext`：
   - 普通用户：强制锁定 `TenantContext::set($user->tenant_id)`，**忽略并拒绝**伪造的 `X-Tenant-Id`。
   - 平台超管：若传 `X-Tenant-Id` 则校验租户存在后切换；否则进入平台全局管理态。
   - 同步调用 `setPermissionsTeamId($activeTenantId)` 激活 Spatie Teams 上下文。
4. 查询层双重 Global Scope：
   - `TenantScope`：自动追加 `WHERE table.tenant_id = :active_tenant_id`。
   - `AdDataScope`：针对 `ad_accounts`、`ad_campaigns`、`ad_groups`、`ad_items`、`ad_keywords`、`ad_negative_keywords`、`ad_daily_metrics`、`ad_placement_daily_metrics` 自动解析当前用户有效数据范围（用户覆盖策略优先于角色默认策略；平台超管与租户超管为 `all`），强制注入 `WHERE ad_account_id IN (:allowed_account_ids)`（若无任何授权账号则注入 `WHERE 1 = 0`）。

### 5.2 前端动态路由与按钮级权限
- 登录后调用 `GET /api/v1/auth/me` 返回：用户信息、当前租户信息、可访问菜单树（带 `route_path`、`component`、`i18n_key`、`icon`）以及扁平按钮权限码数组（如 `ad.campaign.edit`、`ad.campaign.batch`、`ad.export.create`）。
- Vue Router 4 在 `router.beforeEach` 中根据后端菜单树动态调用 `router.addRoute(...)` 注册工作台路由，无权限访问返回 `403` 页。
- 全局注册自定义指令 `v-permission="'ad.campaign.batch'"` 与辅助方法 `hasPermission()`，无权限按钮从 DOM 移除。

---

## 6. 写操作同步、批量任务与异步导出

### 6.1 写操作与审计闭环
- 所有关键写操作（登录失败/成功、角色/权限变更、API 凭证增改、Campaign/AdGroup/Item/Keyword/NegativeKeyword 增删改、出价/预算/乘数调整、批量启停）均通过 `AuditLogger` 记录 `before_snapshot`、`after_snapshot`、`diff` 与 `trace_id`。
- 批量操作端点（如 `POST /api/v1/campaigns/batch`）：
  - 若目标 ID 数量 `<= 100`：同步在事务内校验数据权限 + 调用 `WalmartConnectMockAdapter::batchMutate()` + 落库 + 写审计日志，返回 `{ mode: 'sync', succeeded: N, failed: M, items: [...] }`。
  - 若目标 ID 数量 `> 100`（或显式传 `async: true`）：写入 `async_tasks` 并派发 `ProcessBulkAdMutationJob` 到 Redis `bulk_ops` 队列，立即返回 `{ mode: 'async', task_id: ... }`。

### 6.2 OpenSpout 异步导出流程
1. 前端列表页点击「导出 CSV / XLSX」，发送当前全部筛选条件、排序、可见列配置及当前归因窗口（`3d`/`14d`/`30d`）与展示币种至 `POST /api/v1/exports`。
2. 后端基于 `tenant_id + user_id + payload_hash` 获取 Redis 分布式锁（防 5 秒内重复点击），写入 `async_tasks`（`status = pending`），派发 `GenerateAdExportJob` 到 `exports` 队列，立即返回 `202 Accepted` 与 `task_id`。
3. `queue-worker` 消费任务，在恢复该用户租户与数据权限上下文的前提下，使用 `chunkById(1000)` 流式读取数据，经 `MetricsCalculator`（BCMath）与汇率折算后通过 **OpenSpout** 边读边写入 `storage/app/private/exports/{tenant_id}/{task_id}.{csv|xlsx}`，按批次更新 `progress`（0 → 100）。
4. 前端在「导出与任务中心」查看任务列表与进度条，完成后通过鉴权接口 `GET /api/v1/tasks/{id}/download` 流式下载；`scheduler` 每日凌晨自动清理超过 7 天的过期导出文件。

---

## 7. API 契约规范

### 7.1 公共约定
- Base URL：`/api/v1`
- 请求头：
  - `Authorization: Bearer <token>`
  - `Accept: application/json`
  - `Accept-Language: zh-CN | en-US`
  - `X-Tenant-Id: <tenant_id>`（仅平台超管生效）
  - `X-Display-Currency: USD | CAD | MXN`（可选，默认取租户默认币种）
- 统一成功响应信封：
```json
{
  "code": 0,
  "message": "ok",
  "data": {},
  "meta": {
    "trace_id": "req_01J...",
    "timestamp": "2026-12-06T13:45:00Z"
  }
}
```
- 统一分页响应 `data` 结构：
```json
{
  "items": [],
  "pagination": {
    "page": 1,
    "per_page": 20,
    "total": 128,
    "last_page": 7
  },
  "summary": {
    "currency": "USD",
    "attribution_window": "14d",
    "spend": "12450.80",
    "sales": "49803.20",
    "roas": "4.00",
    "acos": "25.00"
  }
}
```
- 统一错误码规范：
  - `0`：成功
  - `40001`：参数校验失败（HTTP 422，附 `errors` 字段详情）
  - `40101`：未登录或 Token 失效（HTTP 401）
  - `40301`：无功能权限或数据权限越界（HTTP 403）
  - `40401`：资源不存在或不属于当前租户（HTTP 404）
  - `40901`：并发冲突或重复任务锁定（HTTP 409）
  - `42901`：请求过于频繁（HTTP 429）
  - `50001`：服务器内部错误（HTTP 500）

### 7.2 核心端点清单
| 模块 | 方法与路径 | 说明 |
| :--- | :--- | :--- |
| **健康检查** | `GET /api/v1/health` | 校验 App、MySQL、Redis 连通性 |
| **鉴权与上下文** | `POST /api/v1/auth/login` / `POST /api/v1/auth/logout` / `GET /api/v1/auth/me` / `PATCH /api/v1/auth/preferences` | 登录、登出、个人资料与权限树、语言/主题/时区偏好更新 |
| **租户管理** | `GET/POST/PUT /api/v1/admin/tenants` | 平台超管管理租户列表与切换 |
| **RBAC & 数据权限** | `GET/POST/PUT/DELETE /api/v1/iam/users`, `/iam/roles`, `GET /api/v1/iam/permissions/tree`, `GET/PUT /api/v1/iam/data-scopes` | 用户、角色、权限树、三维数据范围配置 |
| **审计日志** | `GET /api/v1/audit-logs`, `GET /api/v1/audit-logs/{id}` | 按模块/操作人/时间/实体筛选与前后快照对比 |
| **系统设置** | `GET /api/v1/settings/platforms`, `CRUD /api/v1/settings/stores`, `CRUD /api/v1/settings/credentials` (+ `POST /{id}/test`), `CRUD /api/v1/settings/ad-accounts`, `GET/PUT /api/v1/settings/exchange-rates`, `GET/PUT /api/v1/settings/tenant`, `CRUD /api/v1/settings/dictionaries` | 平台、店铺、加密凭证、广告账号、汇率、时区币种与字典 |
| **广告管理（核心）** | `GET/POST/PUT/DELETE /api/v1/ads/campaigns`, `POST /api/v1/ads/campaigns/batch`, `PUT /api/v1/ads/campaigns/{id}/multipliers` | Campaign 列表（带指标与归因窗口）、CRUD、批量操作、Walmart 位置/设备乘数编辑 |
| | `GET/POST/PUT/DELETE /api/v1/ads/ad-groups`, `POST /api/v1/ads/ad-groups/batch` | AdGroup 列表、CRUD、批量操作 |
| | `GET/POST/PUT/DELETE /api/v1/ads/items`, `POST /api/v1/ads/items/batch` | Walmart Promoted Items 列表与出价/状态管理 |
| | `GET/POST/PUT/DELETE /api/v1/ads/keywords`, `POST /api/v1/ads/keywords/batch` | Keyword 列表、CRUD、批量调价/启停 |
| | `GET/POST/DELETE /api/v1/ads/negative-keywords` | Campaign / AdGroup 否定词管理 |
| **导出与任务中心** | `POST /api/v1/exports`, `GET /api/v1/tasks`, `GET /api/v1/tasks/{id}`, `GET /api/v1/tasks/{id}/download` | 发起 OpenSpout 异步导出、任务状态轮询、鉴权下载 |
| **看板与分析** | `GET /api/v1/dashboard/kpi`, `GET /api/v1/dashboard/trends` | KPI 汇总+环比、日/周/月多指标叠加趋势与区间对比（支持 `attribution_window=3d|14d|30d`） |
| | `GET /api/v1/analytics/drilldown`, `GET /api/v1/analytics/placements`, `GET /api/v1/analytics/quadrant`, `GET /api/v1/analytics/funnel` | 多维下钻、Walmart Placement 表现分析、效率象限散点、转化漏斗 |

---

## 8. Monorepo 目录树规划

```text
advertising-system/
├── .github/
│   └── workflows/
│       └── ci.yml                       # 后端 Pint + PHPUnit & 前端 vue-tsc + build
├── .gitattributes                       # 强制源码/YAML/Dockerfile/sh 使用 LF
├── .gitignore                           # 忽略 .env, vendor, node_modules, docker data, exports
├── README.md                            # 一键启动、初始化、测试账号与运维手册
├── docker-compose.yml                   # 7 服务编排
├── docs/
│   └── architecture.md                  # 本文档
├── docker/
│   ├── nginx/
│   │   └── default.conf                 # API / Frontend 反向代理配置
│   └── php/
│       ├── Dockerfile                   # PHP 8.4-FPM + pdo_mysql, redis, bcmath, zip, pcntl
│       └── php.ini                      # 生产/开发通用调优配置
├── backend/                             # Laravel 12 (strict_types=1)
│   ├── app/
│   │   ├── Console/Commands/            # Mock 日报表增量同步、过期导出清理
│   │   ├── Domain/
│   │   │   ├── AdPlatform/
│   │   │   │   ├── Contracts/AdPlatformAdapterInterface.php
│   │   │   │   ├── Adapters/WalmartConnectMockAdapter.php
│   │   │   │   ├── DTO/
│   │   │   │   └── PlatformAdapterManager.php
│   │   │   ├── Analytics/               # KPI、趋势、下钻、Placement、象限、漏斗聚合服务
│   │   │   ├── Audit/                   # AuditLogger
│   │   │   ├── Export/                  # OpenSpout Exporter 工厂与列映射
│   │   │   └── Tenancy/                 # TenantContext, DataScopeResolver
│   │   ├── Http/
│   │   │   ├── Controllers/Api/V1/      # Auth, Admin, Iam, Settings, Ads, Tasks, Dashboard, Analytics
│   │   │   ├── Middleware/              # ResolveTenantContext, TraceIdMiddleware
│   │   │   ├── Requests/                # FormRequest 强类型校验
│   │   │   └── Resources/               # 统一响应格式化
│   │   ├── Jobs/                        # GenerateAdExportJob, ProcessBulkAdMutationJob
│   │   ├── Models/
│   │   │   ├── Concerns/                # BelongsToTenant, AppliesAdDataScope
│   │   │   └── Scopes/                  # TenantScope, AdDataScope
│   │   └── Support/                     # ApiResponse, MetricsCalculator (BCMath), CurrencyConverter
│   ├── database/
│   │   ├── migrations/
│   │   └── seeders/                     # 幂等基础权限、多租户、Walmart 90 天仿真数据
│   ├── routes/api.php
│   └── tests/Feature/                   # 租户隔离、数据权限、广告 CRUD、异步导出、看板校验测试
└── frontend/                            # Vue 3 + TS + Vite + AntD Vue v4
    ├── src/
    │   ├── api/                         # Axios 实例、拦截器与按模块划分的 API Client
    │   ├── components/
    │   │   ├── ProTable/                # 企业级通用列表（多筛选、列自定义、批量栏、导出入口）
    │   │   ├── MetricNumber/            # tabular-nums 数值与环比徽标组件
    │   │   └── Charts/                  # ECharts 自适应主题容器
    │   ├── directives/permission.ts     # v-permission 按钮级指令
    │   ├── i18n/                        # zh-CN / en-US 语言包
    │   ├── layouts/                     # B2B 工作台主框架（侧边栏、租户切换、语言/主题/时区切换）
    │   ├── router/                      # 静态路由 + 动态权限路由守卫
    │   ├── stores/                      # auth, tenant, app(theme/locale), ads
    │   ├── types/                       # TypeScript 接口定义
    │   └── views/
    │       ├── auth/                    # 登录页
    │       ├── dashboard/               # 数据看板
    │       ├── analytics/               # 多维下钻、Placement 分析、象限与漏斗
    │       ├── ads/                     # Campaigns, AdGroups, Items, Keywords, NegativeKeywords + Drawers
    │       ├── tasks/                   # 导出与批量任务中心
    │       ├── iam/                     # 用户、角色、数据权限、审计日志
    │       └── settings/                # 平台凭证、店铺、账号、汇率与时区、字典、租户管理
    └── vite.config.ts
```

---

## 9. 分阶段实施计划与验收标准

每个阶段在独立特性分支开发，按原子子任务遵循 Conventional Commits 提交；完成后执行自动化测试、迁移/Seeder 幂等验证与前后端构建校验，经您确认后合并回 `main`。

### Phase 0：基础工程与环境基座（分支：`feat/phase-0-foundation`）
- **交付内容**：
  1. 仓库规范文件：`.gitignore`、`.gitattributes`、`.github/workflows/ci.yml`、`README.md`。
  2. 7 服务 `docker-compose.yml`（`nginx`、`php-fpm`、`queue-worker`、`scheduler`、`mysql`、`redis`、`frontend`）及 PHP 8.4 Dockerfile（含 `pdo_mysql`、`redis`、`bcmath`、`zip`、`pcntl`）。
  3. Laravel 12 后端脚手架（启用 `strict_types`、安装 Sanctum / Spatie Permission / OpenSpout / Pint）、统一响应信封 `ApiResponse`、异常处理、`TraceIdMiddleware`、`GET /api/v1/health`。
  4. Vue 3 + TS + Vite + Pinia + Vue Router 4 + AntD Vue v4 + ECharts + Day.js + `vue-i18n`（中/英双语）+ 亮/暗主题基座，打通前后端 `/api/v1/health` 联调页。
- **验收标准**：
  - 后端 Pint 检查与 PHPUnit 健康检查测试通过；
  - 前端 `vue-tsc --noEmit` 与 `npm run build` 通过；
  - Docker Compose 配置校验通过（`docker compose config`）且环境可一键拉起。

### Phase 1：多租户基座、鉴权、RBAC、数据权限、审计与系统设置（分支：`feat/phase-1-rbac`）
- **交付内容**：
  1. 多租户核心迁移与 `TenantScope`、`ResolveTenantContext` 中间件、`spatie/laravel-permission` Teams 集成、平台超管切换租户能力。
  2. Sanctum Bearer Token 登录/登出/个人偏好（语言/主题/时区）接口与完整登录页。
  3. 权限中心：用户管理、角色与菜单/按钮权限分配、三维数据权限（平台/店铺/广告账号）配置与 `AdDataScope` 强制过滤、操作审计日志（快照对比 Drawer）。
  4. 系统设置：租户管理（平台超管）、平台注册表、店铺、广告账号、API 凭证加密管理（脱敏回显 + 连通性测试）、汇率与默认币种/时区配置、字典管理。
  5. 前端高密度 B2B 主框架：动态路由、侧边栏菜单、顶部租户切换器、中英文切换、亮/暗主题切换、`v-permission` 指令。
  6. 幂等基础 Seeder（预置平台超管、租户 A/B 管理员、受限运营账号用于权限与租户隔离验收）。
- **验收标准**：
  - 自动化 Feature Test 覆盖：跨租户越权访问被拦截、受限运营仅能看到授权店铺/账号数据、凭证落库密文且接口脱敏、审计日志准确记录前后快照；
  - 迁移 + 重复 Seeder 幂等通过；前后端构建与测试全绿；提供完整测试账号清单与复现步骤。

### Phase 2：Walmart Connect 深度建模、90 天 Mock 引擎、核心广告列表与异步导出（分支：`feat/phase-2-walmart-ads`）
- **交付内容**：
  1. `AdPlatformAdapterInterface` + `PlatformAdapterManager` + `WalmartConnectMockAdapter`。
  2. 广告实体表迁移（`ad_campaigns`、`ad_groups`、`ad_items`、`ad_keywords`、`ad_negative_keywords`、`ad_daily_metrics`、`ad_placement_daily_metrics`、`async_tasks`），严格执行精度与复合索引规范。
  3. 90 天高仿真幂等 Seeder（覆盖 2 租户、Walmart US/CA/MX 多币种、SP Auto/Manual & SB、Placement 细分与 3D/14D/30D 归因指标）+ 每日模拟增量 Artisan 命令。
  4. 统一 `ProTable` 组件（多条件筛选、排序、分页、列自定义持久化、批量工具栏、`tabular-nums` 右对齐、3D/14D/30D 归因窗口与展示币种切换器）。
  5. 五大广告运营视图（Campaigns、AdGroups、Promoted Items、Keywords、Negative Keywords），含右侧 Drawer 新建/编辑、Walmart Placement/Device 出价乘数配置、批量启停/调预算/调出价（同步小批 + Redis Queue 异步大批）。
  6. OpenSpout 异步导出全链路 + 「导出与任务中心」页面（进度条、状态筛选、鉴权文件下载）。
- **验收标准**：
  - Feature Test 覆盖：BCMath 汇率折算与指标公式、归因窗口切换、批量操作与审计、OpenSpout 异步导出生成合法 CSV/XLSX 并校验数据权限；
  - 重复运行 Seeder 零重复数据；前后端构建与测试全绿。

### Phase 3：数据看板、多维分析与 Walmart 专项洞察（分支：`feat/phase-3-analytics`）
- **交付内容**：
  1. 数据看板：7 大核心 KPI 卡片（Spend、Sales、ROAS、ACOS、CTR、CPC、CVR + 环比趋势箭头）、3D/14D/30D 归因切换、多币种折算展示、Apache ECharts 多指标双轴叠加趋势图（支持日/周/月切换、对比上一周期虚线叠加、暗黑/亮色主题同步）。
  2. 多维下钻分析页：支持按站点 → 店铺 → 广告账号 → Campaign → AdGroup 逐层下钻与汇总行。
  3. Walmart Connect 专项分析页：
     - **Placement & Device 表现矩阵**：Search In-grid / Buy Box / Item Page / Home Page 与 Desktop/Mobile/App 多维对比图 + 直达 Campaign 乘数调整 Drawer。
     - **广告效率象限图（Quadrant Scatter）**：Spend vs ROAS/ACOS 散点象限识别放量机会与止损项。
     - **投放转化漏斗（Conversion Funnel）**：Impressions → Clicks → Orders（随归因窗口联动）。
- **验收标准**：
  - 看板与分析接口 Feature Test 校验多币种汇总、环比公式、租户/数据权限过滤正确性；
  - ECharts 在中/英双语与亮/暗主题切换下渲染无错位；全套 CI（Pint + PHPUnit + `vue-tsc` + Vite build）通过。
