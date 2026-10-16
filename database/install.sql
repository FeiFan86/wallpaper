-- ============================================================
-- Wallpaper.Fan 数据库安装脚本（全新安装用）
-- 仅包含表结构 + 最小化种子数据，不含任何真实数据
--
-- 导入方式（任选其一）：
--   mysql -u root -p wallpaper_fan < install.sql
--   或在 phpMyAdmin / 宝塔面板 中导入本文件
--
-- 导入完成后，使用默认管理员登录：admin / admin123
-- 【安全警告】登录后请立即在 后台 → 管理员 中修改默认密码！
-- 详细步骤参考 DEPLOY.md。
-- ============================================================

SET NAMES utf8mb4;
SET TIME_ZONE = '+00:00';
SET FOREIGN_KEY_CHECKS = 0;

-- ------------------------------------------------------------
-- 表结构：admin_logs 管理员操作日志
-- ------------------------------------------------------------
DROP TABLE IF EXISTS `admin_logs`;
CREATE TABLE `admin_logs` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `admin_id` int(10) unsigned NOT NULL DEFAULT '0',
  `admin_name` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `module` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `action` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `target_id` int(10) unsigned NOT NULL DEFAULT '0',
  `target_info` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `old_data` text COLLATE utf8mb4_unicode_ci,
  `new_data` text COLLATE utf8mb4_unicode_ci,
  `ip` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `user_agent` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_admin` (`admin_id`),
  KEY `idx_module_action` (`module`,`action`),
  KEY `idx_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- 表结构：admins 管理员账号
-- ------------------------------------------------------------
DROP TABLE IF EXISTS `admins`;
CREATE TABLE `admins` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `username` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `password_hash` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `display_name` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `avatar_path` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `role` enum('super_admin','admin','editor') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'admin',
  `status` tinyint(4) NOT NULL DEFAULT '1',
  `last_login_ip` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `last_login_at` datetime DEFAULT NULL,
  `fail_count` int(10) unsigned NOT NULL DEFAULT '0',
  `lock_until` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_username` (`username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- 表结构：ads 广告位
