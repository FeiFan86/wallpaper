# Wallpaper.Fan

基于 **PHP 8 + MySQL** 的高清壁纸站系统，开箱即用：前台瀑布流展示 + 完整后台管理 + 多图源自动采集 + 本地/Cloudflare R2 双存储，自带一整套安全防护。

> 在线演示：[https://wallpaper.fan](https://wallpaper.fan)

## 功能特性

### 前台

- 响应式瀑布流布局，无限滚动加载
- 分类浏览、关键词搜索、热门 / 最新排序
- 壁纸详情页：预览、多分辨率下载、相关推荐、浏览 / 下载计数
- 内置中英文双语切换（i18n）
- SEO 可在后台配置（标题 / 描述 / 关键词）
- 广告位系统：首页瀑布流、列表页、详情页侧边栏、下载弹窗等 5 个位置，支持图片 / HTML / 文字，带曝光与点击统计

### 后台管理

- 仪表盘数据概览、壁纸增删改查与上传
- 分类、标签管理
- API 图源管理 + 定时采集任务调度
- 广告位管理
- 管理员与角色权限（super_admin / admin / editor）
- 操作日志、下载日志、导入日志
- 系统设置（SEO、存储、安全参数可视化配置）

### 自动采集（4 个内置图源导入器）

| 图源 | 说明 |
| --- | --- |
| Bing | 必应每日精选壁纸 |
| Upx8 | wp.upx8.com 多分类壁纸 |
| Imgapi | imgapi.cn 多分类壁纸 |
| Xxapi | v2.xxapi.cn 多子接口壁纸 |

- 支持手动导入与定时任务调度
- **零 Crontab 设计**：无需宝塔计划任务 / 系统 crontab，页面心跳自动触发 `cron_tick.php`，有人访问即自动运行到期任务
- 去重（MD5 + source_id）、导入日志、成功 / 跳过 / 失败统计

### 存储与分发

- **双存储驱动**：本地磁盘 或 Cloudflare R2（S3 兼容），可按壁纸粒度选择
- 图片统一经 `file.php` HMAC 签名代理输出：隐藏真实路径、防目录遍历
- 强缓存 + 304 协商缓存 + HTTP Range 断点续传
- 自动生成缩略图（GD）

### 安全防护

- PDO 预处理语句（防 SQL 注入）、CSRF Token、XSS 转义
- libsodium 加密存储 R2 Secret Key（APP_KEY 自动生成）
- 后台「秘密入口」：设置门禁密钥后，不带 key 访问后台一律 404
- 登录失败锁定（5 次锁 15 分钟）、会话 TTL、防会话固定
- IP 黑名单（临时 / 手动）、按动作频率限制、下载限速
- Referer 校验、可信代理配置（适配 Cloudflare）
- 敏感目录 / 文件 Nginx 与 Apache 双份拦截规则

## 环境要求

| 组件 | 要求 |
| --- | --- |
| PHP | >= 8.0，扩展：pdo_mysql、curl、gd、mbstring、sodium |
| MySQL | >= 5.7（推荐 8.0） |
| Composer | 用于安装 AWS SDK（使用 R2 时必需） |
| Web 服务器 | Nginx 或 Apache，需配置伪静态（规则已内置） |

## 快速开始

```bash
git clone https://github.com/你的用户名/wallpaper.git
cd wallpaper
composer install
cp config/config.example.php config/config.php   # 编辑填入数据库信息
mysql -u root -p -e "CREATE DATABASE wallpaper_fan DEFAULT CHARSET utf8mb4"
mysql -u root -p wallpaper_fan < database/install.sql
```

然后：

1. 配置伪静态（规则见 `nginx.htaccess` 或 `.htaccess`）
2. 用默认管理员登录 `/admin/`（账号 `admin` / 密码 `admin123`），**登录后立即修改默认密码**
3. 在「系统设置」中完成站点与存储配置

完整步骤、宝塔面板部署、Cloudflare R2 接入、安全加固清单，见 **[DEPLOY.md](DEPLOY.md)**。

## 项目结构

```
wallpaper/
├── admin/               后台页面（登录、壁纸、分类、广告、图源、定时任务、安全中心…）
├── assets/              前端样式 / 脚本 / 图标（含 i18n 中英文案）
├── config/              配置目录（config.php 本地生成，不入库；含模板 config.example.php）
├── database/            install.sql 数据库安装脚本
├── includes/            核心库
│   ├── services/        4 个图源导入器（Bing / Upx8 / Imgapi / Xxapi）
│   └── storage/         存储驱动（LocalStorage / R2Storage，接口化可扩展）
├── uploads/             本地上传目录（按年月分子目录）
└── *.php                前台入口（首页 / 分类 / 详情 / 下载 / 搜索 / 签名代理 / 心跳定时）
```

## 开源说明

- 本项目按 **MIT 协议** 开源，可自由使用、修改、二次分发
- 内置图源接口均为第三方公开接口，请遵守对应平台的使用条款
- 请自行确保站点内容符合当地法律法规

## License

[MIT](LICENSE)
