# 企业级跨境电商多平台广告管理后台系统
# Enterprise Cross-Border Multi-Platform Ad Management System

> **版本 / Release**: V1.0 Complete Delivery (Phase 0 ~ Phase 5)
>
> **架构基线文档 / Architecture Baseline**: [docs/architecture.md](docs/architecture.md) (v1.1)
>
> **定位 / Positioning**: 多租户 SaaS 跨境电商广告运营工作台，基于 `AdPlatformAdapterInterface` 抽象多平台适配器，V1.0 深度交付 **Walmart Connect SP / SB / SV / DSS** 全链路能力。

---

## 1. 技术栈 / Tech Stack

| 层级 / Layer | 技术选型 / Stack | 关键约束 / Key Constraints |
| :--- | :--- | :--- |
| **Backend** | PHP 8.4 + Laravel 12 | 全量 `declare(strict_types=1);`、Sanctum Bearer Token、`spatie/laravel-permission` (`teams=true`, `team_foreign_key='tenant_id'`)、OpenSpout 流式导出、BCMath 高精度金额/指标计算 |
| **Frontend** | Vue 3 (`<script setup>`) + TypeScript + Vite | Pinia、Vue Router 4（动态权限路由 + `v-permission`）、Ant Design Vue v4、Apache ECharts、Axios、Day.js (`utc`/`timezone`)、`vue-i18n`（`zh-CN` / `en-US`）、亮/暗双主题 |
| **Data & Queue** | MySQL 8.0 (`InnoDB`, `utf8mb4_unicode_ci`) + Redis 7 | 金额/预算 `DECIMAL(14,2)`，出价/乘数/汇率/CPC/CPM `DECIMAL(12,4)`；Redis 承载缓存、滑动窗口限流桶、分布式幂等锁与命名异步队列（`exports`, `bulk_ops`, `automation`, `sync`, `alerts`, `default`） |
| **Infra & CI** | Docker Compose (7 services) + GitHub Actions | `nginx`, `php-fpm`, `queue-worker`, `scheduler`, `mysql`, `redis`, `frontend`；CI 覆盖 Pint、迁移回滚与双次 Seeder 幂等校验、PHPUnit、`vue-tsc` 与 Vite 生产构建 |

---

## 2. V1.0 完整功能矩阵 / V1.0 Complete Feature Matrix (Phase 0 ~ Phase 5)

