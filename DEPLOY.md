# Wallpaper.Fan 部署文档

从零开始把 Wallpaper.Fan 部署到你的服务器。支持 **宝塔面板** 与 **手动 LNMP** 两种方式。

## 一、环境要求

| 组件 | 要求 | 说明 |
| --- | --- | --- |
| PHP | >= 8.0 | 必需扩展：`pdo_mysql`、`curl`、`gd`、`mbstring`、`sodium`（宝塔默认多数已装，sodium 需在 PHP 安装扩展中勾选） |
| MySQL | >= 5.7（推荐 8.0） | 字符集 `utf8mb4` |
| Composer | 最新稳定版 | 安装 AWS SDK（仅使用 R2 存储时必需） |
| Web 服务器 | Nginx 或 Apache | 需配置伪静态，规则见仓库根目录 |
| HTTPS | 推荐 | 强烈建议用 Cloudflare / Let's Encrypt 开启 |

> 本地开发可用 `php -S localhost:8000` 快速起服务（`SITE_URLS` 已内置 localhost 支持）。

## 二、获取代码

```bash
git clone https://github.com/你的用户名/wallpaper.git /www/wwwroot/wallpaper
cd /www/wwwroot/wallpaper
composer install --no-dev
```

> `vendor/` 目录不入库，`composer install` 必须执行一次。只用本地存储、不用 R2 时可跳过（代码对 vendor 缺失做了兼容）。

## 三、创建数据库

```bash
mysql -u root -p -e "CREATE DATABASE wallpaper_fan DEFAULT CHARSET utf8mb4 COLLATE utf8mb4_unicode_ci"
mysql -u root -p -e "CREATE USER 'wallpaper_fan'@'localhost' IDENTIFIED BY '你的强密码'"
mysql -u root -p -e "GRANT ALL PRIVILEGES ON wallpaper_fan.* TO 'wallpaper_fan'@'localhost'; FLUSH PRIVILEGES"
mysql -u root -p wallpaper_fan < database/install.sql
```

或在 phpMyAdmin / 宝塔「数据库」中创建后导入 `database/install.sql`。

`install.sql` 只包含表结构与最小种子数据（默认分类、默认设置），不含任何真实数据与账号。

## 四、站点配置

```bash
cp config/config.example.php config/config.php
```

编辑 `config/config.php`，至少修改：

| 常量 | 说明 |
| --- | --- |
| `SITE_URLS` | 换成你的正式域名，如 `'https://example.com'` 放在第一位 |
| `DB_NAME` / `DB_USER` / `DB_PASS` | 第三步创建的数据库信息 |
| `ADMIN_GATE_KEY` | 【强烈建议】填一个随机密钥（如 `m7k9x2ab`），开启后台隐藏入口 |

> `config/config.php` 已在 `.gitignore` 中，真实凭据不会被提交。

## 五、登录后台并修改默认密码

install.sql 已内置默认管理员：

| 项目 | 值 |
| --- | --- |
| 用户名 | `admin` |
| 初始密码 | `admin123` |

浏览器访问 `https://你的域名/admin/` 登录。

**【安全警告】登录后第一件事：进入「后台 → 管理员 → 编辑」，立即把默认密码 `admin123` 改为强密码（至少 8 位，含字母和数字）。** 默认密码已随开源代码公开，不改等于门户大开。

- 若配置了 `ADMIN_GATE_KEY`，访问后台需带 `?k=你的密钥`
- 忘记密码时，可用 install.sql 中的初始哈希重置，见「常见问题」

## 六、配置伪静态（必需）

站点前台使用 `/category/anime`、`/detail/123` 这类路径风格 URL，必须配置重写规则。

### Nginx（宝塔：网站设置 → 伪静态，粘贴以下内容）

直接粘贴仓库根目录 `nginx.htaccess` 的全部内容即可，核心规则：

```nginx
if ($uri ~* ^/uploads/) { return 403; }
if ($uri ~* /(vendor|config|database|\.git|\.env)/) { return 404; }
if ($uri ~* \.(htaccess|htpasswd|ini|log|sql|md|phar|example)$) { return 404; }

rewrite ^/category/([a-zA-Z0-9\-_]+)/?$ /category.php?slug=$1 last;
rewrite ^/detail/([0-9]+)/?$            /detail.php?id=$1    last;
rewrite ^/download/([0-9]+)/?$          /download.php?id=$1  last;
if (-f $request_filename.php) { rewrite ^(.*)$ $1.php last; }
try_files $uri $uri/ =404;
```

### Apache

