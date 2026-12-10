-- =====================================================================
--  VIDZORA AI STUDIO — complete MySQL / MariaDB database
--  SKY TANZANIA TECHNOLOGY
--
--  How to use (cPanel):
--    1. MySQL Databases → create a database and a user, give the user ALL PRIVILEGES.
--    2. phpMyAdmin → select the database → Import → choose this file → Go.
--    3. Put the same database name, user and password in backend/api.php (DB_NAME, DB_USER, DB_PASS).
--
--  Safe to import more than once: tables use CREATE TABLE IF NOT EXISTS and
--  the starting data uses INSERT IGNORE, so nothing you changed is overwritten.
--  (api.php can also create all of this by itself on its first request.)
--
--  Requires MySQL 5.7+ or MariaDB 10.3+, utf8mb4.
-- =====================================================================

SET NAMES utf8mb4;
SET time_zone = '+00:00';
SET FOREIGN_KEY_CHECKS = 0;

-- ---------------------------------------------------------------------
--  TABLES
--  settings   app settings edited in Admin → Settings (key/value)
--  users      app accounts, credit balance, PRO expiry
--  sessions   login tokens (stored hashed)
--  ledger     every credit change (sign-up bonus, purchase, video, refund…)
--  models     AI video models offered in the app (fal.ai endpoints + price)
--  jobs       every video generation request and its result
--  products   Google Play credit packs, PRO subscription, web (TZS) packs
--  purchases  verified Google Play orders (prevents re-use of a purchase)
--  subs       PRO subscription tokens and expiry
--  ad_rewards rewarded-ad credits confirmed by AdMob
--  mm_orders  mobile money (SonicPesa) top-up orders from the website
--  reports    user reports of generated videos (Google Play AI-content policy)
--  attempts   rate-limit counters (login, sign-up, generate…)
--  admins, admin_log   admin panel staff and activity (see below)
-- ---------------------------------------------------------------------


