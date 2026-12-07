# 模块三：核心对象层级、API 接口清单、实体配额与审核状态机

## 1. 核心数据模型层级（ER 建模参考）
```text
Advertiser (advertiserId)
 └── Campaign (campaignId: sponsoredProducts | sba | video)
      ├── Placement Settings & Placement/Platform Bid Multipliers (Campaign 级配置)
      └── Ad Group (adGroupId)  [注：SBA 与 SV 每个 Campaign 仅限 1 个有效创意配置/Profile]
           ├── Ad Items (itemId / SKU 变体级投放)
           ├── Bidded Keywords (keywordText + matchType: exact | phrase | broad)
           ├── Negative Keywords (negative exact | negative phrase)
           ├── [仅 SBA] Brand Asset 引用 (brandAssetId: Logo + Headline + clickUrl + Custom Image)
           └── [仅 SV]  Ad Group Media Profile (mediaId: MP4/MOV 视频 + SRT/VTT 字幕)
```

## 2. 核心管理接口与批量配额上限（硬编码常量表）

| 业务域 | 核心接口操作 / 路径模式 | 关键参数与系统硬配额上限（架构设计必读） |
| :--- | :--- | :--- |
| **活动管理 (Campaigns)** | `POST /api/v1/campaigns`<br>`GET / PUT / DELETE` 活动接口 | 包含 `campaignType`、`targetingType`、`dailyBudget`、`totalBudget`、`biddingStrategy`、`rollover` 等。 |
| **广告组 (Ad Groups)** | `POST /api/v1/adGroups`<br>更新与查询广告组 | 承接商品、关键词及品牌/视频创意资产。 |
| **推广商品 (Ad Items)** | 添加、查询、更新 Ad Items | - **SP 单广告组商品上限**：最多 **2,000 个 items**（支持多变体 Variant Bidding，允许向在投活动动态追加变体）。<br>- **SV 单广告组商品上限**：最少 **1 个**（建议 ≥3 个），最多 **10 个 items**。 |
| **正向关键词 (Keywords)** | 查询活动词、批量新增、修改状态与出价、拉取推荐词与词分析 | - **单次批量写入/更新上限**：单次 `POST`/`PUT` 最多 **50 个关键词**。<br>- **单次获取推荐词上限**：最多返回 **220 个推荐词**。<br>- **字符限制**：最长 **80 字符**，**禁止包含特殊字符**。<br>- **广告组容量上限**：非 SBA 活动单广告组最多 **1,000 个 `关键词 + 匹配类型` 组合**（同一词开广泛/词组/精准算 3 条）；SBA 与 SV 单广告组最多 **200 个独立竞价词**。 |
| **否定关键词 (Negative Keywords)** | 新增、查询、更新否定词 | 支持 **否定精准（Negative Exact）** 与 **否定词组（Negative Phrase）**；自 2026 年 7 月起不仅支持手动活动，还支持**采用固定出价（Fixed Bidding）的自动活动**。 |
| **版位与乘数 (Placements & Multipliers)** | 创建/查询/更新可编辑版位、版位乘数、平台乘数 | 版位编辑接口单次 `PUT` 请求最多批量更新 **10 个 Campaigns**。 |
| **品牌资产库 (Brand Asset Manager)** | `POST /api/v1/brand_assets`<br>`GET /api/v1/brand_assets`<br>`POST /api/v1/brand_assets/logo_image_upload`<br>`POST /api/v1/brand_assets/custom_image_upload`<br>`DELETE /api/v1/brand_assets/:brandAssetId/custom_image`<br>更新/删除/提交审核/查询审核 | **2026年8月19日正式上线生产环境**，全面替代旧版 `sba_profile` 接口！实现广告主级集中式品牌素材存储与复用。 |
| **视频媒体管理 (SV Media & Ad Group Media)** | 创建上传地址 ➔ 上传媒体文件 ➔ 完成上传 ➔ 更新详情/字幕 (`Update Closed Caption by ID`) ➔ 绑定 Ad Group Media | 视频上传完成后转码校验约需 **30 分钟异步处理**；单活动仅允许绑定 **1 个 Sponsored Video Profile**。 |

