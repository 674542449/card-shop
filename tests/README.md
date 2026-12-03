# 自动化测试与回归验收

适用正式版本：**v1.0.21**，核对日期：**2026-12-03**。

最新双架构验收流水线：[Validate and build release #47016248198](https://github.com/674542449/card-shop/actions/runs/47016248198)（`linux/amd64` + `linux/arm64` 全部通过，运行环境 **PHP 8.5.13** / Debian 13 Trixie）：
- 应用多架构索引：`ghcr.io/674542449/card-shop:v1.0.21`（`sha256:a35ca05c07ad0156cd71663200290af257d776a449ee26ea04fed8e64e49a255`）
- Nginx 多架构索引：`ghcr.io/674542449/card-shop-nginx:v1.0.21`（`sha256:a959f4f4c21b4c30f121d03d623051369ca35f6b66a37674e264d88dccfbbbc3`）

## 验证覆盖范围

每次提交与正式标签发布均在 GitHub Actions 原生 **AMD64 (`ubuntu-24.04`)** 与 **ARM64 (`ubuntu-24.04-arm`)** 双平台独立执行全量验证，任一平台未通过均阻断镜像发布：

| 验证维度 | 覆盖规模与内容 |
| --- | --- |
| PHP 特性与安全回归（PHPUnit） | **617 个测试（7791 条断言）**（含支付防白嫖与全栈边界红队回归 `PaymentAntiFreebieAndFullAuditTest`：过期订单 3 小时宽限与实时价格/在售复核、过期订单优惠券面额/适用范围变更二次严校、优惠券防物理删除与启用/有效期重占严校、已收款待核对订单锁库保护、部分退款净保留实付换卡上限、主动对账拒绝布尔金额与外币、PHP 8.5 大页码溢出防护、东八区时间归一、蜜罐白名单保留历史手动封禁、API 令牌 `/0` 网段拦截与 `::ffff:` 映射、SMTP SSRF 拦截、`shop:restore --verify-only` 密钥环预检；以及 `ComprehensiveBugFixRegressionTest`、四套独立模板视图、生产首次空库预置目录 `ProductionDemoSeedTest`、真实 PostgreSQL 备份与单事务恢复集成测试、后台 Web 一键还原队列与多目标云端异地备份） |
| 管理后台前端回归（Node + JSDOM） | **46 个测试**（覆盖单管理员导航、东八区时间序列化与取消请求识别、网关密钥掩码回填与跨 Tab 校验、对账告警确认裁剪与只读备份权限隐藏写按钮、全站「全部卡密」一键批量运维与商品列表批量管理卡密、SMTP 邮件投递服务启停开关、商品批量改介绍与批量调价实时预览、异步防串单、系统设置显式手动保存与禁自动填充、多目标云端备份勾选与实时连接测试、运维备份页本地一键还原/上传包弹窗/云端拉取与密码二次确认禁自动填充、蜜罐白名单一键添加、安全开关、Telegram 播报连通性测试、卡密与任务操作） |
| 商城前台与多架构索引脚本（Node） | **21 个测试**（覆盖支付倒计时归零在途轮询截止复核、`data-guard` 提交与 `bfcache` 恢复保留按钮内嵌 SVG 图标、原生 `<dialog>` 客服二维码放大弹窗的 Invoker Commands 与 `closedby="any"` 渐进增强回退、支付状态签名轮询 `data-poll-url`、跨设备已支付终态停倒计时与隐藏支付按钮、Firefox 不支持 `-webkit-text-security` 密码遮蔽降级、`403` 停止轮询恢复、双架构镜像索引摘要与平台校验） |
| 容器启动、恢复与守护脚本（Bash） | **7 类 Composer 启动指纹场景** + **3 项统一 `worker` 多子进程守护/故障自愈/优雅停机验证** + **5 项 `scripts/restore.sh` 一行命令换机恢复回归** + 全部 Shell 脚本语法检查 + 静态资源构建标记一致性校验 |
| 依赖安全审计 | `composer audit --locked` 零漏洞（Symfony 核心组件 `v7.4.24`）；`npm audit` 生产依赖零高危/严重漏洞（已升级 `react-router` / `react-router-dom` 至 `7.18.7`）、全量依赖零严重漏洞 |
| 生产容器首次安装与重启验收 | 多阶段构建 `app` 与 `nginx` 镜像，拉起全部 **5 个生产服务**（`app`、`worker`、`nginx`、`postgres`、`redis`，由 `ci-production-smoke.sh` 验收），核验 64 位运行时、无构建期固化 `admin-path`、随机高强度后台路径（`/admin` 返回 404）、`/storage/uploads/` 上传图片 Nginx 200 访问、统一 `worker` 内 5 路后台子进程健康与心跳、数据库迁移、外部 keyring、HTTP 响应头及容器重启不变量 |

### 核心安全与业务测试矩阵

- **统一下单与防刷风控**（`AntiAbuseHardeningTest`、`CheckoutAndPaymentHardeningTest`、`BuyerAdversarialFlowTest`）：验证网页会话绑定签名 `checkout_key`、快捷抽屉与 bfcache `/order/intent` 自动刷新、`Sec-Fetch-Site: cross-site` 拦截、隐藏蜜罐字段、单 IP（含 IPv6 `/64` 聚合）与单邮箱待付单上限、单商品 80% 未付锁库熔断、Turnstile 二次验证，以及 API `Idempotency-Key` 并发争用保护。
- **搜索引擎收录与页面体验**（`SearchEngineCrawlTest`、`ThemeViewsTest`）：验证四套模板 TDK、Canonical 规范化分页、Google 图片 Sitemap、Schema.org JSON-LD（`Product` / `AggregateOffer` / `ItemList` / `Article` / `BreadcrumbList`）、FCrDNS 搜索引擎爬虫扫描陷阱豁免、独立 `404` `noindex` 页及敏感页 `X-Robots-Tag`。
- **支付验签、发货与退款边界**（`CardTheftPaymentSecurityTest`、`CardSecretAccessSecurityTest`）：验证易支付与两种 USDT 网关（传统 EPUSDT MD5、BEpusdt）签名核验、最低实付 `¥0.01`、不足额/错币种拦截、迟到与重复收款对账、退款预占防重发卡、售后换卡退役隔离及 30 分钟查单会话绑定。
- **外部密钥加密与完整备份恢复**（`RuntimeArchitectureTest`、`AdminSecretBoundarySecurityTest`）：验证 AES-256-GCM 外部 keyring 加解密、HMAC 卡密查重、Redis 敏感配置密文缓存、Phar 完整备份校验，以及 PostgreSQL `pg_dump` / `pg_restore` 排他锁与失败回滚。
- **纵深安全边界**（`DefenseInDepthSecurityTest`、`SensitiveResponseSecurityTest`）：验证商品/分类/文章图片写入协议白名单、全站 `ILIKE` 通配符字面转义、HTTPS `HSTS` 与 `Permissions-Policy` 响应头，以及出站支付网关防云元数据/内网 SSRF 与 DNS Rebinding 锁定。

## 本地复现命令

在已配置 PHP 8.5、Node.js 24、PostgreSQL 17、Redis 7 及隔离测试环境（`cardshop_testing` 数据库、Redis 10/11 与测试 keyring）的开发机执行：

```bash
php scripts/validate-admin-assets.php
php vendor/bin/phpunit
npm test --prefix admin-frontend
node --test tests/js/*.test.cjs
bash tests/shell/composer-install.test.sh
bash tests/shell/restore-script.test.sh
composer audit --locked
npm audit --prefix admin-frontend --omit=dev --audit-level=high
```

启用真实 PostgreSQL 恢复集成测试时设置环境变量 `SHOP_RUN_RESTORE_INTEGRATION=1`（需本地安装 PostgreSQL 17 客户端工具 `pg_dump` / `psql` 并具备测试库建库权限）。完整容器化验收流程见 [.github/workflows/ci.yml](../.github/workflows/ci.yml) 与 [scripts/ci-production-smoke.sh](../scripts/ci-production-smoke.sh)。

> 自动化回归仅代表已覆盖场景的验证结果；正式上线前仍须在目标服务器完成真实 HTTPS 域名、Cloudflare 代理、支付网关小额实付、SMTP 邮件及 Telegram 投递验收，详见 [DEPLOY.md](../DEPLOY.md)。
