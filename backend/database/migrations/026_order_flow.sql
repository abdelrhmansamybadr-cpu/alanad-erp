-- ─── Alanad ERP — the order flow: department heads, client orders by e-mail, store → purchasing → buyers, weekly pricing ─────
-- (A) a department head chooses, per employee, which tabs of the department he works on
-- (B) client purchase orders arrive by e-mail (PDF) or upload, are read, reviewed against our prices and margin, confirmed
-- (C) the store head checks stock and sends the shortage (+ extra for stock, with a reason) to purchasing; buyers record what they
--     bought (extra above the need needs the purchasing head); profit per order list is for the head only
-- (D) the weekly pricing meeting: buyers estimate next week's price per item, the system analyses, the head decides

-- ─── (A) department heads and per-employee tabs ───────────────
CREATE TABLE IF NOT EXISTS `department_heads` (
  `company_id` BIGINT UNSIGNED NOT NULL,
  `dept_key` VARCHAR(30) NOT NULL COMMENT 'accounting, sales, procurement, inventory, production, hr, reports',
  `user_id` BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (`company_id`, `dept_key`, `user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `department_members` (
  `company_id` BIGINT UNSIGNED NOT NULL,
  `dept_key` VARCHAR(30) NOT NULL,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `allowed_tabs` JSON NULL COMMENT 'NULL = every tab the role allows; otherwise only these paths',
  `set_by` BIGINT UNSIGNED NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`company_id`, `dept_key`, `user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- secrets (mailbox password, AI key): encrypted, never returned in clear
CREATE TABLE IF NOT EXISTS `company_secrets` (
  `company_id` BIGINT UNSIGNED NOT NULL,
  `secret_key` VARCHAR(60) NOT NULL,
  `value_enc` TEXT NOT NULL,
  `updated_by` BIGINT UNSIGNED NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`company_id`, `secret_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─── (B) client orders by e-mail ──────────────────────────────
CREATE TABLE IF NOT EXISTS `intake_profiles` (
  `company_id` BIGINT UNSIGNED NOT NULL,
  `customer_id` BIGINT UNSIGNED NOT NULL,
  `sender_emails` TEXT NULL COMMENT 'addresses or @domains, one per line: an e-mail from them is this customer''s order',
  `target_margin_pct` DECIMAL(6,2) NULL,
  `default_box_kg` DECIMAL(10,3) NULL,
  `contract_ref` VARCHAR(100) NULL,
  `contract_notes` TEXT NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`company_id`, `customer_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `intake_unit_weights` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id` BIGINT UNSIGNED NOT NULL,
  `customer_id` BIGINT UNSIGNED NULL COMMENT 'NULL = for every customer',
  `item_id` BIGINT UNSIGNED NULL COMMENT 'NULL = for every item',
  `unit` VARCHAR(20) NOT NULL COMMENT 'box, bag, carton, piece, bunch, tray',
  `kg_per_unit` DECIMAL(10,3) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_iuw` (`company_id`, `customer_id`, `item_id`, `unit`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `intake_aliases` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id` BIGINT UNSIGNED NOT NULL,
  `customer_id` BIGINT UNSIGNED NULL,
  `alias` VARCHAR(255) NOT NULL COMMENT 'the name as the customer writes it',
  `item_id` BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_alias` (`company_id`, `customer_id`, `alias`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `inbound_orders` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id` BIGINT UNSIGNED NOT NULL,
  `number` VARCHAR(50) NOT NULL,
  `source` ENUM('email','upload','manual') NOT NULL,
  `customer_id` BIGINT UNSIGNED NULL,
  `email_from` VARCHAR(255) NULL,
  `email_subject` VARCHAR(500) NULL,
  `email_message_id` VARCHAR(255) NULL,
  `email_body` TEXT NULL,
  `received_at` DATETIME NULL,
  `file_name` VARCHAR(255) NULL,
  `file_data` MEDIUMBLOB NULL,
  `extraction` ENUM('ai','text','manual','none') NOT NULL DEFAULT 'none',
  `extraction_note` VARCHAR(1000) NULL,
  `customer_ref` VARCHAR(100) NULL COMMENT 'the customer''s own PO number',
  `order_date` DATE NULL,
  `delivery_date` DATE NULL,
  `target_margin_pct` DECIMAL(6,2) NULL,
  `status` ENUM('New','Confirmed','Rejected') NOT NULL DEFAULT 'New',
  `reject_reason` VARCHAR(500) NULL,
  `confirmed_by` BIGINT UNSIGNED NULL,
  `confirmed_at` DATETIME NULL,
  `client_order_id` BIGINT UNSIGNED NULL,
  `store_status` ENUM('Waiting','Sent','Covered') NULL COMMENT 'Waiting for the store head; Sent = shortage sent to purchasing; Covered = all in stock',
  `store_by` BIGINT UNSIGNED NULL,
  `store_at` DATETIME NULL,
  `store_note` VARCHAR(1000) NULL,
  `sourcing_list_id` BIGINT UNSIGNED NULL,
  `created_by` BIGINT UNSIGNED NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_io_number` (`company_id`, `number`),
  UNIQUE KEY `uq_io_message` (`company_id`, `email_message_id`),
  KEY `idx_io_status` (`company_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `inbound_order_lines` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `inbound_id` BIGINT UNSIGNED NOT NULL,
  `line_no` INT NOT NULL DEFAULT 0,
  `raw_name` VARCHAR(255) NOT NULL,
  `item_id` BIGINT UNSIGNED NULL,
  `qty` DECIMAL(14,3) NOT NULL DEFAULT 0,
  `unit` VARCHAR(20) NOT NULL DEFAULT 'kg',
  `kg_per_unit` DECIMAL(10,3) NOT NULL DEFAULT 1,
  `qty_kg` DECIMAL(14,3) NOT NULL DEFAULT 0,
  `customer_price` DECIMAL(12,4) NULL COMMENT 'the price the customer sells it for on its own site',
  `customer_price_per` ENUM('unit','kg') NOT NULL DEFAULT 'unit',
  `sell_price_per_kg` DECIMAL(12,4) NULL COMMENT 'our contract price to the customer',
  `expected_buy_per_kg` DECIMAL(12,4) NULL,
  `max_buy_per_kg` DECIMAL(12,4) NULL,
  `confidence` DECIMAL(4,2) NULL,
  `note` VARCHAR(500) NULL,
  PRIMARY KEY (`id`),
  KEY `idx_iol_inbound` (`inbound_id`),
  CONSTRAINT `fk_iol_inbound` FOREIGN KEY (`inbound_id`) REFERENCES `inbound_orders` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─── (C) store → purchasing → buyers ──────────────────────────
CREATE TABLE IF NOT EXISTS `sourcing_lists` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id` BIGINT UNSIGNED NOT NULL,
  `number` VARCHAR(50) NOT NULL,
  `inbound_order_id` BIGINT UNSIGNED NULL,
  `client_order_id` BIGINT UNSIGNED NULL,
  `customer_name` VARCHAR(255) NULL,
  `needed_by` DATE NULL,
  `status` ENUM('Open','Done','Cancelled') NOT NULL DEFAULT 'Open',
  `store_note` VARCHAR(1000) NULL,
  `created_by` BIGINT UNSIGNED NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_sl_number` (`company_id`, `number`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `sourcing_lines` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `list_id` BIGINT UNSIGNED NOT NULL,
  `item_id` BIGINT UNSIGNED NOT NULL,
  `need_kg` DECIMAL(14,3) NOT NULL DEFAULT 0 COMMENT 'for the order',
  `stock_extra_kg` DECIMAL(14,3) NOT NULL DEFAULT 0 COMMENT 'extra the store head asked for, for stock',
  `extra_reason` VARCHAR(500) NULL,
  `expected_price_per_kg` DECIMAL(12,4) NULL,
  `max_price_per_kg` DECIMAL(12,4) NULL,
  `sell_price_per_kg` DECIMAL(12,4) NULL,
  `buyer_id` BIGINT UNSIGNED NULL,
  PRIMARY KEY (`id`),
  KEY `idx_sln_list` (`list_id`),
  KEY `idx_sln_buyer` (`buyer_id`),
  CONSTRAINT `fk_sln_list` FOREIGN KEY (`list_id`) REFERENCES `sourcing_lists` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `sourcing_buys` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id` BIGINT UNSIGNED NOT NULL,
  `line_id` BIGINT UNSIGNED NOT NULL,
  `buyer_id` BIGINT UNSIGNED NOT NULL,
  `supplier_id` BIGINT UNSIGNED NOT NULL,
  `market_name` VARCHAR(255) NOT NULL,
  `kg_for_order` DECIMAL(14,3) NOT NULL DEFAULT 0,
  `price_order_per_kg` DECIMAL(12,4) NOT NULL DEFAULT 0,
  `kg_for_stock` DECIMAL(14,3) NOT NULL DEFAULT 0,
  `price_stock_per_kg` DECIMAL(12,4) NOT NULL DEFAULT 0,
  `extra_kg` DECIMAL(14,3) NOT NULL DEFAULT 0 COMMENT 'above what the list asked for: needs the purchasing head',
  `extra_reason` VARCHAR(500) NULL,
  `status` ENUM('Pending','Approved','Rejected') NOT NULL DEFAULT 'Approved',
  `decided_by` BIGINT UNSIGNED NULL,
  `decided_at` DATETIME NULL,
  `decision_note` VARCHAR(500) NULL,
  `market_purchase_id` BIGINT UNSIGNED NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_sb_line` (`line_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─── (D) weekly pricing meeting ───────────────────────────────
CREATE TABLE IF NOT EXISTS `price_weeks` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id` BIGINT UNSIGNED NOT NULL,
  `week_start` DATE NOT NULL,
  `status` ENUM('Open','Decided') NOT NULL DEFAULT 'Open',
  `decided_by` BIGINT UNSIGNED NULL,
  `decided_at` DATETIME NULL,
  `note` VARCHAR(1000) NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_pw` (`company_id`, `week_start`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `price_estimates` (
  `week_id` BIGINT UNSIGNED NOT NULL,
  `item_id` BIGINT UNSIGNED NOT NULL,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `price_per_kg` DECIMAL(12,4) NOT NULL,
  `market` VARCHAR(255) NULL,
  `note` VARCHAR(500) NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`week_id`, `item_id`, `user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `price_decisions` (
  `week_id` BIGINT UNSIGNED NOT NULL,
  `item_id` BIGINT UNSIGNED NOT NULL,
  `price_per_kg` DECIMAL(12,4) NOT NULL,
  `note` VARCHAR(500) NULL,
  PRIMARY KEY (`week_id`, `item_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─── roles, permissions, settings ─────────────────────────────
INSERT INTO `roles` (`company_id`, `role_key`, `name_en`, `name_ar`, `is_system`)
SELECT NULL, r.k, r.en, r.ar, 1 FROM (SELECT 'purchasing_head' AS k, 'Purchasing Head' AS en, 'مدير المشتريات' AS ar UNION ALL SELECT 'buyer', 'Buyer (market)', 'مندوب مشتريات'
  UNION ALL SELECT 'store_head', 'Store Head', 'رئيس المخزن' UNION ALL SELECT 'order_reviewer', 'Order Reviewer', 'مراجع الطلبيات') r
WHERE NOT EXISTS (SELECT 1 FROM `roles` x WHERE x.role_key = r.k AND x.company_id IS NULL);
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission`)
SELECT r.id, p.perm FROM `roles` r JOIN (
  SELECT 'purchasing_head' AS k, 'sourcing.view' AS perm UNION ALL SELECT 'purchasing_head', 'sourcing.create' UNION ALL SELECT 'purchasing_head', 'sourcing.approve' UNION ALL SELECT 'purchasing_head', 'sourcing.profit'
  UNION ALL SELECT 'purchasing_head', 'price-weeks.view' UNION ALL SELECT 'purchasing_head', 'price-weeks.create' UNION ALL SELECT 'purchasing_head', 'price-weeks.approve'
  UNION ALL SELECT 'purchasing_head', 'market-purchases.view' UNION ALL SELECT 'purchasing_head', 'items.lookup' UNION ALL SELECT 'purchasing_head', 'suppliers.lookup' UNION ALL SELECT 'purchasing_head', 'users.lookup'
  UNION ALL SELECT 'buyer', 'sourcing.buy' UNION ALL SELECT 'buyer', 'price-weeks.view' UNION ALL SELECT 'buyer', 'price-weeks.create'
  UNION ALL SELECT 'buyer', 'market-purchases.view' UNION ALL SELECT 'buyer', 'market-purchases.create' UNION ALL SELECT 'buyer', 'items.lookup' UNION ALL SELECT 'buyer', 'suppliers.lookup'
  UNION ALL SELECT 'store_head', 'inbound-orders.view' UNION ALL SELECT 'store_head', 'inbound-orders.store' UNION ALL SELECT 'store_head', 'stock.view' UNION ALL SELECT 'store_head', 'items.lookup' UNION ALL SELECT 'store_head', 'client-orders.lookup'
  UNION ALL SELECT 'order_reviewer', 'inbound-orders.view' UNION ALL SELECT 'order_reviewer', 'inbound-orders.create' UNION ALL SELECT 'order_reviewer', 'inbound-orders.edit' UNION ALL SELECT 'order_reviewer', 'inbound-orders.approve'
  UNION ALL SELECT 'order_reviewer', 'customers.lookup' UNION ALL SELECT 'order_reviewer', 'items.lookup' UNION ALL SELECT 'order_reviewer', 'sales-prices.lookup'
  UNION ALL SELECT 'sales_accountant', 'inbound-orders.view' UNION ALL SELECT 'sales_accountant', 'inbound-orders.finance'
) p ON p.k = r.role_key WHERE r.company_id IS NULL;

INSERT IGNORE INTO `settings` (`company_id`, `setting_key`, `setting_value`, `value_type`, `group_name`, `label_en`, `label_ar`)
SELECT c.id, s.k, s.v, s.t, s.g, s.en, s.ar FROM `companies` c JOIN (
  SELECT 'sales.target_margin_pct' AS k, '20' AS v, 'decimal' AS t, 'sales' AS g, 'Target profit margin on client orders (%)' AS en, 'نسبة الربح المستهدفة على طلبيات العملاء (%)' AS ar
  UNION ALL SELECT 'intake.default_box_kg', '10', 'decimal', 'sales', 'Weight of one box when the order does not say (kg)', 'وزن الصندوق الافتراضي إن لم تذكره الطلبية (كجم)'
  UNION ALL SELECT 'intake.mail_host', '', 'string', 'sales', 'Orders mailbox: IMAP server (e.g. imap.hostinger.com)', 'صندوق الطلبيات: خادم IMAP'
  UNION ALL SELECT 'intake.mail_port', '993', 'int', 'sales', 'Orders mailbox: IMAP port (SSL)', 'صندوق الطلبيات: منفذ IMAP'
  UNION ALL SELECT 'intake.mail_user', '', 'string', 'sales', 'Orders mailbox: e-mail address', 'صندوق الطلبيات: البريد'
  UNION ALL SELECT 'intake.mail_folder', 'INBOX', 'string', 'sales', 'Orders mailbox: folder', 'صندوق الطلبيات: المجلد'
  UNION ALL SELECT 'ai.model', 'claude-opus-4-7', 'string', 'sales', 'AI model that reads order PDFs', 'نموذج الذكاء الاصطناعي لقراءة الطلبيات'
  UNION ALL SELECT 'purchasing.meeting_weekday', '4', 'int', 'purchasing', 'Weekly pricing meeting day (0 = Sunday … 6 = Saturday)', 'يوم اجتماع التسعير الأسبوعي (0 = الأحد … 6 = السبت)'
  UNION ALL SELECT 'purchasing.week_starts', '0', 'int', 'purchasing', 'The price week starts on (0 = Sunday)', 'أسبوع الأسعار يبدأ يوم (0 = الأحد)'
) s;
INSERT IGNORE INTO `intake_unit_weights` (`company_id`, `customer_id`, `item_id`, `unit`, `kg_per_unit`) SELECT c.id, NULL, NULL, 'box', 10 FROM `companies` c;
INSERT IGNORE INTO `intake_unit_weights` (`company_id`, `customer_id`, `item_id`, `unit`, `kg_per_unit`) SELECT c.id, NULL, NULL, 'kg', 1 FROM `companies` c;