| 阶段 / Phase | 核心交付模块 / Core Modules | 关键实现与能力边界 / Key Capabilities & Contracts |
| :--- | :--- | :--- |
| **Phase 0**<br>工程基座与企业底座<br>*Infrastructure & Core* | **7 服务 Docker Compose**<br>**Sanctum 鉴权与 RBAC**<br>**多租户隔离与审计日志** | • `docker-compose.yml` 编排 7 服务（`nginx`, `php-fpm`, `queue-worker`, `scheduler`, `mysql`, `redis`, `frontend`）与 PHP 8.4 定制镜像（`docker/php/Dockerfile`）<br>• Laravel Sanctum Bearer Token 鉴权；RBAC 基于 `spatie/laravel-permission` Teams 模式，预置平台超管（`is_platform_admin=true` / `super_admin`）及租户内 `tenant_admin`、`ad_operator`、`analyst` 角色<br>• 全局 `TenantScope` 行级硬隔离 + `X-Tenant-Id` 跨租户切换（仅平台超管生效）<br>• 全量审计引擎（`audit_logs`）：区分 `human` / `rule` / `system` / `external_sync`，记录 `before_snapshot`、`after_snapshot`、`diff`、`execution_status`、`api_latency_ms`、`trace_id`<br>• 统一响应信封（`code=0`, `meta.trace_id`, `meta.timestamp`）与标准化错误码（`40001`–`50001`），提供 `GET /api/v1/health` 诊断契约 |
| **Phase 1**<br>组织主数据、适配器与核心广告实体<br>*IAM, Catalog & Ad Entities* | **IAM 与系统设置**<br>**商品映射与 Retail Readiness**<br>**Walmart 适配器与 SP/SB/SV 投放** | • 部门架构树、成员、角色与菜单/按钮权限树、租户/平台/店铺/3P-1P 账号、加密 `PlatformCredential` 脱敏回显与连通性测试、汇率与系统字典<br>• 商品主数据与 SKU 映射（`catalog_products`）：库存状态、Buy Box 归属、`organic_rank <= 128` 准入、类目匹配与 `listing_score` 综合 Retail Readiness 校验<br>• `AdPlatformAdapterInterface` + `WalmartConnectMockAdapter`：Redis 滑动窗口限流（`AccountRateLimiter`）、指数退避重试（`200ms -> 600ms -> 1800ms`）、`idempotency_key` 分布式锁与重放缓存、可控故障注入（`X-Mock-Fault`: `transient_once` / `rate_limit` / `reject`）<br>• SP（Auto/Manual）/ SB / SV 广告活动（双预算 `daily_budget` + `total_budget`、Walmart 最低出价/预算校验、版位×设备 `MultiplierCalculator` 实时核算与 `2.5x` 红线预警、跨活动复制）、广告组、推广商品、双入口关键词（全局页 + 广告组内 Tab）、否定关键词、搜索词拓词/否词闭环（`harvest` / `negate`）<br>• 高密度 `ProTable` 极速内联编辑（乐观更新 + `pending`/`synced`/`failed` + `retry-sync`）与批量操作（`<= 100` 同步，`> 100` 转异步队列） |
| **Phase 2**<br>异步任务、流式导出与权限基座<br>*Async Tasks, Exports & Data Scope* | **精细异步任务中心**<br>**OpenSpout 流式导出**<br>**多维数据范围隔离基座** | • 统一异步任务中心（`async_tasks` + `/tasks` 页面与 `/api/v1/tasks` 接口），基于 Redis 命名队列实时追踪进度、幂等去重与鉴权下载（`/api/v1/tasks/{task}/download`）<br>• OpenSpout 流式生成 CSV（UTF-8 BOM）与 XLSX（`AdExportWriterFactory`, `GenerateAdExportJob`），支持 `campaigns`、`ad_groups`、`items`、`keywords`、`negative_keywords`、`search_terms`、`catalog_products`、`dss_line_items` 8 类数据集导出，自动按归因窗口与展示币种完成 BCMath 折算<br>• 数据权限隔离基座（`data_permission_scopes` + `DataScopeResolver` + `AdScopeGuard`）：按「用户显式覆盖 > 部门/角色默认范围 > 全量」优先级在查询与写操作层强制过滤 `platform_ids`、`store_ids`、`ad_account_ids` |
| **Phase 3**<br>统一归因分析工作台<br>*Unified Analytics Workbench* | **8 大 KPI 与双轴打点趋势**<br>**12 级下钻与专项分析**<br>**多归因窗口与 BCMath 多币种** | • 数据看板（`/dashboard`）：8 大核心 KPI 卡片（`Spend`、`Sales`[拆分 `Advertised SKU Sales` + `Other SKU Sales`]、`ROAS`、`ACOS`、`TACoS`、`CTR`、`CPC`、`CVR`）及环比（PoP）涨跌指示<br>• ECharts 双轴多指标趋势图（`day`/`week`/`month` 粒度 + 对比周期叠加）与自动事件打点（`ad_event_annotations`：`manual_bid_change`、`budget_change`、`rule_executed`、`listing_price_change`、`stockout`、`lost_buy_box`、`external_sync`）<br>• 12 级多维下钻（`/analytics/drilldown`：`platform` → `marketplace` → `store` → `account_type` → `account` → `brand` → `product_line` → `owner` → `campaign` → `ad_group` → `keyword` → `dss_line_item`）<br>• Placement × Device 表现矩阵（`/analytics/placements`）、效率象限散点图（`/analytics/quadrant`：`star`/`potential`/`waste`/`observe`）、转化漏斗（`/analytics/funnel`）<br>• 全链路支持 `3d`/`14d`/`30d` 归因窗口切换与 `USD`/`CAD`/`MXN` 多币种实时 BCMath 精确折算 |
| **Phase 4**<br>自动化风控与创意工作台<br>*Automation, Guard, Alerts & Creatives* | **规则引擎与 Dry-run 预演**<br>**Buy Box / 库存护卫与分时**<br>**多通道告警与创意提审** | • 条件触发自动化规则引擎（`/automation/rules`, `RuleEngineService`）：支持 `dry_run`（预演对比不落库）、`auto`（自动调度执行）与 `approval`（提交人工审批确认）三种模式，具备冷却期保护与 `RunAutomationRuleJob`<br>• Buy Box 与断货自动联动护卫（`BuyBoxGuardService`, `automation:buybox-patrol`）：商品缺货或丢失 Buy Box 自动暂停关联广告商品（标记 `paused_by_guard=true`），恢复后自动重启且不干扰人工暂停项<br>• 7×24 小时分时调价/分时预算矩阵（`/automation/dayparting`, `DaypartingService`, `automation:run-dayparting`），支持 `America/Los_Angeles` 与 `America/New_York`<br>• 预算熔断与多通道异常告警（`/automation/alerts`, `CircuitBreakerService`, `DingTalkNotifier`, `alerts:evaluate`）：监控消耗速率、CPC 飙升、CVR 骤降与 API 失败，支持真实钉钉 Webhook 加签推送与本地 Mock 回执<br>• SB / SV / DSS 创意工作台（`/ads/creatives`, `CreativeReviewService`）：支持 `sb_banner`（品牌横幅）、`sv_video`（视频创意）与 `dss_display`（展示创意），内置尺寸/时长/文件大小/HTTPS/禁用词前置校验与提审驳回重提闭环 |
| **Phase 5**<br>企业审批、细粒度权限、双边对账与 DSS<br>*Approvals, Fine Scopes, Reconciliation & DSS* | **敏感操作主管审批流**<br>**SKU / Campaign 级数据隔离**<br>**双边对账与外部变更溯源**<br>**DSS 展示广告与 CPM 分析** | • **敏感操作审批流**（`/approvals/requests`, `ApprovalService`, `ApprovalPolicyService`）：非审批权用户触发高风险调预算（`approval_budget_threshold` / `approval_budget_increase_amount` / `approval_budget_increase_pct`）或批量暂停（`>= approval_batch_pause_threshold`）时拦截并返回 HTTP `202`（`pending_approval`）；统一桥接 Phase 4 `approval` 模式规则运行单（`trigger_type='rule_action'`）；强制防自我审批校验（`requester_id === approver_id` 返回 HTTP `403` / 错误码 `40301`）；审批通过后经适配器下发并同步审计与事件打点<br>• **细粒度 SKU / Campaign 数据权限**（`/iam/data-scopes`）：在账号/店铺范围外增加 `sku_list` 与 `campaign_ids` 白名单交集控制，贯穿商品、广告实体、看板、12 级下钻、审批授权与 OpenSpout 导出<br>• **双边对账引擎**（`/approvals/reconciliation`, `ReconciliationService`, `RunReconciliationJob`, `reconciliation:run`）：支持 `incremental` / `full` 同步模式（同步或 `sync` 队列异步执行），覆盖 Campaign / Ad Group / Keyword / DSS Line Item；依据 External-Wins 覆盖本地脏数据、记录字段级 `reconciliation_logs`、在列表页展示 `Externally Modified`（`外部变更`）Diff 悬浮徽标，并写入 `external_sync` 审计与趋势图事件打点<br>• **Display Self-Serve (DSS)**（`/ads/dss`, `DssLineItemController`）：支持 `dss` 广告活动（固定 `targeting_type='audience'`，最低日预算 `$25.00`、总预算 `$50.00`）、`cpm` 计费投放项（最低 CPM `$2.00`、最低预算 `$50.00`）、8 类 `audience_segments`、6 类 `placement_slots` 及 `dss_display` 创意绑定（`300x250`/`728x90`/`970x250`/`320x50`/`160x600`/`300x600`/`1200x628`）；BCMath 精确计算 `CPM = (Spend / Impressions) * 1000`（4 位小数），全面并入 Dashboard、12 级下钻与 OpenSpout 导出 |

