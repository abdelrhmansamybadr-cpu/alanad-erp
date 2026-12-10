-- ─── Alanad ERP — receivables (finance step 1) ───────────────────────────
-- Customer receipts (allocated to sales invoices, maker != checker, posted Dr Bank/Cash  Cr Trade receivables),
-- credit notes (ZATCA type 381 on the same ICV / hash chain as the invoices, posted Dr Sales returns + Dr VAT output  Cr Trade receivables),
-- due dates on sales invoices, a customer on ledger lines, and the credit-limit check on client orders.

-- sales invoices: when they fall due and what has been settled
ALTER TABLE `sales_invoices` ADD COLUMN `due_date` DATE NULL AFTER `issued_at`;
ALTER TABLE `sales_invoices` ADD COLUMN `paid_amount` DECIMAL(15,2) NOT NULL DEFAULT 0 AFTER `total`;
ALTER TABLE `sales_invoices` ADD COLUMN `credited_amount` DECIMAL(15,2) NOT NULL DEFAULT 0 AFTER `paid_amount`;
UPDATE `sales_invoices` SET `due_date` = DATE_ADD(DATE(`issued_at`), INTERVAL 30 DAY) WHERE `due_date` IS NULL;
ALTER TABLE `sales_invoices` ADD KEY `idx_si_customer_open` (`company_id`, `customer_id`, `due_date`);

-- the customer behind a ledger line (sub-ledger for statements)
ALTER TABLE `gl_lines` ADD COLUMN `customer_id` BIGINT UNSIGNED NULL AFTER `supplier_id`;
ALTER TABLE `gl_lines` ADD KEY `idx_gl_line_customer` (`customer_id`);
UPDATE `gl_lines` l JOIN `gl_entries` e ON e.id = l.entry_id JOIN `sales_invoices` s ON s.gl_entry_id = e.id
   JOIN `gl_accounts` a ON a.id = l.account_id AND a.system_key = 'ar_customers'
   SET l.customer_id = s.customer_id WHERE l.customer_id IS NULL;

ALTER TABLE `gl_entries` MODIFY `source_type` ENUM('manual','receipt','ap_invoice','ap_payment','reversal','prep_issue','prep_complete','prep_waste','custody_issue','custody_settle','sorting','sales_invoice','ar_receipt','credit_note') NOT NULL DEFAULT 'manual';

