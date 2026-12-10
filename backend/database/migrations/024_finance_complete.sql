-- ─── Alanad ERP — finance steps 2-4 ───────────────────────────────────────
-- Treasury (bank / cash / petty-cash accounts, transfers, cheques, petty expenses, bank statements and reconciliation),
-- closing (period close log, year-end close, VAT return filing and payment), fixed assets and depreciation, budgets, payroll postings,
-- and credit-note returns that go back into stock.

ALTER TABLE `gl_entries` MODIFY `source_type` ENUM('manual','receipt','ap_invoice','ap_payment','reversal','prep_issue','prep_complete','prep_waste','custody_issue','custody_settle','sorting','sales_invoice','ar_receipt','credit_note',
  'opening','transfer','cheque_clear','cheque_bounce','petty_expense','bank_adjust','vat_file','vat_pay','year_close','fa_acquire','depreciation','fa_dispose','payroll','payroll_pay','payroll_gosi','credit_restock') NOT NULL DEFAULT 'manual';

-- ─── chart of accounts: the accounts the new postings need ─────────────────
INSERT IGNORE INTO `gl_accounts` (`company_id`, `code`, `name_en`, `name_ar`, `type`, `is_postable`, `system_key`)
SELECT c.id, a.code, a.en, a.ar, a.t, 1, a.k FROM `companies` c JOIN (
  SELECT '1150' AS code, 'Cheques under collection' AS en, 'شيكات تحت التحصيل' AS ar, 'asset' AS t, 'cheques_in' AS k
  UNION ALL SELECT '1510', 'Fixed assets - cost', 'الأصول الثابتة - التكلفة', 'asset', 'fa_cost'
  UNION ALL SELECT '1590', 'Accumulated depreciation', 'مجمع الإهلاك', 'asset', 'fa_accum'
  UNION ALL SELECT '2130', 'Cheques issued, not yet cleared', 'شيكات صادرة لم تُصرف', 'liability', 'cheques_out'
  UNION ALL SELECT '2220', 'VAT payable to ZATCA', 'ضريبة مستحقة للهيئة', 'liability', 'vat_payable'
  UNION ALL SELECT '2310', 'Salaries payable', 'رواتب مستحقة', 'liability', 'salaries_payable'
  UNION ALL SELECT '2320', 'GOSI payable', 'التأمينات الاجتماعية المستحقة', 'liability', 'gosi_payable'
  UNION ALL SELECT '3900', 'Opening balance equity', 'أرصدة افتتاحية', 'equity', 'opening_equity'
  UNION ALL SELECT '4900', 'Other income (incl. gain on disposal)', 'إيرادات أخرى (ومنها أرباح بيع الأصول)', 'revenue', 'other_income'
  UNION ALL SELECT '5500', 'Depreciation', 'مصروف الإهلاك', 'expense', 'depreciation'
  UNION ALL SELECT '5600', 'Salaries and wages', 'الرواتب والأجور', 'expense', 'salaries'
  UNION ALL SELECT '5610', 'GOSI - employer share', 'التأمينات الاجتماعية - حصة المنشأة', 'expense', 'gosi_expense'
  UNION ALL SELECT '5700', 'General and administrative expenses', 'مصروفات عمومية وإدارية', 'expense', 'general_expense'
  UNION ALL SELECT '5900', 'Other expenses (incl. loss on disposal)', 'مصروفات أخرى (ومنها خسائر بيع الأصول)', 'expense', 'other_expense'
) a;
UPDATE `gl_accounts` SET `system_key` = 'retained_earnings' WHERE `code` = '3200' AND `system_key` IS NULL;
UPDATE `gl_accounts` SET `system_key` = 'bank_charges' WHERE `code` = '5400' AND `system_key` IS NULL;
UPDATE `gl_accounts` c JOIN `gl_accounts` p ON p.company_id = c.company_id AND p.code = CONCAT(SUBSTRING(c.code, 1, 1), '000') SET c.parent_id = p.id WHERE c.is_postable = 1 AND c.parent_id IS NULL;