---

## 3. Docker 7 服务快速启动 / Docker Quick Start

### 服务拓扑 / Services (`ad_net` bridge network)

| 服务名 / Service | 镜像 / Image | 端口 / Port | 职责与启动命令 / Responsibility & Command |
| :--- | :--- | :--- | :--- |
| `nginx` | `nginx:1.27-alpine` | `${APP_PORT:-8080}:80` | 统一网关：`/api/*` 转发 `php-fpm:9000`，`/` 反向代理 `frontend:5173`（支持 Vite HMR） |
| `php-fpm` | `advertising-system-php:8.4` | `9000` (internal) | PHP 8.4 + `pdo_mysql`, `redis`, `bcmath`, `zip`, `pcntl`, `intl`, `opcache` + Composer 2 |
| `queue-worker` | `advertising-system-php:8.4` | — | `php artisan queue:work redis --queue=exports,bulk_ops,automation,sync,alerts,default --sleep=3 --tries=3 --timeout=300` |
| `scheduler` | `advertising-system-php:8.4` | — | `php artisan schedule:work`（驱动自动化巡检、分时、告警与对账调度） |
| `mysql` | `mysql:8.0` | `${MYSQL_PORT:-3306}:3306` | `utf8mb4_unicode_ci` / `InnoDB`，初始化 `advertising_system` 与 `advertising_system_testing`（用户 `ad_user`） |
| `redis` | `redis:7-alpine` | `${REDIS_PORT:-6379}:6379` | 开启 AOF 持久化（`--appendonly yes`），承载队列、缓存、分布式锁与滑动窗口限流 |
| `frontend` | `node:22-alpine` | `${FRONTEND_PORT:-5173}:5173` | 自动执行 `npm ci` 并启动 Vite Dev Server（`0.0.0.0:5173`） |