CREATE TABLE IF NOT EXISTS `ar_receipts` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id` BIGINT UNSIGNED NOT NULL,
  `number` VARCHAR(50) NOT NULL,
  `customer_id` BIGINT UNSIGNED NULL COMMENT 'NULL = a walk-in buyer: the receipt then settles invoices issued to a name only',
  `customer_name` VARCHAR(255) NOT NULL,
  `date` DATE NOT NULL,
  `amount` DECIMAL(15,2) NOT NULL,
  `method` ENUM('bank_transfer','cheque','cash') NOT NULL DEFAULT 'bank_transfer',
  `reference` VARCHAR(100) NULL,
  `bank_account_id` BIGINT UNSIGNED NOT NULL COMMENT 'gl_accounts.id of the bank or cash account that received the money',
  `notes` VARCHAR(500) NULL,
  `status` ENUM('Pending','Posted','Rejected') NOT NULL DEFAULT 'Pending',
  `created_by` BIGINT UNSIGNED NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `decided_by` BIGINT UNSIGNED NULL,
  `decided_at` DATETIME NULL,
  `decision_note` VARCHAR(255) NULL,
  `reject_reason_code` VARCHAR(50) NULL,
  `entry_id` BIGINT UNSIGNED NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ar_receipt_number` (`company_id`, `number`),
  KEY `idx_ar_receipt_customer` (`company_id`, `customer_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ar_receipt_allocations` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `receipt_id` BIGINT UNSIGNED NOT NULL,
  `invoice_id` BIGINT UNSIGNED NOT NULL,
  `amount` DECIMAL(15,2) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ar_alloc_receipt` (`receipt_id`),
  KEY `idx_ar_alloc_invoice` (`invoice_id`),
  CONSTRAINT `fk_ar_alloc_receipt` FOREIGN KEY (`receipt_id`) REFERENCES `ar_receipts` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_ar_alloc_invoice` FOREIGN KEY (`invoice_id`) REFERENCES `sales_invoices` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ar_credit_notes` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id` BIGINT UNSIGNED NOT NULL,
  `number` VARCHAR(50) NOT NULL,
  `invoice_id` BIGINT UNSIGNED NOT NULL,
  `customer_id` BIGINT UNSIGNED NULL,
  `customer_name` VARCHAR(255) NOT NULL,
  `customer_vat` VARCHAR(40) NULL,
  `kind` ENUM('return','allowance') NOT NULL DEFAULT 'allowance' COMMENT 'return = goods came back (kept or wasted), allowance = price reduction (low quality, late delivery)',
  `reason` VARCHAR(500) NOT NULL,
  `subtotal` DECIMAL(15,2) NOT NULL,
  `vat_rate` DECIMAL(5,2) NOT NULL,
  `vat_amount` DECIMAL(15,2) NOT NULL,
  `total` DECIMAL(15,2) NOT NULL,
  `status` ENUM('Pending','Approved','Rejected') NOT NULL DEFAULT 'Pending',
  `created_by` BIGINT UNSIGNED NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `decided_by` BIGINT UNSIGNED NULL,
  `decided_at` DATETIME NULL,
  `decision_note` VARCHAR(255) NULL,
  `reject_reason_code` VARCHAR(50) NULL,
  -- ZATCA, filled when approved (the note is issued then)
  `issued_at` DATETIME NULL,
  `uuid` CHAR(36) NULL,
  `icv` INT NULL,
  `pih` VARCHAR(100) NULL,
  `invoice_hash` VARCHAR(100) NULL,
  `qr_base64` TEXT NULL,
  `xml` MEDIUMTEXT NULL,
  `entry_id` BIGINT UNSIGNED NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ar_cn_number` (`company_id`, `number`),
  UNIQUE KEY `uq_ar_cn_icv` (`company_id`, `icv`),
  KEY `idx_ar_cn_invoice` (`invoice_id`),
  CONSTRAINT `fk_ar_cn_invoice` FOREIGN KEY (`invoice_id`) REFERENCES `sales_invoices` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ar_credit_note_lines` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `credit_note_id` BIGINT UNSIGNED NOT NULL,
  `invoice_line_id` BIGINT UNSIGNED NOT NULL,
  `item_id` BIGINT UNSIGNED NOT NULL,
  `item_name` VARCHAR(255) NOT NULL,
  `grade` CHAR(1) NULL,
  `kg` DECIMAL(14,3) NOT NULL DEFAULT 0,
  `price_per_kg` DECIMAL(12,4) NOT NULL DEFAULT 0,
  `amount` DECIMAL(15,2) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ar_cnl_note` (`credit_note_id`),
  KEY `idx_ar_cnl_line` (`invoice_line_id`),
  CONSTRAINT `fk_ar_cnl_note` FOREIGN KEY (`credit_note_id`) REFERENCES `ar_credit_notes` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- client orders: Finance's approval to go over the customer's credit limit
ALTER TABLE `client_orders` ADD COLUMN `credit_approved_by` BIGINT UNSIGNED NULL, ADD COLUMN `credit_approved_at` TIMESTAMP NULL, ADD COLUMN `credit_note` VARCHAR(255) NULL;

-- chart of accounts: sales returns and allowances (a revenue account that carries debits)
INSERT IGNORE INTO `gl_accounts` (`company_id`, `code`, `name_en`, `name_ar`, `type`, `is_postable`, `system_key`)
SELECT c.id, '4150', 'Sales returns and allowances', 'مردودات ومسموحات المبيعات', 'revenue', 1, 'sales_returns' FROM `companies` c;
UPDATE `gl_accounts` c JOIN `gl_accounts` p ON p.company_id = c.company_id AND p.code = '4000' SET c.parent_id = p.id WHERE c.code = '4150' AND c.parent_id IS NULL;
UPDATE `gl_accounts` SET `system_key` = 'ar_customers' WHERE `code` = '1210' AND `system_key` IS NULL;

-- settings (defaults follow common ERP practice; Finance can change them)
INSERT IGNORE INTO `settings` (`company_id`, `setting_key`, `setting_value`, `value_type`, `group_name`, `label_en`, `label_ar`)
SELECT c.id, s.k, s.v, s.t, 'finance', s.en, s.ar FROM `companies` c JOIN (
  SELECT 'finance.customer_terms_days' AS k, '30' AS v, 'int' AS t, 'Days a customer has to pay a sales invoice (when the customer has no own terms)' AS en, 'مهلة سداد العميل بالأيام (إن لم تكن له شروط خاصة)' AS ar
  UNION ALL SELECT 'finance.receipt_approval', '1', 'bool', 'A customer receipt needs a second person to approve it before it is posted', 'سند القبض يحتاج اعتماد شخص ثانٍ قبل الترحيل'
  UNION ALL SELECT 'finance.credit_check', 'block', 'string', 'Customer over credit limit: block (Finance must approve) / warn / off', 'تجاوز العميل حده الائتماني: منع (باعتماد المالية) / تنبيه / إيقاف'
  UNION ALL SELECT 'finance.due_soon_days', '7', 'int', 'Show customer invoices as "due soon" this many days before the due date', 'إظهار فواتير العملاء كـ"تستحق قريبًا" قبل الاستحقاق بعدد أيام'
) s;

INSERT IGNORE INTO `reject_reasons` (`company_id`, `gate`, `code`, `name_en`, `name_ar`)
SELECT c.id, 'finance', r.code, r.en, r.ar FROM `companies` c JOIN (
  SELECT 'not_in_bank' AS code, 'Money not found in the bank' AS en, 'المبلغ غير موجود في البنك' AS ar
  UNION ALL SELECT 'wrong_customer', 'Wrong customer', 'عميل خاطئ'
  UNION ALL SELECT 'wrong_amount', 'Wrong amount', 'مبلغ خاطئ'
  UNION ALL SELECT 'not_justified', 'Credit note not justified', 'الإشعار الدائن غير مبرر'
) r;

-- the sales accountant enters receipts and credit notes (a manager / Finance approves them)
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission`)
SELECT r.id, p.perm FROM `roles` r JOIN (
  SELECT 'sales_accountant' AS k, 'ar-receipts.create' AS perm UNION ALL SELECT 'sales_accountant', 'ar-credit-notes.create'
  UNION ALL SELECT 'sales_accountant', 'ar-receipts.view' UNION ALL SELECT 'sales_accountant', 'ar-credit-notes.view'
  UNION ALL SELECT 'sales_accountant', 'finance-reports.lookup' UNION ALL SELECT 'sales_accountant', 'gl-accounts.lookup' UNION ALL SELECT 'sales_accountant', 'reject-reasons.lookup'
) p ON p.k = r.role_key WHERE r.company_id IS NULL;
