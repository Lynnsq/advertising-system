# 模块四：数据报表、全渠道归因、准实时监控与实体同步架构

## 1. 离线绩效报表：Snapshot Reports v2（唯一主力报表通道）
- **版本警告**：旧版 `POST /api/v1/snapshot/report` 已于 **2026 年 3 月 2 日正式废弃**，所有报表请求必须调用 **`POST /api/v2/snapshot/report`** 并轮询下载结果文件。
- **数据刷新频率与前置探针**：离线归因报表**每 24 小时仅刷新一次**。拉取日报前，应先调用 **`Get Latest Report Date V2`** 接口探测当日最新就绪的报表日期，避免数据未产出时无效轮询。
- **62 天时间窗口硬限制**：Snapshot Reports v2 的单次可拉取历史回溯窗口上限为 **62 天**（自 2025 年 10 月 8 日起由原来的 90 天缩短为 62 天，与后台保持一致）。请求中的 `startDate` 与 `endDate` **必须落在最近 62 天之内**，因此自研系统**必须在广告主授权接入首日立即拉满 62 天历史数据并永久落库沉淀**！

### Snapshot Reports v2 的 14 种 `reportType` 权限与适用矩阵
设计报表调度器时，必须根据**活动类型**与**广告主身份（1P vs 3P）**做路由过滤，否则对 3P 卖家请求 1P 专属报表会直接报错：

| `reportType` 参数值 | 对应业务报表名称 | SP 自动 | SP 手动 | SB 品牌 | SV 视频 | 广告主身份限制 |
| :--- | :--- | :---: | :---: | :---: | :---: | :--- |
| `adItem` | 商品绩效报表 (Item Performance) | 支持 | 支持 | 支持 | 支持 | 1P & 3P 通用 |
| `adGroup` | 广告组绩效报表 (Ad Group Performance) | 支持 | 支持 | 支持 | 支持 | 1P & 3P 通用 |
| `platform` | 终端平台报表 (Platform Performance) | 支持 | 支持 | 支持 | 支持 | 1P & 3P 通用 |
| `pageType` | 页面类型报表 (Page Type Performance) | 支持 | 支持 | 支持 | 支持 | 1P & 3P 通用 |
| `keyword` | 竞价词绩效报表 (Keyword Performance) | 不支持 | 支持 | 支持 | 支持 | 1P & 3P 通用 |
| `placement` | 版位绩效报表 (Placement Performance) | 支持 | 支持 | 不支持 | 不支持 | 1P & 3P 通用 |
| `itemKeyword` | 商品×关键词交叉报表 (Item Keyword) | 支持 | 支持 | 不支持 | 不支持 | 1P & 3P 通用 |
| `searchImpression` | 搜索词展示份额报表 (Search Term Impression Share) | 支持 | 支持 | 不支持 | 不支持 | 1P & 3P 通用 |
| `videoCampaigns` | 视频活动绩效报表 (SV Campaign Performance) | 不支持 | 不支持 | 不支持 | 支持 | 1P & 3P 通用 |
| `videoKeywords` | 视频关键词绩效报表 (SV Keyword Performance) | 不支持 | 不支持 | 不支持 | 支持 | 1P & 3P 通用 |
| `attributedPurchases`| 归因购买明细报表 (Attributed Purchases) | 支持 | 支持 | 支持 | 支持 | 1P & 3P 通用 |
| `itemHealth` | 商品健康度报表 (Item Health，含断货/丢购物车诊断) | 支持 | 支持 | 支持 | 支持 | 1P & 3P 通用 |
| `brand` | 品牌维度绩效报表 (Brand Performance) | 支持 | 支持 | 支持 | 支持 | **仅限 1P 供应商** |
| `category` | 类目维度绩效报表 (Category Performance) | 支持 | 支持 | 支持 | 不支持 | **仅限 1P 供应商** |

> **ETL 解析边界警告**：在 SBA 和 SV 的关键词报表中，若某行展示的是类目级汇总表现（即 `matchType` 为 `category` 时），返回的 `keywordId` 字段会为空（null/empty），数据库唯一键和 ETL 解析器不可将 `keywordId` 设为强制非空！