### 初始化与启动步骤 / Getting Started

```bash
# 1. 初始化后端环境变量 / Initialize backend .env
cp backend/.env.example backend/.env

# 2. 构建镜像并启动全部 7 个服务（Linux/macOS 传入宿主机 UID/GID；Windows 可直接执行 docker compose up -d --build）
WWW_UID=$(id -u) WWW_GID=$(id -g) docker compose up -d --build

# 3. 安装后端依赖、生成 APP_KEY 并执行全量迁移与演示数据填充
docker compose exec php-fpm composer install
docker compose exec php-fpm php artisan key:generate
docker compose exec php-fpm php artisan migrate --seed
```

### 访问入口 / Service Endpoints

- **前端开发工作台 / Vite Dev Server**: `http://localhost:5173`
- **统一网关入口 / Unified Nginx Gateway**: `http://localhost:8080`
- **健康检查接口 / Health Check**: `GET http://localhost:8080/api/v1/health`

### 迁移回滚与双次 Seeder 幂等性校验 / Rollback & Double-Seed Idempotency

```bash
# 验证可安全回滚重放与重复执行 Seeder 的严格幂等性
docker compose exec -T php-fpm php artisan migrate --force
docker compose exec -T php-fpm php artisan migrate:rollback --force
docker compose exec -T php-fpm php artisan migrate --force
docker compose exec -T php-fpm php artisan db:seed --force
docker compose exec -T php-fpm php artisan db:seed --force
```

---

## 4. 预置演示账号表 / Preset Demo Accounts

所有由 `TenantAndOrganizationSeeder`、`TenantRoleProvisioner` 与 `Phase5EnterpriseDssSeeder` 预置的演示账号统一使用密码 **`Password123!`**（登录页 `/login` 内置一键填充卡片）：

