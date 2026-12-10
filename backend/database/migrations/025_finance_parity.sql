-- ─── Alanad ERP — finance parity with Odoo / SAP / Oracle ──────────────────
-- Opening balances (accounts, customers, suppliers), cost centres on ledger lines, customer / supplier advances (on account) and refunds,
-- bad-debt write-offs, supplier debit notes, recurring journal entries, second approval on big payments and transfers,
-- customer follow-ups (dunning), zakat and end-of-service provisions.

ALTER TABLE `gl_entries` MODIFY `source_type` ENUM('manual','receipt','ap_invoice','ap_payment','reversal','prep_issue','prep_complete','prep_waste','custody_issue','custody_settle','sorting','sales_invoice','ar_receipt','credit_note',
  'opening','transfer','cheque_clear','cheque_bounce','petty_expense','bank_adjust','vat_file','vat_pay','year_close','fa_acquire','depreciation','fa_dispose','payroll','payroll_pay','payroll_gosi','credit_restock',
  'opening_ar','opening_ap','ar_refund','ar_write_off','ap_debit_note','recurring','zakat','zakat_pay','eosb') NOT NULL DEFAULT 'manual';

-- opening balances live as open documents so receipts / payments can settle them; they never enter the ZATCA chain or the sales figures
ALTER TABLE `sales_invoices` MODIFY `shipment_id` BIGINT UNSIGNED NULL, MODIFY `uuid` CHAR(36) NULL, MODIFY `icv` INT NULL, MODIFY `pih` VARCHAR(100) NULL,
  MODIFY `invoice_hash` VARCHAR(100) NULL, MODIFY `qr_base64` TEXT NULL, MODIFY `xml` MEDIUMTEXT NULL,
  MODIFY `invoice_type` ENUM('standard','simplified','opening') NOT NULL;
ALTER TABLE `ap_invoices` MODIFY `purchase_order_id` BIGINT UNSIGNED NULL;
ALTER TABLE `ap_invoices` ADD COLUMN `is_opening` TINYINT(1) NOT NULL DEFAULT 0;

-- cost centres (analytic accounting)
ALTER TABLE `gl_lines` ADD COLUMN `cost_center_id` BIGINT UNSIGNED NULL AFTER `customer_id`;
ALTER TABLE `gl_lines` ADD KEY `idx_gl_line_cc` (`cost_center_id`);
ALTER TABLE `petty_expenses` ADD COLUMN `cost_center_id` BIGINT UNSIGNED NULL AFTER `expense_account_id`;
-- @optional
ALTER TABLE `fin_cost_centers` ADD COLUMN `is_active` TINYINT(1) NOT NULL DEFAULT 1;

-- advances: money received / paid before (or beyond) the invoices
ALTER TABLE `ar_receipts` ADD COLUMN `unapplied_amount` DECIMAL(15,2) NOT NULL DEFAULT 0 AFTER `amount`;
ALTER TABLE `ap_payments` ADD COLUMN `unapplied_amount` DECIMAL(15,2) NOT NULL DEFAULT 0 AFTER `amount`;

-- second approval above finance.dual_approval_above
ALTER TABLE `ap_payments` ADD COLUMN `first_approved_by` BIGINT UNSIGNED NULL, ADD COLUMN `first_approved_at` DATETIME NULL;
ALTER TABLE `treasury_transfers` ADD COLUMN `first_approved_by` BIGINT UNSIGNED NULL, ADD COLUMN `first_approved_at` DATETIME NULL;