-- ─── treasury ──────────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `treasury_accounts` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id` BIGINT UNSIGNED NOT NULL,
  `gl_account_id` BIGINT UNSIGNED NOT NULL,
  `kind` ENUM('bank','cash','petty') NOT NULL,
  `name` VARCHAR(160) NOT NULL,
  `bank_name` VARCHAR(160) NULL,
  `iban` VARCHAR(40) NULL,
  `custodian_user_id` BIGINT UNSIGNED NULL COMMENT 'petty cash: the person who holds it',
  `float_limit` DECIMAL(15,2) NOT NULL DEFAULT 0 COMMENT 'petty cash: the most it may hold (0 = no limit)',
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_treasury_gl` (`gl_account_id`),
  KEY `idx_treasury_company` (`company_id`, `kind`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT IGNORE INTO `treasury_accounts` (`company_id`, `gl_account_id`, `kind`, `name`)
SELECT a.company_id, a.id, IF(a.system_key = 'bank', 'bank', 'cash'), a.name_en FROM `gl_accounts` a WHERE a.system_key IN ('bank', 'cash');

CREATE TABLE IF NOT EXISTS `treasury_transfers` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id` BIGINT UNSIGNED NOT NULL,
  `number` VARCHAR(50) NOT NULL,
  `date` DATE NOT NULL,
  `from_account_id` BIGINT UNSIGNED NOT NULL,
  `to_account_id` BIGINT UNSIGNED NOT NULL,
  `amount` DECIMAL(15,2) NOT NULL,
  `reference` VARCHAR(100) NULL,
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
  UNIQUE KEY `uq_tt_number` (`company_id`, `number`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `ar_receipts` ADD COLUMN `cheque_due_date` DATE NULL AFTER `reference`;
ALTER TABLE `ap_payments` ADD COLUMN `cheque_due_date` DATE NULL AFTER `reference`;
CREATE TABLE IF NOT EXISTS `cheques` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id` BIGINT UNSIGNED NOT NULL,
  `direction` ENUM('in','out') NOT NULL,
  `number` VARCHAR(100) NOT NULL,
  `due_date` DATE NOT NULL,
  `amount` DECIMAL(15,2) NOT NULL,
  `party_name` VARCHAR(255) NOT NULL,
  `customer_id` BIGINT UNSIGNED NULL,
  `supplier_id` BIGINT UNSIGNED NULL,
  `receipt_id` BIGINT UNSIGNED NULL,
  `payment_id` BIGINT UNSIGNED NULL,
  `bank_gl_account_id` BIGINT UNSIGNED NOT NULL COMMENT 'the bank it is deposited into / drawn on',
  `status` ENUM('In_hand','Cleared','Bounced') NOT NULL DEFAULT 'In_hand',
  `decided_at` DATE NULL,
  `decided_by` BIGINT UNSIGNED NULL,
  `note` VARCHAR(255) NULL,
  `entry_id` BIGINT UNSIGNED NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_cheque_status` (`company_id`, `status`, `due_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `petty_expenses` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id` BIGINT UNSIGNED NOT NULL,
  `number` VARCHAR(50) NOT NULL,
  `account_id` BIGINT UNSIGNED NOT NULL COMMENT 'treasury_accounts.id (petty)',
  `date` DATE NOT NULL,
  `description` VARCHAR(255) NOT NULL,
  `expense_account_id` BIGINT UNSIGNED NOT NULL,
  `amount` DECIMAL(15,2) NOT NULL,
  `vat_amount` DECIMAL(15,2) NOT NULL DEFAULT 0,
  `total` DECIMAL(15,2) NOT NULL,
  `receipt_ref` VARCHAR(100) NULL,
  `status` ENUM('Pending','Posted','Rejected') NOT NULL DEFAULT 'Pending',
  `created_by` BIGINT UNSIGNED NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `decided_by` BIGINT UNSIGNED NULL,
  `decided_at` DATETIME NULL,
  `decision_note` VARCHAR(255) NULL,
  `reject_reason_code` VARCHAR(50) NULL,
  `entry_id` BIGINT UNSIGNED NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_pe_number` (`company_id`, `number`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `bank_statements` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id` BIGINT UNSIGNED NOT NULL,
  `account_id` BIGINT UNSIGNED NOT NULL COMMENT 'treasury_accounts.id',
  `number` VARCHAR(50) NOT NULL,
  `period_from` DATE NOT NULL,
  `period_to` DATE NOT NULL,
  `opening_balance` DECIMAL(15,2) NULL,
  `closing_balance` DECIMAL(15,2) NULL,
  `file_name` VARCHAR(255) NULL,
  `created_by` BIGINT UNSIGNED NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_bs_number` (`company_id`, `number`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `bank_statement_lines` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `statement_id` BIGINT UNSIGNED NOT NULL,
  `date` DATE NOT NULL,
  `description` VARCHAR(255) NULL,
  `reference` VARCHAR(100) NULL,
  `amount` DECIMAL(15,2) NOT NULL COMMENT 'positive = money in, negative = money out',
  `status` ENUM('Unmatched','Matched','Adjusted') NOT NULL DEFAULT 'Unmatched',
  `gl_line_id` BIGINT UNSIGNED NULL,
  `entry_id` BIGINT UNSIGNED NULL COMMENT 'the adjustment entry, when the bank booked something we had not',
  `matched_by` BIGINT UNSIGNED NULL,
  `matched_at` DATETIME NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_bsl_gl_line` (`gl_line_id`),
  KEY `idx_bsl_statement` (`statement_id`),
  CONSTRAINT `fk_bsl_statement` FOREIGN KEY (`statement_id`) REFERENCES `bank_statements` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─── closing ───────────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `fin_period_log` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id` BIGINT UNSIGNED NOT NULL,
  `action` ENUM('close','reopen','year_close') NOT NULL,
  `closed_until` DATE NULL,
  `previous` DATE NULL,
  `note` VARCHAR(500) NULL,
  `checks` JSON NULL,
  `entry_id` BIGINT UNSIGNED NULL,
  `user_id` BIGINT UNSIGNED NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_fpl_company` (`company_id`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `vat_returns` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id` BIGINT UNSIGNED NOT NULL,
  `number` VARCHAR(50) NOT NULL,
  `period_from` DATE NOT NULL,
  `period_to` DATE NOT NULL,
  `output_vat` DECIMAL(15,2) NOT NULL,
  `input_vat` DECIMAL(15,2) NOT NULL,
  `net` DECIMAL(15,2) NOT NULL COMMENT 'positive = payable to ZATCA, negative = refundable',
  `status` ENUM('Filed','Paid') NOT NULL DEFAULT 'Filed',
  `filed_entry_id` BIGINT UNSIGNED NULL,
  `paid_entry_id` BIGINT UNSIGNED NULL,
  `paid_on` DATE NULL,
  `reference` VARCHAR(100) NULL,
  `created_by` BIGINT UNSIGNED NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_vr_number` (`company_id`, `number`),
  KEY `idx_vr_period` (`company_id`, `period_from`, `period_to`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─── fixed assets and budgets ──────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `fixed_assets` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id` BIGINT UNSIGNED NOT NULL,
  `code` VARCHAR(50) NOT NULL,
  `name` VARCHAR(255) NOT NULL,
  `category` VARCHAR(100) NULL,
  `acquired_on` DATE NOT NULL,
  `cost` DECIMAL(15,2) NOT NULL,
  `salvage` DECIMAL(15,2) NOT NULL DEFAULT 0,
  `life_months` INT NOT NULL,
  `depreciated_months` INT NOT NULL DEFAULT 0,
  `accumulated` DECIMAL(15,2) NOT NULL DEFAULT 0,
  `status` ENUM('Active','Disposed') NOT NULL DEFAULT 'Active',
  `disposed_on` DATE NULL,
  `proceeds` DECIMAL(15,2) NULL,
  `credit_account_id` BIGINT UNSIGNED NULL COMMENT 'what paid for it: bank, payables or opening balance',
  `entry_id` BIGINT UNSIGNED NULL,
  `dispose_entry_id` BIGINT UNSIGNED NULL,
  `created_by` BIGINT UNSIGNED NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_fa_code` (`company_id`, `code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `depreciation_runs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id` BIGINT UNSIGNED NOT NULL,
  `period` CHAR(7) NOT NULL COMMENT 'YYYY-MM: everything up to the end of this month',
  `total` DECIMAL(15,2) NOT NULL,
  `assets` INT NOT NULL,
  `entry_id` BIGINT UNSIGNED NULL,
  `created_by` BIGINT UNSIGNED NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_dep_period` (`company_id`, `period`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `budget_lines` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id` BIGINT UNSIGNED NOT NULL,
  `year` SMALLINT NOT NULL,
  `account_id` BIGINT UNSIGNED NOT NULL,
  `month` TINYINT NOT NULL,
  `amount` DECIMAL(15,2) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_budget` (`company_id`, `year`, `account_id`, `month`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─── payroll postings ──────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `payroll_runs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id` BIGINT UNSIGNED NOT NULL,
  `number` VARCHAR(50) NOT NULL,
  `period` CHAR(7) NOT NULL,
  `status` ENUM('Draft','Approved','Paid','Cancelled') NOT NULL DEFAULT 'Draft',
  `gross` DECIMAL(15,2) NOT NULL DEFAULT 0,
  `deductions` DECIMAL(15,2) NOT NULL DEFAULT 0,
  `gosi_employee` DECIMAL(15,2) NOT NULL DEFAULT 0,
  `gosi_employer` DECIMAL(15,2) NOT NULL DEFAULT 0,
  `net` DECIMAL(15,2) NOT NULL DEFAULT 0,
  `created_by` BIGINT UNSIGNED NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `approved_by` BIGINT UNSIGNED NULL,
  `approved_at` DATETIME NULL,
  `paid_at` DATE NULL,
  `bank_account_id` BIGINT UNSIGNED NULL,
  `accrual_entry_id` BIGINT UNSIGNED NULL,
  `payment_entry_id` BIGINT UNSIGNED NULL,
  `gosi_entry_id` BIGINT UNSIGNED NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_pr_number` (`company_id`, `number`),
  KEY `idx_pr_period` (`company_id`, `period`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `payroll_lines` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `run_id` BIGINT UNSIGNED NOT NULL,
  `employee_id` BIGINT UNSIGNED NOT NULL,
  `employee_name` VARCHAR(255) NOT NULL,
  `saudi` TINYINT(1) NOT NULL DEFAULT 0,
  `basic` DECIMAL(15,2) NOT NULL DEFAULT 0,
  `allowances` DECIMAL(15,2) NOT NULL DEFAULT 0,
  `overtime` DECIMAL(15,2) NOT NULL DEFAULT 0,
  `deductions` DECIMAL(15,2) NOT NULL DEFAULT 0,
  `gosi_employee` DECIMAL(15,2) NOT NULL DEFAULT 0,
  `gosi_employer` DECIMAL(15,2) NOT NULL DEFAULT 0,
  `net` DECIMAL(15,2) NOT NULL DEFAULT 0,
  `iban` VARCHAR(40) NULL,
  PRIMARY KEY (`id`),
  KEY `idx_pl_run` (`run_id`),
  CONSTRAINT `fk_pl_run` FOREIGN KEY (`run_id`) REFERENCES `payroll_runs` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─── credit notes: returned goods back into a cold room ────────────────────
ALTER TABLE `ar_credit_notes` ADD COLUMN `restock_cold_room_id` BIGINT UNSIGNED NULL AFTER `kind`;
ALTER TABLE `ar_credit_notes` ADD COLUMN `restock_entry_id` BIGINT UNSIGNED NULL;

-- ─── settings ──────────────────────────────────────────────────────────────
INSERT IGNORE INTO `settings` (`company_id`, `setting_key`, `setting_value`, `value_type`, `group_name`, `label_en`, `label_ar`)
SELECT c.id, s.k, s.v, s.t, s.g, s.en, s.ar FROM `companies` c JOIN (
  SELECT 'finance.transfer_approval' AS k, '1' AS v, 'bool' AS t, 'finance' AS g, 'A transfer between bank / cash accounts needs a second person' AS en, 'التحويل بين الحسابات البنكية والنقدية يحتاج اعتماد شخص ثانٍ' AS ar
  UNION ALL SELECT 'finance.petty_approval', '1', 'bool', 'finance', 'A petty-cash expense needs a second person', 'مصروف العهدة النثرية يحتاج اعتماد شخص ثانٍ'
  UNION ALL SELECT 'finance.match_days', '5', 'int', 'finance', 'Bank matching: days a bank line may differ from the book date', 'مطابقة البنك: عدد الأيام المسموح بها بين تاريخ البنك وتاريخ القيد'
  UNION ALL SELECT 'finance.capitalise_above', '2000', 'decimal', 'finance', 'Smallest cost recorded as a fixed asset (SAR); below it is an expense', 'أقل تكلفة تُسجَّل كأصل ثابت (ريال)؛ وما دونها مصروف'
  UNION ALL SELECT 'payroll.gosi_employee_pct', '9.75', 'decimal', 'payroll', 'GOSI deducted from a Saudi employee (% of basic + housing)', 'نسبة التأمينات المخصومة من الموظف السعودي (% من الأساسي والسكن)'
  UNION ALL SELECT 'payroll.gosi_employer_pct', '11.75', 'decimal', 'payroll', 'GOSI paid by the company for a Saudi employee (%)', 'نسبة التأمينات على المنشأة للموظف السعودي (%)'
  UNION ALL SELECT 'payroll.gosi_non_saudi_pct', '2', 'decimal', 'payroll', 'GOSI (occupational hazards) paid by the company for a non-Saudi employee (%)', 'نسبة الأخطار المهنية على المنشأة لغير السعودي (%)'
) s;

-- who may do what: the sales accountant also sees the cheques it receives; Finance roles come from *.approve / *.create
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission`)
SELECT r.id, p.perm FROM `roles` r JOIN (SELECT 'sales_accountant' AS k, 'treasury.lookup' AS perm) p ON p.k = r.role_key WHERE r.company_id IS NULL;
-- a petty-cash holder needs no role right: the pipeline lets anyone record against a float they hold, and shows them only their own