| 邮箱 / Email | 密码 / Password | 租户范围 / Tenant Scope | 角色与部门 / Roles & Department | 数据范围与 Phase 5 权限 / Scope, Permissions & Approval Behavior |
| :--- | :--- | :--- | :--- | :--- |
| `superadmin@adops.test` | `Password123!` | 平台全局 (`tenant_id = null`，可通过 `X-Tenant-Id` 或顶部切换器进入 `acme_global` / `nova_brands`) | 平台超级管理员 (`is_platform_admin = true`) | • 跨租户全量权限（绕过租户 RBAC 与 `DataScopeResolver` 过滤，含 `platform.tenants.*`、`approvals.manage`、`reconciliation.run`、`iam.data_scopes.manage`、`ads.dss.manage`）<br>• `userSubjectToApproval()` 返回 `false`（自身操作不被审批拦截）；切换至任意租户后可审批/驳回非本人发起的待审批工单 |
| `admin@acme.test` | `Password123!` | `acme_global` (`Acme Global Commerce`, `USD`, `America/Los_Angeles`) | `tenant_admin`（所属部门：`Growth Marketing`；同时挂名领导 `US 1P Brand Team`） | • 通过 `tenant_admin` 角色拥有 `scope_mode = 'all'`，可访问 Acme 全部 3 个店铺（`WM-US-3P-01`、`WM-US-1P-01`、`WM-CA-3P-01`）与 4 个账号（`WM-ACC-1001`~`1004`）、全量 SKU 与 DSS 活动<br>• 持有除 `platform.tenants.*` 外的全部租户权限（含 `approvals.manage`、`reconciliation.run`、`iam.data_scopes.manage`、`settings.tenant.manage`、`ads.dss.manage`）<br>• 自身修改不触发审批拦截；可在 `/approvals/requests` 审批/驳回 Acme 3 笔预置待审批工单（不可审批本人创建的工单，`40301`） |
| `operator@acme.test` | `Password123!` | `acme_global` (`Acme Global Commerce`) | `ad_operator`（所属部门：`US 3P Growth Team`） | • **用户级显式范围覆盖**（`custom`）：`store_ids = [WM-US-3P-01]`、`ad_account_ids = [WM-ACC-1001]`（`sku_list = null`、`campaign_ids = null`），可管理 `CMP-ACME-1001`~`1003` 及 DSS `CMP-ACME-DSS-01`（`DLI-ACME-01`/`02`）<br>• 持有 `ads.*.manage`、`ads.dss.manage`、`automation.rules.manage`、`approvals.view`、`reconciliation.view`、`reconciliation.run`、`exports.create`；**无** `approvals.manage`、`iam.data_scopes.manage`、`settings.tenant.manage`<br>• **受敏感操作审批流拦截**：上调预算触及 Acme 阈值（新预算 `>= $1000`、增量 `>= +$200` 或涨幅 `>= +50%`）或批量暂停 `>= 2` 个活动时返回 HTTP `202`（`pending_approval`）；调用审批/驳回接口返回 HTTP `403`（`40301`） |
| `analyst@acme.test` | `Password123!` | `acme_global` (`Acme Global Commerce`) | `analyst`（所属部门：`Data & Analytics`） | • **部门级自定义范围**（`custom`）：`store_ids = [WM-US-3P-01, WM-US-1P-01]`（覆盖 `WM-ACC-1001`~`1003`，不含加拿大站 `WM-CA-3P-01` / `WM-ACC-1004`；`sku_list = null`、`campaign_ids = null`）<br>• 仅持有全量只读权限（`dashboard.view`、`analytics.*.view`、`ads.*.view` 含 `ads.dss.view`、`approvals.view`、`reconciliation.view`、`audit.logs.view`、`tasks.view`）与 `exports.create`<br>• 可查看 DSS CPM 归因分析并导出 CSV/XLSX；无法修改广告、执行对账或审批（`40301`） |
| `admin@nova.test` | `Password123!` | `nova_brands` (`Nova Cross-Border Brands`, `USD`, `America/New_York`) | `tenant_admin`（所属部门：`Nova Ad Ops`） | • `tenant_admin` 角色 `scope_mode = 'all'`，覆盖 Nova 全部店铺与账号（`NOVA-US-3P-01` / `NOVA-ACC-2001` [USD] 与 `NOVA-MX-3P-01` / `NOVA-ACC-2002` [MXN]，含 `CMP-NOVA-DSS-01` / `DLI-NOVA-01`），与 Acme 完全隔离<br>• 持有 `approvals.manage`、`reconciliation.run`、`iam.data_scopes.manage`、`settings.tenant.manage`、`ads.dss.manage`<br>• **防自我审批演示**：`Phase5EnterpriseDssSeeder` 预置的待审批工单 `seed-approval-nova-pending`（`CMP-NOVA-2001` 日预算 `$160 -> $1600`）发起人为 `admin@nova.test`，直接由其批准/驳回将触发 `40301` 防自我审批红线拦截（需由其他管理员或 `superadmin@adops.test` 切入 `nova_brands` 决策） |

