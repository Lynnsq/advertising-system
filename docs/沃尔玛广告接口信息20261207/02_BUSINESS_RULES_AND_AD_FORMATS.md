# 模块二：广告业务规则、竞价机制、预算底线与投放资格

## 1. 计费与竞价底层逻辑（与 Amazon 的核心差异）
- **计费模式**：Sponsored Products（SP）、Sponsored Brands（SB/SBA）、Sponsored Videos（SV）三大搜索广告全部采用 **CPC（按点击付费）**。
- **竞价模型（Advanced Second-Price Auction）**：Walmart 已全面运行在**高级广义第二高价竞价机制**上（早期曾为第一高价，现已全面升级）。系统首先综合评估商品相关性（历史表现、买家的搜索意图、商品上下文相关性）与最高出价（Max Bid）决出胜者，赢家仅需按击败下一顺位竞争者所需的底价（例如高出 $0.01）付费，而非直接扣除最高出价。

## 2. 三大广告类型准入门槛与零售准备度（Retail Readiness）
在设计本地商品选品器和预校验规则时，**必须拦截不符合投放资格的 SKU**，否则创建或投放不会产生任何曝光：

| 广告类型 (`campaignType`) | 支持的 `targetingType` | 广告主资质要求 | 商品（Ad Item）准入与停投硬规则 |
| :--- | :--- | :--- | :--- |
| **Sponsored Products** (`sponsoredProducts`) | `auto`（自动）<br>`manual`（手动） | 1P 供应商 & 3P 卖家均可直接投放 | 商品必须同时满足 3 个条件：<br>1. **已发布上架（Published on Walmart.com）**<br>2. **有库存（In Stock）**<br>3. **赢得黄金购物车（Winning the Buy Box）**<br>*注：投放中一旦丢失 Buy Box 或断货，广告自动停止展示。* |
| **Sponsored Brands** (`sba`) | 仅 `manual` | 必须是品牌所有者或授权代表：<br>1. 主体位于美国、中国、中国香港、英国或印度<br>2. 持有 **USPTO（美国专利商标局）** 注册商标<br>3. 已入驻 **Walmart Brand Portal** | 广告组至少包含 **2–3 个符合条件的在售且具备 Buy Box 的同品牌商品**（前端最多同时展示 4 个商品，单个广告组最多可加 10 个商品轮替）；且**必须通过人工/系统内容审核**。 |
| **Sponsored Videos** (`video`) | 仅 `manual` | 与 Sponsored Brands 相同（需 USPTO 商标 + Walmart Brand Portal 认证，1P/3P 均支持） | 单个广告组添加 **1 至 10 个商品**（官方强烈建议**至少添加 3 个**，防止单品断货导致整个视频广告停投）；视频、字幕与关联商品/词**必须通过审核**。 |

## 3. 预算体系、结转规则与最低出价红线（US 美国站标准）
- **预算控制维度**：活动级支持设置日预算（`dailyBudget`）、总预算（`totalBudget`）、预算类型（`budgetType`，支持单选或同时开启 `both`）、起止日期（`startDate` / `endDate`，格式 `yyyy-mm-dd`）以及**未花费日预算结转（`rollover`）**——当日未花完的日预算可自动滚入次日继续消耗。
- **最低预算门槛（按账号身份区分，表单校验必做）**：
  - **3P 第三方卖家（Marketplace Sellers）**：最低日预算 **$10**，最低总预算 **$50**。
  - **1P 自营供应商（Suppliers）**：最低日预算 **$50**，最低总预算 **$100**。（Walmart 官方建议初始日预算设为 $100 以避免高峰期提前撞线离线。）
  - *(多站点扩展提示：若未来扩展加拿大站 Canada，3P 卖家门槛为日预算 $5 CAD、总预算 $20 CAD、SP 最低出价 $0.10 CAD，数据库币种与校验策略需支持按站点配置化。)*
- **竞价策略枚举（`biddingStrategy.strategy`）**：
  1. `FIXED`（固定出价，默认模式）
  2. `DYNAMIC`（动态出价，根据转化概率实时调整）
  3. `TROAS`（目标广告支出回报率自动出价）
- **最低 CPC 出价底线（Minimum Bid Floors - US）**：
  - **Sponsored Products 自动广告（Auto）**：**$0.20**
  - **Sponsored Products 手动广告（Manual）**：**$0.30**
  - **Sponsored Brands（SBA）**：行业与各版位底线在 **$0.50 – $1.00** 区间（需结合沙盒接口实时校验返回值）
  - **Sponsored Videos（SV）**：自 **2026 年 7 月 23 日起已从 $0.80 正式下调至 $0.50**

## 4. 版位（Placements）与出价乘数（Bid Multipliers）业务矩阵
Walmart 支持在基础出价之上按**展示版位（Placement）**和**终端平台（Platform）**设置百分比溢价乘数（接口字段范围 `0` 至 `50000`；**小数位最多保留前 2 位，超出部分由平台直接截断且不四舍五入**）：
- **Placement Multiplier（版位溢价，仅限 Sponsored Products）**：
  - **自动活动（Auto）可调版位**：`Buy-Box`（黄金购物车推荐位）、`Search Ingrid`（搜索结果网格位）、`Stock Up`（复购补货页）、`Home Page`（首页）。
  - **手动活动（Manual）可调版位**：仅 `Buy-Box`、`Search Ingrid`。
  - *(注：其他如 Carousel 轮播位等可作为版位开关或报表维度查看，但不可单独设手动乘数。)*
- **Platform Multiplier（终端平台溢价）**：支持对 `Desktop`（桌面端）、`App`（Walmart 原生应用）、`Mobile`（移动网页端）分别设置 0% 以上的溢价百分比。
- **互斥硬约束**：**当活动采用 `TROAS` 竞价策略时，系统不支持设置 Placement Bid Multipliers（版位溢价）**，前端 UI 和后端校验必须对 `TROAS` 活动禁用版位乘数设置，否则触发 `422 Unprocessable Entity`。