-- ------------------------------------------------------------
DROP TABLE IF EXISTS `ads`;
CREATE TABLE `ads` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `title` varchar(100) NOT NULL,
  `position` varchar(40) NOT NULL,
  `ad_type` enum('image','html','text') NOT NULL DEFAULT 'image',
  `image_url` varchar(500) NOT NULL DEFAULT '',
  `link_url` varchar(500) NOT NULL DEFAULT '',
  `link_target` enum('_blank','_self') NOT NULL DEFAULT '_blank',
  `html_content` text,
  `text_content` varchar(255) NOT NULL DEFAULT '',
  `list_position` int(10) unsigned NOT NULL DEFAULT '0',
  `enabled` tinyint(1) NOT NULL DEFAULT '1',
  `impressions` int(10) unsigned NOT NULL DEFAULT '0',
  `clicks` int(10) unsigned NOT NULL DEFAULT '0',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_position_enabled` (`position`,`enabled`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ------------------------------------------------------------
-- 表结构：api_schedules API 自动抓取定时任务
-- ------------------------------------------------------------
DROP TABLE IF EXISTS `api_schedules`;
CREATE TABLE `api_schedules` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(128) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '任务显示名',
  `source_key` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '导入器 key：upx8/imgapi/bing/xxapi',
  `params_json` mediumtext COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '抓取参数字典 JSON',
  `target_cat_id` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '目标分类 ID，0=自动',
  `storage_type` enum('local','r2') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'local',
  `interval_key` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'every6h' COMMENT '周期 key',
  `interval_extra` int(10) unsigned NOT NULL DEFAULT '0' COMMENT '自定义小时数 1-72',
  `next_run_at` datetime DEFAULT NULL,
  `last_run_at` datetime DEFAULT NULL,
  `last_finished_at` datetime DEFAULT NULL,
  `last_status` enum('idle','success','partial','fail') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'idle',
  `last_batch_no` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `last_summary` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `run_count` int(10) unsigned NOT NULL DEFAULT '0',
  `enabled` tinyint(4) NOT NULL DEFAULT '1',
  `operator_id` int(10) unsigned NOT NULL DEFAULT '0',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_enabled_next` (`enabled`,`next_run_at`),
  KEY `idx_source` (`source_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='API 自动抓取定时任务';

-- ------------------------------------------------------------
-- 表结构：api_sources API 图源
-- ------------------------------------------------------------
DROP TABLE IF EXISTS `api_sources`;
CREATE TABLE `api_sources` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `slug` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `type` enum('wallhaven','unsplash','pexels','custom') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'custom',
  `base_url` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `api_key` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `app_secret` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `default_category` int(10) unsigned NOT NULL DEFAULT '0',
  `default_storage` enum('local','r2') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'local',
  `auto_import` tinyint(4) NOT NULL DEFAULT '0',
  `import_interval` int(10) unsigned NOT NULL DEFAULT '3600',
  `per_page_limit` int(10) unsigned NOT NULL DEFAULT '20',
  `extra_config` text COLLATE utf8mb4_unicode_ci,
  `status` tinyint(4) NOT NULL DEFAULT '0',
  `last_sync_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_slug` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- 表结构：categories 分类
-- ------------------------------------------------------------
DROP TABLE IF EXISTS `categories`;
CREATE TABLE `categories` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `slug` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `description` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `cover_path` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `cover_storage` enum('local','r2') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'local',
  `icon_path` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '分类小图标路径',
  `icon_storage` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'local' COMMENT '小图标存储类型',
  `sort` int(11) NOT NULL DEFAULT '50',
  `wallpaper_count` int(10) unsigned NOT NULL DEFAULT '0',
  `status` tinyint(4) NOT NULL DEFAULT '1',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_slug` (`slug`),
  KEY `idx_sort_status` (`status`,`sort`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- 表结构：download_logs 下载日志
-- ------------------------------------------------------------
DROP TABLE IF EXISTS `download_logs`;
CREATE TABLE `download_logs` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `wallpaper_id` int(10) unsigned NOT NULL DEFAULT '0',
  `storage_type` enum('local','r2') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'local',
  `file_path` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `file_size` int(10) unsigned NOT NULL DEFAULT '0',
  `ip` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `user_agent` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `referer` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `status` tinyint(4) NOT NULL DEFAULT '1',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_wall` (`wallpaper_id`),
  KEY `idx_ip` (`ip`(16)),
  KEY `idx_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- 表结构：import_logs 导入日志
-- ------------------------------------------------------------
DROP TABLE IF EXISTS `import_logs`;
CREATE TABLE `import_logs` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `source_id` int(10) unsigned NOT NULL DEFAULT '0',
  `source_name` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `batch_no` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `trigger_type` enum('manual','cron','upload') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'manual',
  `storage_type` enum('local','r2') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'local',
  `total_items` int(10) unsigned NOT NULL DEFAULT '0',
  `success_count` int(10) unsigned NOT NULL DEFAULT '0',
  `skip_count` int(10) unsigned NOT NULL DEFAULT '0',
  `fail_count` int(10) unsigned NOT NULL DEFAULT '0',
  `error_msg` text COLLATE utf8mb4_unicode_ci,
  `operator_id` int(10) unsigned NOT NULL DEFAULT '0',
  `started_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `finished_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_source` (`source_id`),
  KEY `idx_batch` (`batch_no`),
  KEY `idx_started` (`started_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- 表结构：ip_blacklist IP 黑名单
-- ------------------------------------------------------------
DROP TABLE IF EXISTS `ip_blacklist`;
CREATE TABLE `ip_blacklist` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `ip` varchar(45) NOT NULL,
  `type` enum('temp','manual') NOT NULL DEFAULT 'temp',
  `reason` varchar(255) NOT NULL DEFAULT '',
  `expires_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_ip_type` (`ip`,`type`),
  KEY `idx_expires` (`expires_at`),
  KEY `idx_type` (`type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ------------------------------------------------------------
-- 表结构：ip_rate_limits IP 频率限制
-- ------------------------------------------------------------
DROP TABLE IF EXISTS `ip_rate_limits`;
CREATE TABLE `ip_rate_limits` (
  `ip` varchar(45) NOT NULL,
  `action` varchar(32) NOT NULL,
  `bucket_min` varchar(16) NOT NULL,
  `bucket_hour` varchar(13) NOT NULL,
  `count` int(10) unsigned NOT NULL DEFAULT '0',
  `blocked` tinyint(4) NOT NULL DEFAULT '0',
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`ip`,`action`,`bucket_min`),
  KEY `idx_hour` (`action`,`bucket_hour`),
  KEY `idx_updated` (`updated_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ------------------------------------------------------------
-- 表结构：settings 站点设置（键值对）
-- ------------------------------------------------------------
DROP TABLE IF EXISTS `settings`;
CREATE TABLE `settings` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `key` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `value` text COLLATE utf8mb4_unicode_ci,
  `encrypted` tinyint(1) NOT NULL DEFAULT '0' COMMENT '是否加密存储：0=明文，1=libsodium 加密',
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_key` (`key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- 表结构：tags 标签
-- ------------------------------------------------------------
DROP TABLE IF EXISTS `tags`;
CREATE TABLE `tags` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `slug` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `wallpaper_count` int(10) unsigned NOT NULL DEFAULT '0',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_slug` (`slug`),
  UNIQUE KEY `uk_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- 表结构：wallpapers 壁纸
-- ------------------------------------------------------------
DROP TABLE IF EXISTS `wallpapers`;
CREATE TABLE `wallpapers` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `category_id` int(10) unsigned NOT NULL,
  `title` varchar(128) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `slug` varchar(160) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `description` text COLLATE utf8mb4_unicode_ci,
  `tags_cache` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `storage_type` enum('local','r2') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'local',
  `file_path` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `thumb_path` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `file_format` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'jpg',
  `width` int(10) unsigned NOT NULL DEFAULT '0',
  `height` int(10) unsigned NOT NULL DEFAULT '0',
  `resolution` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `file_size` int(10) unsigned NOT NULL DEFAULT '0',
  `md5_hash` char(32) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `source` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `source_id` varchar(128) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `import_batch` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `download_count` int(10) unsigned NOT NULL DEFAULT '0',
  `view_count` int(10) unsigned NOT NULL DEFAULT '0',
  `like_count` int(10) unsigned NOT NULL DEFAULT '0',
  `sort` int(11) NOT NULL DEFAULT '0',
  `is_hot` tinyint(4) NOT NULL DEFAULT '0',
  `is_featured` tinyint(4) NOT NULL DEFAULT '0',
  `status` enum('published','draft','pending','trash') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'published',
  `created_by` int(10) unsigned NOT NULL DEFAULT '0',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_slug` (`slug`),
  UNIQUE KEY `uk_md5` (`md5_hash`),
  KEY `idx_category_status` (`category_id`,`status`,`sort`),
  KEY `idx_status_created` (`status`,`created_at`),
  KEY `idx_hot` (`status`,`is_hot`,`download_count`),
  KEY `idx_featured` (`status`,`is_featured`,`sort`),
  KEY `idx_format` (`file_format`),
  KEY `idx_source` (`source`(64),`source_id`(64)),
  KEY `idx_import_batch` (`import_batch`),
  CONSTRAINT `fk_wall_category` FOREIGN KEY (`category_id`) REFERENCES `categories` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------
-- 表结构：wallpaper_tags 壁纸-标签 关联
-- （依赖 wallpapers 与 tags，必须在其后创建）
-- ------------------------------------------------------------
DROP TABLE IF EXISTS `wallpaper_tags`;
CREATE TABLE `wallpaper_tags` (
  `wallpaper_id` int(10) unsigned NOT NULL,
  `tag_id` int(10) unsigned NOT NULL,
  PRIMARY KEY (`wallpaper_id`,`tag_id`),
  KEY `idx_tag` (`tag_id`),
  CONSTRAINT `fk_wt_tag` FOREIGN KEY (`tag_id`) REFERENCES `tags` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_wt_wall` FOREIGN KEY (`wallpaper_id`) REFERENCES `wallpapers` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;

-- ============================================================
-- 种子数据
-- ============================================================

-- 默认管理员：用户名 admin，密码 admin123（bcrypt 哈希，与 PHP password_verify 兼容）
-- 【安全警告】首次登录后请立即修改密码！后台 → 管理员 → 编辑
INSERT INTO `admins` (`username`,`password_hash`,`display_name`,`role`,`status`) VALUES
('admin','$2y$10$abcdefghijklmnopqrstuuEZ4tpXm4W5SeJkDbuNdfJ.CF0.Wc2V2','Administrator','super_admin',1);

-- 默认分类（可登录后台自行增删改）
INSERT INTO `categories` (`id`,`name`,`slug`,`description`,`sort`,`status`) VALUES
(1,'风景','nature','自然风光、山水意境',100,1),
(2,'动漫','anime','二次元插画与场景',95,1),
(3,'游戏','game','游戏壁纸精选',90,1),
(4,'动物','animal','动物世界壁纸',85,1),
(5,'城市','city','城市建筑与街景',80,1),
(6,'抽象','abstract','流体、几何、艺术纹理',75,1),
(7,'宇宙','space','星空、宇宙与天体',70,1),
(8,'汽车','car','跑车、复古、机械美学',65,1),
(9,'运动','sport','体育运动壁纸',55,1),
(10,'必应','bing','必应每日精选壁纸',50,1),
(11,'精选','selected','精选壁纸合集',45,1);

-- 默认站点设置（均可在后台「系统设置」中修改）
INSERT INTO `settings` (`key`,`value`,`encrypted`) VALUES
('site_name','Wallpaper.Fan',0),
('site_slogan','高清壁纸，每日更新',0),
('default_per_page','24',0),
('default_storage','local',0),
('log_per_page','20',0),
('seo_title','Wallpaper.Fan - 高清壁纸，每日更新',0),
('seo_description','Wallpaper.Fan 提供海量高清壁纸，支持 4K 分辨率免费下载。',0),
('seo_keywords','高清壁纸,4K壁纸,风景壁纸,动漫壁纸,电脑壁纸,手机壁纸',0),
('security_enabled','1',0),
('security_referer_check','1',0),
('security_referer_allow_empty','1',0),
('security_download_rate_per_min','10',0),
('security_download_rate_per_hour','200',0),
('security_file_rate_per_min','500',0),
('security_auto_ban_minutes','15',0),
('security_log_retention_days','30',0),
('security_trusted_proxies','',0);