> **预置细粒度部门范围模板（Phase 5 Seeder）**: `Phase5EnterpriseDssSeeder` 同时为 Acme 部门 `US 1P Brand Team` 预置了细粒度策略：`scope_mode = 'custom'`、`ad_account_ids = [WM-ACC-1003]`、`sku_list = ['ACME-PRO-001', 'ACME-PRO-002']`、`campaign_ids = [CMP-ACME-1006, CMP-ACME-DSS-02]`，可在 `/iam/data-scopes` 页面直接查看、编辑或分配至成员进行 SKU/Campaign 级隔离验证。

---

## 5. 队列消费、定时调度与校验命令 / Queue Workers, Scheduler & Verification Commands

### 5.1 Redis 命名队列与消费者 / Named Queues & Worker

`queue-worker` 容器监听以下 6 个优先级命名队列（`docker-compose.yml`）：

```bash
php artisan queue:work redis --queue=exports,bulk_ops,automation,sync,alerts,default --sleep=3 --tries=3 --timeout=300
```

| 队列名称 / Queue | 对应 Job 类 / Job Class | 业务职责 / Purpose |
| :--- | :--- | :--- |
| `exports` | `App\Jobs\GenerateAdExportJob` | OpenSpout CSV / XLSX 流式导出生成与 `async_tasks` 状态回写 |
| `bulk_ops` | `App\Jobs\ProcessBulkAdMutationJob` | 超过 100 条或强制异步的跨实体批量调价/调预算/启停任务 |
| `automation` | `App\Jobs\RunAutomationRuleJob` | 自动化规则异步评估与执行流水（`auto` / `approval` / `dry_run`） |
| `sync` | `App\Jobs\RunReconciliationJob` | 异步全量/多账号双边对账拉取与 External-Wins 冲突覆写 |
| `alerts` | `App\Jobs\SendAlertNotificationJob` | 预算熔断与异常指标告警异步投递（钉钉 Webhook / Mock 回执） |
| `default` | — | 默认兜底队列 |

### 5.2 定时调度清单 / Scheduled Artisan Commands (`backend/routes/console.php`)

`scheduler` 容器运行 `php artisan schedule:work`，调度清单可通过 `php artisan schedule:list` 核对：

| Cron 表达式 / Schedule | Artisan 命令 / Command | 作用与可选参数 / Description & Options |
| :--- | :--- | :--- |
| `*/15 * * * *` | `php artisan automation:buybox-patrol` | Buy Box 与库存巡检，自动暂停/恢复关联推广商品（`--tenant=`, `--dry-run`） |
| `*/15 * * * *` | `php artisan automation:run-rules` | 评估并派发到期的 `auto` / `approval` 自动化规则（`--tenant=`, `--rule=`） |
| `0 * * * *` | `php artisan automation:run-dayparting` | 按 PST/EST 站点时区执行分时调价与分时预算（`--tenant=`, `--dry-run`） |
| `*/10 * * * *` | `php artisan alerts:evaluate` | 评估告警规则与预算日消耗熔断并派发通知（`--tenant=`, `--dry-run`） |
| `*/30 * * * *` | `php artisan reconciliation:run --mode=incremental` | 拉取外部平台最新状态并执行增量对账覆盖（`--mode=incremental\|full`, `--tenant=`, `--account=`） |

### 5.3 全量校验命令 / Verification Commands

```bash
# 查看已注册定时任务 / Inspect scheduled tasks
docker compose exec -T php-fpm php artisan schedule:list

# 后端全量测试（Unit + Feature）/ Full backend PHPUnit test suite
docker compose exec -T php-fpm php artisan test

# 后端代码风格校验 / Laravel Pint style check
docker compose exec -T php-fpm ./vendor/bin/pint --test

# 前端 TypeScript 类型检查与生产构建（宿主机 frontend/ 目录或 node 容器内执行）
cd frontend && npm ci && npm run type-check && npm run build
```

*(如在 CI 或宿主机 `backend/` 本地 PHP 8.4 环境执行，可直接运行 `./vendor/bin/pint --test` 与 `php artisan test`。)*

---

## 6. 浏览器端到端验收路径 / Browser E2E Acceptance Paths

启动全部 7 个服务并完成 `migrate --seed` 后，访问 `http://localhost:5173`（或 `http://localhost:8080`）按以下路径完成 V1.0 关键特性验收：