仓库根目录的 `.htaccess` 已含全部规则（需启用 `mod_rewrite` 与 `AllowOverride All`），无需额外操作。

## 七、目录权限

```bash
chown -R www:www /www/wwwroot/wallpaper
chmod -R 755 /www/wwwroot/wallpaper
chmod -R 755 uploads/     # PHP 进程需要写入 uploads/
```

> 宝塔用户在「网站设置 → 网站目录」中取消「防跨站攻击」或按需调整 `open_basedir`（需包含站点根目录与 `/tmp/`）。

## 八、后台初始设置

登录 `https://你的域名/admin/`，依次完成：

1. **系统设置**：站点名称、SEO 标题 / 描述 / 关键词、每页数量
2. **分类管理**：按需增删（默认已内置 风景 / 动漫 / 游戏 等 11 个分类）
3. **API 图源 / 定时任务**（可选）：添加图源任务，到期后由页面心跳自动触发采集，无需 crontab
   - 手动触发方式：访问任意前台页面即可；低流量站点可自行用宝塔计划任务请求 `https://你的域名/cron_tick.php`
4. **安全中心**：检查 IP 黑名单、频率限制、下载限速参数

## 九、接入 Cloudflare R2（可选）

1. Cloudflare Dashboard → R2 → 创建 Bucket
2. 「Manage R2 API Tokens」创建 Token（权限：Object Read & Write），记下 Access Key / Secret Key / Account ID
3. 后台 → 系统设置 → ☁ Cloudflare R2 配置：填入凭据与公开访问域名（R2 绑定自定义域），保存
4. Secret Key 会用 libsodium 加密后入库（`APP_KEY` 自动生成于 `config/app_key.generated.php`）
   - **务必备份该文件**：丢失后已加密的 Secret Key 将无法解密，需重新填写
5. 之后上传 / 导入壁纸时即可按条选择「本地」或「R2」存储

## 十、安全加固清单

- [ ] **已修改默认管理员密码 `admin123`**（最重要）
- [ ] `ADMIN_GATE_KEY` 已设置（后台隐藏入口）
- [ ] 已启用 HTTPS
- [ ] `DEBUG` 保持 `false`（生产环境默认已关闭）
- [ ] 服务器层已拦截 `config/`、`database/`、`vendor/` 目录（伪静态规则已内置）
- [ ] 备份 `config/app_key.generated.php`
- [ ] 定期在后台「安全中心」查看登录与黑名单记录

## 十一、常见问题

**Q：导入 install.sql 报 `#1215 - Cannot add foreign key constraint`？**
数据库中残留了上次失败导入的旧表（引擎/字符集与新表不一致所致）。请先清空数据库再导入：phpMyAdmin 中全选所有表删除，或执行：

```sql
SET FOREIGN_KEY_CHECKS = 0;
DROP TABLE IF EXISTS wallpaper_tags, wallpapers, tags, categories, api_schedules,
  api_sources, admin_logs, admins, ads, download_logs, import_logs,
  ip_blacklist, ip_rate_limits, settings;
SET FOREIGN_KEY_CHECKS = 1;
```

**Q：忘记管理员密码？**
在 phpMyAdmin 中执行以下 SQL，将密码重置为 `admin123`（重置后登录并立即修改）：

```sql
UPDATE admins SET password_hash = '$2y$10$abcdefghijklmnopqrstuuEZ4tpXm4W5SeJkDbuNdfJ.CF0.Wc2V2',
  fail_count = 0, lock_until = NULL WHERE username = 'admin';
```

**Q：访问 `/category/xxx` 返回 404？**
未配置伪静态，见第六步。

**Q：图片不显示？**
检查 `uploads/` 写入权限；确认伪静态未把 `file.php` 拦截；本地存储时图片地址跟随当前访问域名（`SITE_URLS` 需包含当前域名）。

**Q：后台登录提示"登录失败次数过多"？**
连续失败 5 次会锁定 15 分钟，等待解锁或直接清空 `admins` 表的 `fail_count` / `lock_until` 字段。

**Q：定时采集任务不执行？**
该功能依赖页面访问触发心跳（`cron_tick.php`，5 分钟节流）。低流量站点请用宝塔计划任务每 5 分钟请求一次 `https://你的域名/cron_tick.php`。

**Q：想换数据库密码 / 迁移服务器？**
修改 `config/config.php` 即可；迁移时记得连同 `config/app_key.generated.php` 一起带走，否则 R2 Secret Key 需重新填写。

**Q：composer install 报错？**
PHP 命令行需与站点使用相同主版本，并安装 `curl`、`mbstring` 等扩展。仅用本地存储时可跳过 composer。