## 3. Sponsored Brands（品牌推广）创意参数与 URL 转义硬规范
接入 `Brand Asset Manager` 创建品牌推广素材时，任何格式违规都会在创建或审核时被拒：
1. **品牌 Logo**：仅限 `PNG` 格式，文件大小 `≤ 200 KB`，尺寸固定 `300px 宽 × 180px 高`。
2. **文案字数**：品牌名称（Brand Name）`≤ 35 字符`；标题文案（Headline Text）`≤ 45 字符`。
3. **自定义背景图（Custom Image，可选）**：`JPG` 或 `PNG`，大小 `≤ 1 MB`，宽高比 `16:9`，像素 `1200×675 px` 或更大。
4. **落地页 `clickUrl` 严格校验与字符替换规则**：
   - 必须是展示该推广品牌商品的 `https://www.walmart.com` 站内链接（仅允许：搜索结果页 Search Page、分类浏览页 Browse Page、品牌旗舰店 Brand Shop、品牌货架页 Brand Shelf）。
   - **禁止包含** `typeahead=` 查询参数（前端粘贴 URL 时需自动清洗剔除！）。
   - **强制字符编码替换**：URL 中的 `:` 必须替换为 `%3A`；`+` 必须替换为 `%20`；`||` 必须替换为 `%7C%7C`。

## 4. Sponsored Videos（视频推广）6 步异步创建工作流
视频推广涉及大文件异步转码，本地系统必须设计为**异步任务队列编排**：
1. **申请上传地址**：调用创建媒体上传目标接口，获取视频预签名地址 `uploadUrl`、字幕地址 `captionUrl` 及 `mediaUploadRequestId`。
2. **直传二进制文件**：上传 `.MP4` 或 `.MOV` 视频至 `uploadUrl`，并上传 `.srt` 或 `.vtt` 字幕文件至 `captionUrl`（注意 Walmart 审核政策对有声视频强制要求字幕支持）。
3. **确认完成并轮询处理状态**：携带 `mediaUploadRequestId` 和 `mediaName` 提交完成通知以生成 `mediaId`；平台异步校验耗时约 **30 分钟**，需轮询媒体列表/详情确认校验通过后方可绑定广告组。
4. **创建活动与广告组**：指定 `campaignType: "video"`、`targetingType: "manual"`，并创建 Ad Group。
5. **绑定视频 Profile**：将 `mediaId` 绑定至 Ad Group（默认 `status: "enabled"`，`reviewStatus: "pending"`）。
6. **挂载商品与关键词并提审**：添加 1–10 个商品（`reviewStatus` 默认为 `pending`）和最多 200 个竞价词（出价 `≥ $0.50`，`status` 默认为 `pending`），随后走审核流程。

## 5. 审核状态机与“审核期编辑锁”（SBA 与 SV 核心状态控制）
Sponsored Brands 与 Sponsored Videos 在首次上线或修改核心内容时，必须提交审核（Submit Review ➔ Fetch Review Status）。当审核处于 **`pending`（待审）或 `in-progress`（审核中）** 状态时，平台实施严格的**部分字段写锁定**：
- **审核期间【允许】的操作**：修改已有关键词出价（Bid）、修改活动预算（Budget）、修改活动结束日期（`endDate`）、暂停/禁用某个商品或关键词、取消当前审核（Cancel Review）。
- **审核期间【严禁】的操作**：新增或重新启用（Re-enable）商品、新增或重新启用关键词、修改视频 Profile / 品牌创意资产、重复提交第二次审核请求。
- **系统交互设计方案**：如果运营人员在审核期间需要在你的系统里加词或加品，后端应自动编排 **「调用 Cancel Review 取消审核 ➔ 执行加词/加品接口 ➔ 重新调用 Submit Review 提审」** 的三步事务流。