1. **敏感操作与规则审批流（`/ads/campaigns` → `/approvals/requests` → `/settings/tenant`）**:
   - 使用 `operator@acme.test` 登录，进入 **广告运营 → 广告活动**（`/ads/campaigns`），将 `CMP-ACME-1001` 日预算内联调高至 `190.00`（涨幅 `+58.33% >= +50%`）或勾选 `>= 2` 个活动执行批量暂停；界面提示进入待审批拦截（HTTP `202`），列表原活动预算/状态保持不变。
   - 切换为 `admin@acme.test` 进入 **审批与对账 → 主管审批中心**（`/approvals/requests`），在 **待我审批** Tab 查看新增申请与预置的 3 笔待批工单（含来自 `seed-run-acme-pending-approval` 的 `rule_action` 工单）；打开抽屉核对 Before/After Diff 或规则命中明细后执行 **批准并执行** / **驳回**，记录转入 **审批历史** 并同步写入 `/iam/audit-logs` 与 `/dashboard` 事件打点。
   - 在 **系统设置 → 租户参数设置**（`/settings/tenant`）可动态调整审批开关与 4 项阈值；登录 `admin@nova.test` 进入 `/approvals/requests` 查看 `seed-approval-nova-pending`，可验证系统阻止发起人审批/驳回本人请求的合规红线（`40301`）。

2. **细粒度 SKU 与 Campaign 级数据权限（`/iam/data-scopes` → `/ads/catalog` → `/dashboard`）**:
   - 使用 `admin@acme.test` 进入 **组织与权限 → 数据权限范围**（`/iam/data-scopes`），查看 `US 1P Brand Team` 预置的细粒度策略（`WM-ACC-1003` + `sku_list: ACME-PRO-001, ACME-PRO-002` + `campaign_ids: CMP-ACME-1006, CMP-ACME-DSS-02`），或为指定成员配置/编辑 `sku_list` 与 `campaign_ids` 白名单。
   - 使用受限账号登录（如 `operator@acme.test` 或绑定细粒度范围的成员），核对 **商品与就绪度**（`/ads/catalog`）、**推广商品**（`/ads/items`）、**广告活动**、**归因看板**（`/dashboard`）、**多维下钻**（`/analytics/drilldown`）及 `/tasks` OpenSpout 导出结果均严格收敛在授权交集内，越权写操作返回 `40301`。

3. **双边对账引擎与外部变更徽标（`/approvals/reconciliation` → `/ads/campaigns` / `/ads/dss` → `/dashboard`）**:
   - 进入 **广告活动**（`/ads/campaigns`）查看 `CMP-ACME-1002`、或进入 **DSS 展示广告**（`/ads/dss`）查看 `DLI-ACME-03` 行内橙色 **`外部变更`（`Externally Modified`）** 标签，悬停查看平台前后 Diff 与检出时间并点击跳转至 **双边对账中心**（`/approvals/reconciliation`）。
   - 在对账中心选择账号（如 `WM-ACC-1001`）与对账模式（`incremental` / `full`，支持同步或勾选异步队列执行）点击 **立即执行对账**；完成后在流水表展开 **查看冲突明细** 核对 `external_overwrote_local` 记录，并前往 `/iam/audit-logs`（`actor_type = external_sync`）及 `/dashboard` 趋势图查看自动叠加的 `external_sync` 事件打点；随后在列表页对标有 `外部变更` 的实体执行一次内联编辑，确认本地成功下发后该徽标自动清除。