CREATE TABLE IF NOT EXISTS `ar_refunds` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id` BIGINT UNSIGNED NOT NULL,
  `number` VARCHAR(50) NOT NULL,
  `customer_id` BIGINT UNSIGNED NOT NULL,
  `date` DATE NOT NULL,
  `amount` DECIMAL(15,2) NOT NULL,
  `method` ENUM('bank_transfer','cheque','cash') NOT NULL DEFAULT 'bank_transfer',
  `reference` VARCHAR(100) NULL,
  `bank_account_id` BIGINT UNSIGNED NOT NULL,
  `reason` VARCHAR(255) NOT NULL,
  `status` ENUM('Pending','Posted','Rejected') NOT NULL DEFAULT 'Pending',
  `created_by` BIGINT UNSIGNED NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `decided_by` BIGINT UNSIGNED NULL, `decided_at` DATETIME NULL, `decision_note` VARCHAR(255) NULL, `reject_reason_code` VARCHAR(50) NULL,
  `entry_id` BIGINT UNSIGNED NULL,
  PRIMARY KEY (`id`), UNIQUE KEY `uq_arf_number` (`company_id`, `number`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ar_write_offs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id` BIGINT UNSIGNED NOT NULL,
  `number` VARCHAR(50) NOT NULL,
  `invoice_id` BIGINT UNSIGNED NOT NULL,
  `customer_id` BIGINT UNSIGNED NULL,
  `customer_name` VARCHAR(255) NOT NULL,
  `amount` DECIMAL(15,2) NOT NULL,
  `reason` VARCHAR(255) NOT NULL,
  `status` ENUM('Pending','Posted','Rejected') NOT NULL DEFAULT 'Pending',
  `created_by` BIGINT UNSIGNED NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `decided_by` BIGINT UNSIGNED NULL, `decided_at` DATETIME NULL, `decision_note` VARCHAR(255) NULL, `reject_reason_code` VARCHAR(50) NULL,
  `entry_id` BIGINT UNSIGNED NULL,
  PRIMARY KEY (`id`), UNIQUE KEY `uq_awo_number` (`company_id`, `number`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ap_debit_notes` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id` BIGINT UNSIGNED NOT NULL,
  `number` VARCHAR(50) NOT NULL,
  `supplier_id` BIGINT UNSIGNED NOT NULL,
  `invoice_id` BIGINT UNSIGNED NOT NULL,
  `reason` VARCHAR(500) NOT NULL,
  `subtotal` DECIMAL(15,2) NOT NULL,
  `vat_amount` DECIMAL(15,2) NOT NULL,
  `total` DECIMAL(15,2) NOT NULL,
  `status` ENUM('Pending','Approved','Rejected') NOT NULL DEFAULT 'Pending',
  `created_by` BIGINT UNSIGNED NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `decided_by` BIGINT UNSIGNED NULL, `decided_at` DATETIME NULL, `decision_note` VARCHAR(255) NULL, `reject_reason_code` VARCHAR(50) NULL,
  `entry_id` BIGINT UNSIGNED NULL,
  PRIMARY KEY (`id`), UNIQUE KEY `uq_adn_number` (`company_id`, `number`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `recurring_journals` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id` BIGINT UNSIGNED NOT NULL,
  `name` VARCHAR(160) NOT NULL,
  `description` VARCHAR(255) NOT NULL,
  `lines` JSON NOT NULL,
  `frequency` ENUM('monthly','quarterly','yearly') NOT NULL DEFAULT 'monthly',
  `next_date` DATE NOT NULL,
  `end_date` DATE NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_by` BIGINT UNSIGNED NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`), KEY `idx_rj_due` (`company_id`, `is_active`, `next_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `recurring_postings` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `recurring_id` BIGINT UNSIGNED NOT NULL,
  `date` DATE NOT NULL,
  `entry_id` BIGINT UNSIGNED NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`), UNIQUE KEY `uq_rp` (`recurring_id`, `date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `customer_followups` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id` BIGINT UNSIGNED NOT NULL,
  `customer_id` BIGINT UNSIGNED NOT NULL,
  `level` TINYINT NOT NULL DEFAULT 1 COMMENT '1 friendly reminder, 2 firm reminder, 3 final notice / stop deliveries',
  `overdue_amount` DECIMAL(15,2) NOT NULL,
  `channel` ENUM('letter','email','phone','whatsapp','visit') NOT NULL DEFAULT 'letter',
  `note` VARCHAR(500) NULL,
  `user_id` BIGINT UNSIGNED NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`), KEY `idx_cf_customer` (`company_id`, `customer_id`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `zakat_assessments` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id` BIGINT UNSIGNED NOT NULL,
  `year` SMALLINT NOT NULL,
  `base` DECIMAL(15,2) NOT NULL,
  `rate_pct` DECIMAL(6,4) NOT NULL,
  `amount` DECIMAL(15,2) NOT NULL,
  `details` JSON NULL,
  `status` ENUM('Booked','Paid') NOT NULL DEFAULT 'Booked',
  `entry_id` BIGINT UNSIGNED NULL,
  `paid_entry_id` BIGINT UNSIGNED NULL,
  `paid_on` DATE NULL,
  `created_by` BIGINT UNSIGNED NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`), UNIQUE KEY `uq_zakat_year` (`company_id`, `year`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- accounts
INSERT IGNORE INTO `gl_accounts` (`company_id`, `code`, `name_en`, `name_ar`, `type`, `is_postable`, `system_key`)
SELECT c.id, a.code, a.en, a.ar, a.t, 1, a.k FROM `companies` c JOIN (
  SELECT '2240' AS code, 'Zakat payable' AS en, 'الزكاة المستحقة' AS ar, 'liability' AS t, 'zakat_payable' AS k
  UNION ALL SELECT '2330', 'End-of-service benefits provision', 'مخصص مكافأة نهاية الخدمة', 'liability', 'eosb_provision'
  UNION ALL SELECT '5210', 'Purchase returns and allowances', 'مردودات ومسموحات المشتريات', 'expense', 'purchase_returns'
  UNION ALL SELECT '5620', 'End-of-service benefits', 'مكافأة نهاية الخدمة', 'expense', 'eosb_expense'
  UNION ALL SELECT '5800', 'Bad debts written off', 'ديون معدومة', 'expense', 'bad_debts'
  UNION ALL SELECT '5950', 'Zakat', 'الزكاة', 'expense', 'zakat'
) a;
UPDATE `gl_accounts` c JOIN `gl_accounts` p ON p.company_id = c.company_id AND p.code = CONCAT(SUBSTRING(c.code, 1, 1), '000') SET c.parent_id = p.id WHERE c.is_postable = 1 AND c.parent_id IS NULL;

INSERT IGNORE INTO `settings` (`company_id`, `setting_key`, `setting_value`, `value_type`, `group_name`, `label_en`, `label_ar`)
SELECT c.id, s.k, s.v, s.t, s.g, s.en, s.ar FROM `companies` c JOIN (
  SELECT 'finance.dual_approval_above' AS k, '50000' AS v, 'decimal' AS t, 'finance' AS g, 'Supplier payments and transfers above this amount need two different approvers (SAR, 0 = off)' AS en, 'المدفوعات والتحويلات فوق هذا المبلغ تحتاج معتمدَين مختلفَين (ريال، 0 = إيقاف)' AS ar
  UNION ALL SELECT 'finance.zakat_rate_pct', '2.5', 'decimal', 'finance', 'Zakat rate on the zakat base (%)', 'نسبة الزكاة على الوعاء الزكوي (%)'
  UNION ALL SELECT 'payroll.eosb_first5_months', '0.5', 'decimal', 'payroll', 'End of service: months of salary per year for the first 5 years', 'مكافأة نهاية الخدمة: أشهر راتب عن كل سنة من أول 5 سنوات'
  UNION ALL SELECT 'payroll.eosb_after5_months', '1', 'decimal', 'payroll', 'End of service: months of salary per year after 5 years', 'مكافأة نهاية الخدمة: أشهر راتب عن كل سنة بعد 5 سنوات'
) s;

INSERT IGNORE INTO `reject_reasons` (`company_id`, `gate`, `code`, `name_en`, `name_ar`)
SELECT c.id, 'finance', r.code, r.en, r.ar FROM `companies` c JOIN (
  SELECT 'still_collectable' AS code, 'The debt can still be collected' AS en, 'الدين ما زال قابلاً للتحصيل' AS ar
  UNION ALL SELECT 'no_credit', 'The customer has no credit to refund', 'لا يوجد رصيد دائن للعميل'
) r;

INSERT IGNORE INTO `role_permissions` (`role_id`, `permission`)
SELECT r.id, p.perm FROM `roles` r JOIN (
  SELECT 'sales_accountant' AS k, 'ar-followups.view' AS perm UNION ALL SELECT 'sales_accountant', 'ar-followups.create' UNION ALL SELECT 'sales_accountant', 'ar-write-offs.create'
) p ON p.k = r.role_key WHERE r.company_id IS NULL;
