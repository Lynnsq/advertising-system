# Walmart 广告平台接入全景索引（供 AI 架构师 / 开发助手阅读）

## 1. 文档定位与适用时间基准
本知识库基于 Walmart Developer Portal 官方文档（截至 2026 年第四季度最新规范及 2027 年初 API 演进路线图）整理。用于指导自研广告系统（AdTech / ERP / 智能投放系统）接入 Walmart 广告生态的**架构设计、数据库建模、网关鉴权、状态机控制及报表 ETL 开发**。

## 2. 本地文档目录导航
在进行系统设计或代码编写前，请 AI 助手按需检索以下关联规范文档：
- `00_README_AI_INDEX.md`：平台三大广告 API 体系边界辨析与全局导航（当前文档）。
- `01_ONBOARDING_AUTH_AND_GATEWAY.md`：Partner 准入、多租户 `advertiserId` 发现机制、环境网关地址及 RSA-SHA256 动态签名算法规范。
- `02_BUSINESS_RULES_AND_AD_FORMATS.md`：广义第二高价竞价逻辑、SP/SB/SV 三大广告形态准入规则、1P/3P 预算与出价红线、版位与终端溢价乘数互斥约束。
- `03_API_ENDPOINTS_AND_WORKFLOWS.md`：ER 层级关系、核心管理接口配额上限、Brand Asset Manager 创意规范、SV 视频 6 步异步上传流及审核期编辑锁状态机。
- `04_REPORTING_ATTRIBUTION_AND_SYNC.md`：Snapshot Reports v2 报表矩阵（62天回溯限制）、线上+线下门店（In-Store）全渠道多窗口归因、Stats 准实时盯盘及 Entity/Audit 快照同步机制。
- `05_RATE_LIMITS_DEPRECATIONS_AND_SYSTEM_DESIGN.md`：小时级限流与 `429` 退避机制、API Usage Analyzer 自监控、2026–2027 废弃接口避坑清单及六大核心架构设计建议。

## 3. 核心认知：Walmart 广告 API 的三大独立体系（切勿混淆！）
在 Walmart 开发者门户（`developer.walmart.com`）中，“广告 API”并非单一网关，而是分为**三套完全不同的业务与技术体系**（另有独立的山姆会员店 Sam's Advertising APIs）：

| 体系名称 | 官方文档入口路径 | 适用广告主类型 | 核心广告形态 | 网关域名与鉴权方式 | 接入优先级建议 |
| :--- | :--- | :--- | :--- | :--- | :--- |
| **1. Walmart Connect - Sponsored Search APIs**（核心搜索广告） | `/advertising-partners-search` | **1P 供应商 (Suppliers)** & **3P 第三方卖家 (Sellers)** | **商品推广 (Sponsored Products)**、**品牌推广 (Sponsored Brands / SBA)**、**视频推广 (Sponsored Videos)** | `developer.api.walmart.com/api-proxy/service/WPA/Api/...`；采用 **Partner Bearer Token + 每次请求 RSA-SHA256 签名** | **P0（必接核心）**：绝大多数跨境/本土电商广告系统的主战场 |
| **2. Walmart Connect - Display Ads APIs**（站内展示广告） | `/advertising-partners` | 品牌方 / 代理商 / AdTech 合作方 | 站内展示广告（Display 自助投放、素材预览与活动优化） | `.../api-proxy/service/display/api/v1/...`；同样采用 **Partner Bearer Token + RSA-SHA256 签名** | **P2（品牌展示扩展）**：适合大型品牌代理平台 |
| **3. Walmart Marketplace - SEM APIs**（站外引流广告） | `/us-marketplace/docs/advertising` & `/global-marketplace/docs/search-engine-marketing` | **仅限 3P 第三方卖家 (Sellers)** | 借助 **Google Shopping** 为 Walmart.com 商品购买站外付费流量 | `marketplace.walmartapis.com/v3/advertising/sem/...`；复用卖家中心 **OAuth 2.0 (`POST /v3/token`，15分钟有效期 `WM_SEC.ACCESS_TOKEN`)** | **P1/P2（站外补充）**：若系统已接 Marketplace 订单/商品 API，可顺带接入 |

> **AI 研发提示**：本知识库 `01` 至 `05` 模块重点深挖最核心的 **Walmart Connect - Sponsored Search APIs**，所有字段约束、限流规则和废弃时间表均以此为准。