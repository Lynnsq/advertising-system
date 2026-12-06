# 企业级跨境电商多平台广告管理后台系统
# Enterprise Cross-Border Multi-Platform Ad Management System

> 架构基线文档 / Architecture Baseline: [docs/architecture.md](docs/architecture.md) (v1.1)  
> 定位 / Positioning: 多租户 SaaS 跨境电商广告运营工作台（V1 深度覆盖 **Walmart Connect SP / SB / SV / DSS**，通过 `AdPlatformAdapterInterface` 扩展多平台）。

---

## 1. 技术栈 / Tech Stack

| 层级 / Layer | 技术选型 / Stack | 关键约束 / Key Constraints |
| :--- | :--- | :--- |
| **Backend** | PHP 8.4 + Laravel 12 | `declare(strict_types=1);`、Sanctum Bearer Token、`spatie/laravel-permission` (`teams=true`, `team_foreign_key='tenant_id'`)、OpenSpout 流式导出、BCMath 高精度金额/指标计算 |
| **Frontend** | Vue 3 (`<script setup>`) + TypeScript + Vite | Pinia、Vue Router 4、Ant Design Vue v4、Apache ECharts、Axios、Day.js (`utc`/`timezone`)、`vue-i18n`（`zh-CN` / `en-US`）、亮/暗双主题 |
| **Data & Queue** | MySQL 8.0 (`InnoDB`, `utf8mb4_unicode_ci`) + Redis 7 | 金额/预算 `DECIMAL(14,2)`，出价/乘数/汇率/CPC `DECIMAL(12,4)`；Redis 承载缓存、限流桶、分布式锁与异步队列（`exports`, `bulk_ops`, `automation`, `sync`, `alerts`, `default`） |
| **Infra & CI** | Docker Compose (7 services) + GitHub Actions | `nginx`, `php-fpm`, `queue-worker`, `scheduler`, `mysql`, `redis`, `frontend` |

---

## 2. Docker 7 服务快速启动 / Docker Quick Start

### 服务拓扑 / Services (`ad_net` bridge network)

1. `nginx` (`nginx:1.27-alpine`) — 统一入口 `${APP_PORT:-8080}:80`（`/api/*` 转发 `php-fpm:9000`，`/` 反向代理 `frontend:5173` 并支持 Vite HMR）
2. `php-fpm` (`advertising-system-php:8.4`) — PHP 8.4 + `pdo_mysql`, `redis`, `bcmath`, `zip`, `pcntl`, `intl`, `opcache` + Composer 2
3. `queue-worker` (`advertising-system-php:8.4`) — `php artisan queue:work redis --queue=exports,bulk_ops,automation,sync,alerts,default --sleep=3 --tries=3 --timeout=300`
4. `scheduler` (`advertising-system-php:8.4`) — `php artisan schedule:work`
5. `mysql` (`mysql:8.0`) — 自动初始化 `advertising_system` 与 `advertising_system_testing`（`utf8mb4_unicode_ci`）
6. `redis` (`redis:7-alpine`) — 开启 AOF 持久化（`--appendonly yes`）
7. `frontend` (`node:22-alpine`) — Vite Dev Server (`0.0.0.0:5173`)

### 启动步骤 / Getting Started

```bash
# 1. 准备后端环境变量 / Prepare backend .env
cp backend/.env.example backend/.env

# 2. 构建 PHP 镜像并启动全部 7 个服务（Linux/macOS 可按宿主机 UID/GID 传入）
# Build PHP image and start all 7 services (Windows PowerShell can run `docker compose up -d --build` directly)
WWW_UID=$(id -u) WWW_GID=$(id -g) docker compose up -d --build

# 3. 安装后端依赖、生成应用密钥并执行迁移与初始数据填充
# Install backend dependencies, generate APP_KEY, migrate & seed
docker compose exec php-fpm composer install
docker compose exec php-fpm php artisan key:generate
docker compose exec php-fpm php artisan migrate --seed
```

访问入口 / Access URLs:
- **统一网关 / Unified Gateway (Nginx)**: `http://localhost:8080`
- **前端开发服务 / Vite Dev Server**: `http://localhost:5173`
- **健康检查接口 / Health Check**: `GET http://localhost:8080/api/v1/health`

---

## 3. 本地校验命令 / Local Verification Commands

### Backend (`backend/`)

```bash
# 代码规范检查 / Code style check (Laravel Pint)
./vendor/bin/pint --test

# 迁移回滚重放 + 双次 Seeder 幂等性校验
# Migration rollback, re-migrate & double-seeding idempotency check
php artisan migrate --force
php artisan migrate:rollback --force
php artisan migrate --force
php artisan db:seed --force
php artisan db:seed --force

# 运行测试套件 / Run PHPUnit tests
php artisan test
```

### Frontend (`frontend/`)

```bash
# 依赖安装 / Install dependencies
npm ci

# TypeScript 类型检查 / Type check
npm run type-check

# 生产构建 / Production build
npm run build
```

---

## 4. `GET /api/v1/health` 响应契约 / Health Check Contract

请求示例 / Request:
- `GET /api/v1/health`
- Optional Header: `Accept-Language: zh-CN | en-US`

统一响应信封 / Unified Envelope (`HTTP 200` when healthy, `HTTP 503` when degraded):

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
    "timestamp": "2026-12-06T14:30:00+00:00"
  }
}
```

---

## 5. Git 分支与提交规范 / Git Workflow & Conventional Commits

- **分支规范 / Branching**:
  - `main`: 稳定基线分支（受 CI 保护，仅通过 PR / 验收后合并）。
  - `feat/<phase-or-scope>`: 阶段或特性开发分支（例如 `feat/phase-0-foundation`、`feat/phase-1-rbac`、`feat/phase-2-walmart-ads`）。
  - `fix/<scope>`: 缺陷修复分支。
- **提交规范 / Conventional Commits**:
  - 格式：`<type>(<scope>): <subject>`（如 `feat(infra): add 7-service docker compose stack`、`fix(ads): handle walmart rate limit retry`、`docs(readme): update health contract`）。
  - 常用 `type`：`feat`、`fix`、`chore`、`ci`、`docs`、`refactor`、`test`。
- **行尾规范 / Line Endings**:
  - 仓库通过 `.gitattributes` 强制所有源码、配置文件、Dockerfile、Shell 脚本与 Markdown 使用 `LF`（`\n`）换行。