CREATE TABLE IF NOT EXISTS `ad_rewards` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `transaction_id` varchar(120) NOT NULL,
  `credits` int(11) NOT NULL,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `transaction_id` (`transaction_id`),
  KEY `user_id` (`user_id`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `attempts` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `k` varchar(120) NOT NULL,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `k` (`k`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `jobs` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `uid` varchar(24) NOT NULL,
  `user_id` int(11) NOT NULL,
  `model_code` varchar(48) NOT NULL,
  `mode` varchar(8) NOT NULL,
  `prompt` text NOT NULL,
  `final_prompt` text NOT NULL,
  `negative` varchar(500) NOT NULL DEFAULT '',
  `style` varchar(32) NOT NULL DEFAULT '',
  `image_file` varchar(190) NOT NULL DEFAULT '',
  `aspect` varchar(8) NOT NULL DEFAULT '',
  `duration` varchar(4) NOT NULL DEFAULT '5',
  `cost` int(11) NOT NULL DEFAULT 0,
  `status` enum('queued','processing','completed','failed') NOT NULL DEFAULT 'queued',
  `fal_request_id` varchar(80) NOT NULL DEFAULT '',
  `status_url` varchar(400) NOT NULL DEFAULT '',
  `response_url` varchar(400) NOT NULL DEFAULT '',
  `video_url` varchar(600) NOT NULL DEFAULT '',
  `local_file` varchar(190) NOT NULL DEFAULT '',
  `error` varchar(500) NOT NULL DEFAULT '',
  `refunded` tinyint(4) NOT NULL DEFAULT 0,
  `hidden` tinyint(4) NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  `checked_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uid` (`uid`),
  KEY `user_id` (`user_id`,`id`),
  KEY `status` (`status`),
  KEY `fal_request_id` (`fal_request_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ledger` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `delta` int(11) NOT NULL,
  `balance_after` int(11) NOT NULL,
  `reason` varchar(32) NOT NULL,
  `ref` varchar(190) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `user_id` (`user_id`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `mm_orders` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `ref` varchar(40) NOT NULL,
  `gateway_order_id` varchar(120) NOT NULL DEFAULT '',
  `phone` varchar(20) NOT NULL,
  `amount` int(11) NOT NULL,
  `credits` int(11) NOT NULL,
  `status` enum('pending','paid','failed') NOT NULL DEFAULT 'pending',
  `raw` text DEFAULT NULL,
  `created_at` datetime NOT NULL,
  `paid_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `ref` (`ref`),
  KEY `gateway_order_id` (`gateway_order_id`),
  KEY `user_id` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `models` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `code` varchar(48) NOT NULL,
  `name` varchar(120) NOT NULL,
  `mode` enum('t2v','i2v') NOT NULL,
  `endpoint` varchar(190) NOT NULL,
  `input_template` text NOT NULL,
  `durations` varchar(190) NOT NULL DEFAULT '["5"]',
  `aspects` varchar(190) NOT NULL DEFAULT '[]',
  `credits_per_sec` int(11) NOT NULL DEFAULT 10,
  `pro_only` tinyint(4) NOT NULL DEFAULT 0,
  `active` tinyint(4) NOT NULL DEFAULT 1,
  `badge` varchar(32) NOT NULL DEFAULT '',
  `description` varchar(255) NOT NULL DEFAULT '',
  `sort` int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `products` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `product_id` varchar(100) NOT NULL,
  `kind` enum('consumable','subscription','web') NOT NULL,
  `credits` int(11) NOT NULL,
  `title` varchar(120) NOT NULL DEFAULT '',
  `price_tzs` int(11) NOT NULL DEFAULT 0,
  `badge` varchar(32) NOT NULL DEFAULT '',
  `active` tinyint(4) NOT NULL DEFAULT 1,
  `sort` int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `product_id` (`product_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `purchases` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `product_id` varchar(100) NOT NULL,
  `kind` varchar(16) NOT NULL,
  `uniq_key` varchar(190) NOT NULL,
  `order_id` varchar(120) NOT NULL DEFAULT '',
  `credits` int(11) NOT NULL,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_key` (`uniq_key`),
  KEY `user_id` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `reports` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `job_id` bigint(20) NOT NULL,
  `user_id` int(11) NOT NULL,
  `reason` varchar(500) NOT NULL,
  `status` enum('open','closed') NOT NULL DEFAULT 'open',
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sessions` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL,
  `token_hash` char(64) NOT NULL,
  `device` varchar(190) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL,
  `last_used` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `token_hash` (`token_hash`),
  KEY `user_id` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `settings` (
  `k` varchar(64) NOT NULL,
  `v` mediumtext DEFAULT NULL,
  PRIMARY KEY (`k`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `subs` (
  `token_hash` char(64) NOT NULL,
  `user_id` int(11) NOT NULL,
  `product_id` varchar(100) NOT NULL,
  `expiry` datetime DEFAULT NULL,
  `state` varchar(48) NOT NULL DEFAULT '',
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`token_hash`),
  KEY `user_id` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `users` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `email` varchar(190) NOT NULL,
  `name` varchar(120) NOT NULL DEFAULT '',
  `pass_hash` varchar(255) NOT NULL,
  `lang` varchar(8) NOT NULL DEFAULT 'en',
  `credits` int(11) NOT NULL DEFAULT 0,
  `pro_until` datetime DEFAULT NULL,
  `is_banned` tinyint(4) NOT NULL DEFAULT 0,
  `reset_hash` varchar(64) DEFAULT NULL,
  `reset_expires` datetime DEFAULT NULL,
  `signup_ip` varchar(45) NOT NULL DEFAULT '',
  `device_id` varchar(128) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL,
  `last_seen` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `email` (`email`),
  KEY `device_id` (`device_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
--  ADMIN PANEL (admin.php)
--  admins     staff accounts (owner / admin / support / finance)
--  admin_log  everything staff did in the panel
--  The first owner account is created on admin.php's first visit.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `admins` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `username` varchar(60) NOT NULL,
  `name` varchar(120) NOT NULL DEFAULT '',
  `pass_hash` varchar(255) NOT NULL,
  `role` enum('owner','admin','support','finance') NOT NULL DEFAULT 'support',
  `active` tinyint(4) NOT NULL DEFAULT 1,
  `last_login` datetime DEFAULT NULL,
  `last_ip` varchar(45) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `username` (`username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `admin_log` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `admin_id` int(11) NOT NULL,
  `admin_name` varchar(60) NOT NULL DEFAULT '',
  `action` varchar(60) NOT NULL,
  `detail` varchar(1000) NOT NULL DEFAULT '',
  `ip` varchar(45) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `admin_id` (`admin_id`),
  KEY `created_at` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `settings` (`k`, `v`) VALUES ('admin_schema','2');

-- ---------------------------------------------------------------------
--  STARTING DATA
--  Prices and settings below are defaults: change them in the admin panel.
--  admob_rewarded_android is Google's TEST ad unit — replace before release.
-- ---------------------------------------------------------------------

-- settings
INSERT IGNORE INTO `settings` (`k`, `v`) VALUES ('ad_daily_limit','5');
INSERT IGNORE INTO `settings` (`k`, `v`) VALUES ('ad_reward_credits','5');
INSERT IGNORE INTO `settings` (`k`, `v`) VALUES ('admob_rewarded_android','ca-app-pub-3940256099942544/5224354917');
INSERT IGNORE INTO `settings` (`k`, `v`) VALUES ('auto_translate','1');
INSERT IGNORE INTO `settings` (`k`, `v`) VALUES ('blocked_words','nude,naked,nsfw,porn,porno,sex,sexual,xxx,erotic,hentai,topless,undress,gore,beheading,child abuse,uchi,ngono');
INSERT IGNORE INTO `settings` (`k`, `v`) VALUES ('maintenance','');
INSERT IGNORE INTO `settings` (`k`, `v`) VALUES ('max_jobs_running','3');
INSERT IGNORE INTO `settings` (`k`, `v`) VALUES ('max_signups_per_device','2');
INSERT IGNORE INTO `settings` (`k`, `v`) VALUES ('min_app_version','1.0.0');
INSERT IGNORE INTO `settings` (`k`, `v`) VALUES ('schema_version','3');
INSERT IGNORE INTO `settings` (`k`, `v`) VALUES ('signup_credits','25');
INSERT IGNORE INTO `settings` (`k`, `v`) VALUES ('store_videos','0');
INSERT IGNORE INTO `settings` (`k`, `v`) VALUES ('support_whatsapp','255612710364');

-- models
INSERT IGNORE INTO `models` (`id`, `code`, `name`, `mode`, `endpoint`, `input_template`, `durations`, `aspects`, `credits_per_sec`, `pro_only`, `active`, `badge`, `description`, `sort`) VALUES (1,'kling25_t2v','Kling 2.5 Turbo','t2v','fal-ai/kling-video/v2.5-turbo/pro/text-to-video','{\"prompt\":\"{prompt}\",\"negative_prompt\":\"{negative}\",\"duration\":\"{duration}\",\"aspect_ratio\":\"{aspect}\"}','[\"5\",\"10\"]','[\"16:9\",\"9:16\",\"1:1\"]',10,0,1,'POPULAR','Cinematic motion, great all-rounder',1);
INSERT IGNORE INTO `models` (`id`, `code`, `name`, `mode`, `endpoint`, `input_template`, `durations`, `aspects`, `credits_per_sec`, `pro_only`, `active`, `badge`, `description`, `sort`) VALUES (2,'wan26_t2v','Wan 2.6','t2v','wan/v2.6/text-to-video','{\"prompt\":\"{prompt}\",\"negative_prompt\":\"{negative}\",\"duration\":\"{duration}\",\"aspect_ratio\":\"{aspect}\",\"resolution\":\"720p\"}','[\"5\",\"10\",\"15\"]','[\"16:9\",\"9:16\",\"1:1\",\"4:3\",\"3:4\"]',12,0,1,'LONG','Up to 15 s, multi-shot storytelling',2);
INSERT IGNORE INTO `models` (`id`, `code`, `name`, `mode`, `endpoint`, `input_template`, `durations`, `aspects`, `credits_per_sec`, `pro_only`, `active`, `badge`, `description`, `sort`) VALUES (3,'h3turbo_t2v','MiniMax H3 Max Turbo','t2v','minimax/h3-max-turbo/text-to-video','{\"prompt\":\"{prompt}\"}','[\"6\"]','[]',8,0,0,'FAST','Check the input schema on fal.ai, then activate',3);
INSERT IGNORE INTO `models` (`id`, `code`, `name`, `mode`, `endpoint`, `input_template`, `durations`, `aspects`, `credits_per_sec`, `pro_only`, `active`, `badge`, `description`, `sort`) VALUES (4,'kling25_i2v','Kling 2.5 Turbo','i2v','fal-ai/kling-video/v2.5-turbo/pro/image-to-video','{\"prompt\":\"{prompt}\",\"image_url\":\"{image_url}\",\"negative_prompt\":\"{negative}\",\"duration\":\"{duration}\"}','[\"5\",\"10\"]','[]',10,0,1,'POPULAR','Bring any photo to life',10);
INSERT IGNORE INTO `models` (`id`, `code`, `name`, `mode`, `endpoint`, `input_template`, `durations`, `aspects`, `credits_per_sec`, `pro_only`, `active`, `badge`, `description`, `sort`) VALUES (5,'kling3_i2v','Kling 3.0 Pro + Audio','i2v','fal-ai/kling-video/v3/pro/image-to-video','{\"prompt\":\"{prompt}\",\"start_image_url\":\"{image_url}\",\"negative_prompt\":\"{negative}\",\"duration\":\"{duration}\",\"generate_audio\":true}','[\"5\",\"10\",\"15\"]','[]',20,1,1,'PRO','Top quality with native sound',11);

-- products
INSERT IGNORE INTO `products` (`id`, `product_id`, `kind`, `credits`, `title`, `price_tzs`, `badge`, `active`, `sort`) VALUES (1,'vidzora_credits_100','consumable',100,'Starter',0,'',1,1);
INSERT IGNORE INTO `products` (`id`, `product_id`, `kind`, `credits`, `title`, `price_tzs`, `badge`, `active`, `sort`) VALUES (2,'vidzora_credits_550','consumable',550,'Creator',0,'BEST VALUE',1,2);
INSERT IGNORE INTO `products` (`id`, `product_id`, `kind`, `credits`, `title`, `price_tzs`, `badge`, `active`, `sort`) VALUES (3,'vidzora_credits_1200','consumable',1200,'Studio',0,'',1,3);
INSERT IGNORE INTO `products` (`id`, `product_id`, `kind`, `credits`, `title`, `price_tzs`, `badge`, `active`, `sort`) VALUES (4,'vidzora_credits_3000','consumable',3000,'Agency',0,'',1,4);
INSERT IGNORE INTO `products` (`id`, `product_id`, `kind`, `credits`, `title`, `price_tzs`, `badge`, `active`, `sort`) VALUES (5,'vidzora_pro_monthly','subscription',1500,'VIDZORA PRO',0,'PRO',1,5);
INSERT IGNORE INTO `products` (`id`, `product_id`, `kind`, `credits`, `title`, `price_tzs`, `badge`, `active`, `sort`) VALUES (6,'web_tzs_5000','web',200,'Kifurushi Kidogo',5000,'',1,10);
INSERT IGNORE INTO `products` (`id`, `product_id`, `kind`, `credits`, `title`, `price_tzs`, `badge`, `active`, `sort`) VALUES (7,'web_tzs_12000','web',550,'Kifurushi cha Kati',12000,'BORA',1,11);
INSERT IGNORE INTO `products` (`id`, `product_id`, `kind`, `credits`, `title`, `price_tzs`, `badge`, `active`, `sort`) VALUES (8,'web_tzs_25000','web',1200,'Kifurushi Kikubwa',25000,'',1,12);

SET FOREIGN_KEY_CHECKS = 1;
-- End of VIDZORA AI STUDIO database