## 2. 全渠道归因窗口与线下门店归因指标（Walmart 独家特色）
Walmart 拥有全美庞大的线下商超网络，其报表指标体系与纯电商平台最大的区别在于**同时提供多窗口归因与“线上点击/曝光 ➔ 线下门店购买（In-Store Attribution）”全渠道指标**：
- **三大归因窗口后缀**：同时输出 **3 天（`3days`）、14 天（`14days`）、30 天（`30days`）** 归因数据（数据库宽表建议同时存储 3/14/30 天三套转化字段，允许用户在 BI 看板自由切换口径）。
- **核心归因指标分类**：
  - **线上归因销售额**：`attributedSales3days` / `attributedSales14days` / `attributedSales30days`（区分推广本品销售额与同品牌光环效应其他 SKU 销售额）。
  - **线下实体店归因指标（In-Store）**：`inStoreAdvertisedSales{3,14,30}days`（线下推广品销售额）、`inStoreOtherSales{3,14,30}days`（线下关联品销售额）、`inStoreOrders{3,14,30}days`（线下归因订单数）、`inStoreUnitsSold{3,14,30}days`（线下售出件数）。
  - **品牌新客指标（NTB, New-to-Brand）**：支持 NTB 订单数与 NTB 销售额追踪（尤其适用于 Sponsored Brands 品牌拉新效果评估）。

## 3. 日内准实时监控：Stats API（分时预算撞线预警利器）
由于离线报表每天只更新一次，日内盯盘、分时调价与预算风控必须依赖 **Stats API**：
- **接口路径**：`GET /api/v1/stats?campaignId={campaignId}&advertiserId={advertiserId}`
- **返回数据**：当日准实时（Near-real-time）的曝光量（Impressions）、点击量（Clicks）、广告花费（Ad Spend）以及**活动预算耗尽洞察（Budget Cap-out Insights）**。

## 4. 广告实体全量同步与操作审计：Entity Snapshot & Audit Snapshot
- **Campaign Entity Snapshot（`POST /api/v1/snapshot/entity`）**：
  - **严禁循环调 `GET` 同步结构**：官方明确要求，同步广告主名下的活动、广告组、商品、关键词（包括 SV 实体同步）时，不要逐个调用 `GET /api/v1/keywords` 等列表接口，而必须使用 `POST /api/v1/snapshot/entity`（传入 `entityType: "campaign"` / `"keyword"` 等）生成全量实体文件快照一次性拉回本地比对入库。
- **Audit Snapshot（审计日志快照）**：
  - 支持异步导出指定广告主的实体变更历史（包含 `updatedAt` 时间戳、`modifier` 修改人、修改前后的 `bid` / `state` 等 JSON 明细），用于识别“客户在 Walmart 后台手动改了出价导致与本地系统不一致”的冲突场景。

## 5. 智能增长与行业洞察接口（AI 拓词与智能调价数据源）
1. **建议出价（Suggested Bids）与推荐词（Suggested Keywords）**：每日更新一次；自动活动提供 **产品类型（Product Type）级** 建议出价，手动活动提供 **关键词 + 匹配类型（`exact`/`phrase`/`broad`）级** 差异化建议出价（注：建议出价基于近 30 天胜出均价计算，不考虑活动预算节奏）。
2. **智能推荐中心（Growth Opportunities Snapshots）**：
   - **Item Recommendations & Item Alerts**：推荐高潜推广商品，并通过 Item Alerts 提前预警商品异常并自动触发修复工作流。
   - **Keyword Recommendations**：包含匹配类型扩展推荐（`matchTypeKeywordRecommendations`）。
   - **Campaign Recommendations**：每日刷新，涵盖 SP/SB/SV，包括**预算耗尽提额建议（`recommendationType: "outOfBudget"`）**。
3. **全站热搜趋势报告（Top Search Trends Report - Insights）**：
   - 每日生成一次，包含过去 **7 天滚动聚合** 的全站买家真实原始搜索词排名（含自然搜索与广告搜索，**单份文件最多达 300,000 行**）。
   - **跨租户共享架构优化**：该报告是 **Advertiser Agnostic（与具体广告主无关，所有 Partner 每天拿到的是同一份全站数据）**！因此系统**全局每天只需调用下载 1 次**即可供所有租户共享查询，包含每个热搜词下按自然销量排名的 Top 3 商品及其点击份额（Click Share）与转化份额（Conversion Share）。