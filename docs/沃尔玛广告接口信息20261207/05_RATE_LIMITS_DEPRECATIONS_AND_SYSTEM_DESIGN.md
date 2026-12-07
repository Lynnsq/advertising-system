# 模块五：限流风控、2026–2027 废弃接口避坑指南与系统架构建议

## 1. API 限流机制（Throttling）、错误码与自监控接口
Walmart Connect 对所有 Sponsored Search 接口按**集成商（Integrator）维度实施小时级窗口限流（Hourly Rate Limits）**。

### 核心 HTTP 状态码处理策略
- `200 OK`：请求成功。
- `400 Bad Request`：JSON 语法或参数格式错误（不可直接重试，需记录请求载荷排查）。
- `403 Unauthorized`：凭证无效，或 **`WM_SEC.AUTH_SIGNATURE` 超过 3 分钟 TTL 过期**（检查机器时钟偏移并重新生成签名重试）。
- `404 Entity Not Found`：传入了错误的 `campaignId` / `advertiserId` 等。
- `422 Unprocessable Entity`：语法正确但违反业务规则（如出价低于 $0.20/$0.30/$0.50、TROAS 活动设了版位乘数、审核锁定期间强行加词等，需透传业务错误提示给前端用户）。
- **`429 Too Many Requests`**：触发小时级限流！官方规范明确要求：**等待 10 分钟后重试（Retry after 10 minutes），并结合指数退避（Exponential Backoff）**。
- `500 / 520 / 503 / 521`：Walmart 服务端内部异常或网关暂时不可用，放入延迟队列稍后重试。

### 主动配额监控：API Usage Analyzer
系统应当定时调用官方提供的 **`API Usage Analyzer`（`Get Last Hour API Usage`）** 接口，实时获取过去一小时内的各接口调用计数。当使用率逼近安全水位（如达到 80%）时，本地网关主动对低优先级任务（如批量同步、非紧急拓词）降级限速，确保高优先级任务（用户页面实时保存、紧急暂停止损）不被 `429` 阻塞。

## 2. 官方推荐的最佳调用频次（调度中心 Cron 设计准则）
根据《Sponsored Search API Best Practices Guide》，触发 `429` 的五大主因是：一天多次拉取日报快照、高频轮询 Stats API、每小时跑一次自动调价、逐条 `GET` 同步实体、高频查商品目录。架构师应按以下黄金节拍设计定时任务：
1. **离线绩效报表（Snapshot Reports v2）**：**每天仅拉取 1 次**（配合 `Get Latest Report Date V2` 触发），并将不同租户的请求均匀打散在时间窗内，严禁整点爆发式并发。
2. **自动竞价与关键词优化引擎（Bid & Keyword Optimization）**：**每 4 至 5 小时执行一次**（因为底层转化归因数据每 24 小时才更新一次，每小时调价不仅无效还会打爆配额；日内微调可结合 `GET /api/v1/stats` 的花费与预算撞线指标辅助决策）。
3. **全量结构同步**：每日低峰期通过 `POST /api/v1/snapshot/entity` 做全量快照对账，增量写操作由本系统落库后异步同步。

## 3. 2026–2027 官方废弃日程表（Deprecation Log —— 新系统严禁踩坑！）
新启动接入的系统务必避开网上旧教程或旧开源 SDK 里的过时接口。以下是官方 `Deprecation Schedule & Log` 公布的硬性下线时间表，到期后调用旧接口将直接报错失败：

| 旧版废弃能力 / 接口 | 正式废弃截止日期 | 新系统必须直接采用的替代方案 |
| :--- | :---: | :--- |
| `POST /api/v1/snapshot/report`（旧版报表快照 v1） | **2026-03-02（已停用）** | 全面使用 **`POST /api/v2/snapshot/report`（Snapshot Reports v2）** |
| `GET / POST / PUT /api/v1/sba_profile` 及 v1 图片上传 | **2026-04-08（已停用）** | 禁止使用任何 v1/v2 `sba_profile`，直接接入 **Brand Asset Manager** |
| Snapshot v2 中的 `reportType: "outOfBudgetRecommendations"` | **2026-04-08（已停用）** | 改用 **Campaign Recommendations API**（传 `recommendationType: "outOfBudget"`） |
| 部分旧版关键词推荐类型与废弃报表字段 | **2026-07-15（已停用）** | 关键词匹配推荐改传 `recommendationType: "matchTypeKeywordRecommendations"` |
| **`POST /api/v2/sba_profile`**<br>**`POST /api/v2/sba_profile_image_upload`**<br>**`POST /api/v2/sba_custom_image_upload`**<br>**`DELETE /api/v2/sba_profile/:id/custom_image`** | **2027-01-31（即将停用！）** | **高危预警**：距离停用仅剩不到 2 个月！Sponsored Brands 必须 100% 基于 **`/api/v1/brand_assets`（Brand Asset Manager）** 开发！ |

## 4. 给自研广告系统的六大核心架构设计建议
1. **统一网关与令牌桶调度层（Gateway & Rate Limiter）**：封装独立的 `WalmartConnectClient`，内置**实时 RSA-SHA256 签名生成器**（防 3 分钟过期）、基于 Redis 的**分接口小时级滑动窗口限流器**、**429 自动暂停 10 分钟熔断器** 以及每 15–30 分钟一次的 `API Usage Analyzer` 水位巡检任务。
2. **1P 与 3P 账号多态策略模式（1P/3P Polymorphism）**：在 `advertiser` 主表中明确记录 `account_type`（`1P_SUPPLIER` vs `3P_SELLER`）和 `brand_portal_verified` 标识。利用策略模式动态切换预算校验底线（$10/$50 vs $50/$100）和报表拉取清单（仅对 1P 调度 `brand` 与 `category` 报表）。
3. **商品零售状态联动引擎（Buy Box & Inventory Guard）**：结合 Walmart Marketplace Item/Inventory API 或每日解析广告侧的 `itemHealth` 报表与 `Item Alerts`，在本地标记每个 SKU 的 `in_stock` 和 `buy_box_winner` 状态——既能在创建广告选品时高亮拦截无展示资格商品，又能在分析曝光暴跌时秒级定位“丢购物车/断货”根因。
4. **通用异步快照状态机（Universal Snapshot Poller）**：Walmart 重度依赖“提交请求拿 `snapshotId` ➔ 轮询状态 ➔ 下载解析文件”的异步架构（涵盖：账号列表 `Advertiser Attributes`、绩效报表 `Snapshot v2`、实体同步 `Entity Snapshot`、审计日志 `Audit Snapshot`、增长推荐 `Recommendations`）。架构上应抽象一套**通用的异步快照任务引擎（Snapshot Job Engine）**，统一处理提交、指数退避轮询、大文件流式解压入库与失败重试。
5. **全渠道多归因宽表设计（Omnichannel Metrics Schema）**：事实表按 `(advertiser_id, report_date, entity_type, entity_id)` 分区，同时保存 `3d / 14d / 30d` 三个窗口的**线上归因销售额**与**线下门店（In-Store）归因销售额**。每日拉取过去 14–30 天的滑动窗口回刷历史延迟转化（注意绝对不能跨出 **62 天回溯上限**）。
6. **站外 Google Shopping 补充隔离（Marketplace SEM Adapter）**：若后续为 3P 卖家接入 `marketplace.walmartapis.com/v3/advertising/sem/...`，必须在微服务或 Adapter 层与 Walmart Connect 完全解耦，因为它走的是卖家级 15 分钟 OAuth 2.0 Bearer Token（`POST /v3/token`）而非 Partner 级 RSA 签名。