4. **DSS 展示广告工作台、展示创意与统一 CPM 分析（`/ads/creatives` → `/ads/dss` → `/dashboard` / `/analytics/drilldown` / `/tasks`）**:
   - 进入 **广告运营 → SB / SV 创意素材**（`/ads/creatives`）查看或新建 `dss_display` 展示创意（支持 `300x250`/`728x90`/`970x250` 等规格与禁用词校验），完成提交与模拟审核通过。
   - 进入 **广告活动** 筛选类型 `dss` 查看 `CMP-ACME-DSS-01` / `CMP-ACME-DSS-02`（固定 `audience` 定向），点击进入 **DSS 展示广告**（`/ads/dss`），创建或编辑 DSS 投放项（`cpm_bid >= $2.00`、`budget >= $50.00`、多选 `audience_segments` 与 `placement_slots`、绑定 `dss_display` 创意），验证顶部 CPM 汇总卡片（`CPM = (Spend / Impressions) * 1000`）、行内编辑与批量操作，并通过右上角导出 CSV/XLSX 至 **异步任务中心**（`/tasks`）下载核对 `CPM` 列。
   - 前往 **归因看板**（`/dashboard`）与 **多维下钻**（`/analytics/drilldown` 切换至 `DSS 投放项 / dss_line_item` 维度），切换 `3d`/`14d`/`30d` 归因窗口与 `USD`/`CAD`/`MXN` 币种，验证 DSS 消耗、曝光、点击、CPM 与归因销售已完整汇入统一分析工作台。

---

## 7. API 契约与 `GET /api/v1/health` 规范 / API Contract & Health Check

- **Base URL**: `/api/v1`（核心路由拆分于 `backend/routes/api.php`, `api_iam.php`, `api_settings.php`, `api_ads.php`, `api_analytics.php`, `api_tasks.php`, `api_automation.php`, `api_approvals.php`）
- **公共请求头 / Common Headers**: `Authorization: Bearer <token>`, `Accept-Language: zh-CN | en-US`, `X-Tenant-Id`（仅平台超管生效）, `X-Display-Currency: USD | CAD | MXN`, `X-Idempotency-Key`（写操作幂等键）, `X-Mock-Fault`（Mock 故障注入调试头）
- **统一响应信封与错误码 / Envelope & Error Codes**:
  - 成功：`{ "code": 0, "message": "ok", "data": ..., "meta": { "trace_id": "...", "timestamp": "..." } }`
  - 错误码：`40001` 参数校验、`40101` 未认证、`40301` 权限/数据范围/防自我审批拦截、`40401` 资源不存在、`40901` 幂等/锁或状态冲突、`42901` 平台限流、`50001` 内部异常

`GET http://localhost:8080/api/v1/health` 响应示例（健康状态返回 `HTTP 200`，降级返回 `HTTP 503`）：

```json
{
  "code": 0,
  "message": "ok",
  "data": {
    "status": "healthy",
    "app": {
      "name": "Advertising System",
      "env": "local",
      "php_version": "8.4.x",
      "laravel_version": "12.x",
      "timezone": "UTC"
    },
    "checks": {
      "database": {
        "status": "ok",
        "latency_ms": 1.24,
        "connection": "mysql"
      },
      "redis": {
        "status": "ok",
        "latency_ms": 0.45,
        "connection": "default"
      }
    },
    "extensions": {
      "pdo_mysql": true,
      "redis": true,
      "bcmath": true,
      "zip": true,
      "pcntl": true
    },
    "packages": {
      "sanctum": true,
      "spatie_permission": {
        "installed": true,
        "teams": true,
        "team_foreign_key": "tenant_id"
      },
      "openspout": true
    }
  },
  "meta": {
    "trace_id": "019...",
    "timestamp": "2026-12-06T14:30:00Z"
  }
}
```

---

## 8. Git 分支与提交规范 / Git Workflow & Conventional Commits

- **分支规范 / Branching**:
  - `main`: 稳定基线分支（受 CI 保护，经全量回归与验收后合并）。
  - `feat/<phase-or-scope>`: 阶段特性开发分支（`feat/phase-0-foundation` ~ `feat/phase-5-enterprise-dss`）。
  - `fix/<scope>`: 缺陷修复分支。
- **提交规范 / Conventional Commits**:
  - 格式：`<type>(<scope>): <subject>`（如 `feat(approvals): implement sensitive operation approval workflow`、`feat(dss): implement dss line items`、`docs(readme): document v1 complete feature matrix, demo accounts and queue/scheduler guide`）。
  - 常用 `type`：`feat`、`fix`、`chore`、`ci`、`docs`、`refactor`、`test`。
- **行尾规范 / Line Endings**:
  - 仓库通过 `.gitattributes` 强制所有源码、配置文件、Dockerfile、Shell 脚本与 Markdown 使用 `LF`（`\n`）换行。
