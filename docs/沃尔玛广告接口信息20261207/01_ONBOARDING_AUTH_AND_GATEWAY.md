# 模块一：开发者准入、多租户授权与 RSA 网关鉴权规范

## 1. 合作伙伴准入（Partner Onboarding）与账号权限发现
Walmart Connect 搜索广告 API 采用**合作伙伴准入制（API Partner）**，支持技术服务商（Technology Providers）、代理商（Agencies）及技术型代理商（Technology-enabled Agencies）通过 Partner Onboarding Hub 申请接入，同时支持申请“仅报表权限（Reporting Only Access）”。新合作伙伴需通过 `www.walmartconnect.com/contact` 联系官方团队走准入流程，获取沙盒与生产凭证。

### 多租户（多广告主）授权与 `advertiserId` 发现流程
- **与卖家 API 的本质区别**：Walmart Marketplace 店铺 API 是每个卖家单独走 OAuth 授权换取 Token；而 **Walmart Connect 广告 API 的 Partner 凭证（`auth_token`、`WM_CONSUMER.ID`、公私钥对）在服务商级别是全局唯一的，所有已授权广告主共用同一套请求头**。
- **广告主授权动作**：广告主管理员需在 Walmart Connect Ad Center 后台将账号权限授予你的 API Partner。
- **程序化拉取已授权广告主列表**：
  1. 调用 **Advertiser Attributes API**（`Create Advertiser Attributes Snapshot`）发起快照请求并获取 `Snapshot ID`。
  2. 携带 `Snapshot ID` 调用 **Retrieve Snapshots** 接口获取下载链接，解析报告即可拿到当前服务商有权访问的全部 `advertiserId` 及账户属性（如 1P/3P 类型等）。
- **多租户隔离传参**：所有业务接口均通过 Query 参数（如 `?advertiserId=400001`）或请求体中的 `advertiserId`（Integer）指定目标广告主。

## 2. 环境网关地址（Base URLs）
- **沙盒环境（Sandbox / Staging）**：
  `https://developer.api.stg.walmart.com/api-proxy/service/WPA/Api/v1/`
- **生产环境（Production）**：
  `https://developer.api.walmart.com/api-proxy/service/WPA/Api/v1/`
  *(注：对于 v2 接口如 Snapshot Reports v2，路径前缀对应切换为 `/v2/`；官方提供 Postman Collection 用于沙盒联调。)*

## 3. 请求头与 RSA-SHA256 动态签名算法（极易踩坑点）
每次调用 Walmart Connect API 都**必须**携带以下 HTTP Headers：

| Header 名称 | 必填 | 值说明与注意事项 |
| :--- | :---: | :--- |
| `Authorization` | 是 | 格式为 `Bearer <auth_token>`。该 `auth_token` 在 Partner Onboarding 时由官方发放，对名下所有 `advertiserId` 通用。 |
| `WM_CONSUMER.ID` | 是 | 官方在 Onboarding 时分配的唯一 Consumer ID，对所有广告主通用。 |
| `WM_SEC.KEY_VERSION` | 是 | 密钥版本号（通常为 `1`），对所有广告主通用。 |
| `WM_CONSUMER.intimestamp` | 是 | 生成签名时的 Unix Epoch 时间戳（通常为毫秒级时间戳，需与签名串内完全一致）。 |
| `WM_SEC.AUTH_SIGNATURE` | 是 | 基于私钥对规范化字符串进行 `SHA256withRSA` 签名后再 Base64 编码的结果。 |
| `Content-Type` / `Accept` | 是 | `application/json`（文件流上传除外）。 |

### `WM_SEC.AUTH_SIGNATURE` 签名构造规范
1. **按字段名字母序拼接待签名字符串**（使用换行符 `\n` 分隔，且**末尾必须带 `\n`**）：
   ```text
   <WM_CONSUMER.ID>\n<WM_CONSUMER.intimestamp>\n<WM_SEC.KEY_VERSION>\n
   ```
   *拼接示例*：
   ```text
   83f82845-f12c-48ae-a7a6-8a9b0461c3ab\n1440058729000\n1\n
   ```
2. **RSA 签名与编码**：使用 Partner 准入时签发的 PKCS#8 RSA Private Key，采用 `SHA256withRSA` 算法对上述 UTF-8 字符串签名，并将二进制签名结果进行 **Base64 编码**，填入 `WM_SEC.AUTH_SIGNATURE`。
3. **签名有效期（TTL）**：每次生成的签名有效期仅为 **3 分钟（180 秒）**！超过 3 分钟网关直接返回 `403 Unauthorized / FORBIDDEN`。
   - **架构强制要求**：严禁长时缓存签名，必须在网关客户端（HTTP Client Interceptor / Middleware）每次发请求前实时计算签名，且部署服务器必须开启 NTP 时间同步防止时钟漂移。