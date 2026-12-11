-- ─── Alanad ERP — the operations flow as the owner drew it (mail → store → purchasing → gate → preparation → store → trucks) ───
-- Finance may stop an incoming order; only the store asks purchasing; Finance approves a purchase list BEFORE buying (auto option,
-- payment terms, transfer photo); at the gate the store can flag bad quality and the deal with the seller decides the return
-- (full / within one day / keep the good: preparation sorts, the store approves); returns to sellers are tracked; preparation can
-- reject a lot back to the seller; destroying expired goods needs the store's permission; packing type and label source per contract;
-- the grade a client buys in its contract; quick direct sales; per-client overview.

ALTER TABLE `gl_entries` MODIFY `source_type` ENUM('manual','receipt','ap_invoice','ap_payment','reversal','prep_issue','prep_complete','prep_waste','custody_issue','custody_settle','sorting','sales_invoice','ar_receipt','credit_note',
  'opening','transfer','cheque_clear','cheque_bounce','petty_expense','bank_adjust','vat_file','vat_pay','year_close','fa_acquire','depreciation','fa_dispose','payroll','payroll_pay','payroll_gosi','credit_restock',
  'opening_ar','opening_ap','ar_refund','ar_write_off','ap_debit_note','recurring','zakat','zakat_pay','eosb','supplier_return','direct_sale') NOT NULL DEFAULT 'manual';

-- files (transfer photos, reports): kept in the database, served only to signed-in users of the company
CREATE TABLE IF NOT EXISTS `attachments` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id` BIGINT UNSIGNED NOT NULL,
  `ref_type` VARCHAR(40) NOT NULL,
  `ref_id` BIGINT UNSIGNED NOT NULL,
  `file_name` VARCHAR(255) NOT NULL,
  `mime` VARCHAR(80) NOT NULL,
  `data` MEDIUMBLOB NOT NULL,
  `uploaded_by` BIGINT UNSIGNED NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_att_ref` (`company_id`, `ref_type`, `ref_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- (1) Finance may stop an incoming order and send it back to a step
ALTER TABLE `inbound_orders` ADD COLUMN `finance_hold` TINYINT(1) NOT NULL DEFAULT 0, ADD COLUMN `finance_hold_reason` VARCHAR(500) NULL,
  ADD COLUMN `finance_hold_by` BIGINT UNSIGNED NULL, ADD COLUMN `finance_hold_at` DATETIME NULL, ADD COLUMN `finance_back_to` VARCHAR(20) NULL;

-- (3) Finance approves the purchase list before anybody buys
ALTER TABLE `sourcing_lists` ADD COLUMN `finance_status` ENUM('Pending','Approved','Rejected') NOT NULL DEFAULT 'Pending' AFTER `status`,
  ADD COLUMN `finance_by` BIGINT UNSIGNED NULL, ADD COLUMN `finance_at` DATETIME NULL, ADD COLUMN `finance_note` VARCHAR(500) NULL,
  ADD COLUMN `payment_terms` ENUM('immediate','end_of_month','days','on_delivery') NULL, ADD COLUMN `payment_days` INT NULL,
  ADD COLUMN `proof_required` TINYINT(1) NOT NULL DEFAULT 0, ADD COLUMN `proof_attachment_id` BIGINT UNSIGNED NULL, ADD COLUMN `proof_by` BIGINT UNSIGNED NULL, ADD COLUMN `proof_at` DATETIME NULL,
  ADD COLUMN `approved_amount` DECIMAL(15,2) NULL;
UPDATE `sourcing_lists` SET `finance_status` = 'Approved' WHERE `finance_status` = 'Pending';   -- lists made before this rule keep going
ALTER TABLE `sourcing_buys` ADD COLUMN `returned_kg` DECIMAL(14,3) NOT NULL DEFAULT 0;

-- (4) the gate: the store's own quality view, the deal with the seller, sorting the good from the bad
ALTER TABLE `deliveries` ADD COLUMN `store_quality` ENUM('good','bad') NULL, ADD COLUMN `store_quality_note` VARCHAR(500) NULL, ADD COLUMN `store_quality_by` BIGINT UNSIGNED NULL,
  ADD COLUMN `return_deal` ENUM('full','one_day','keep_good') NULL, ADD COLUMN `return_deal_note` VARCHAR(500) NULL, ADD COLUMN `return_deal_by` BIGINT UNSIGNED NULL,
  ADD COLUMN `gate_sort_status` ENUM('Waiting','Sorted','Approved') NULL, ADD COLUMN `gate_sort_by` BIGINT UNSIGNED NULL, ADD COLUMN `gate_sort_approved_by` BIGINT UNSIGNED NULL;
CREATE TABLE IF NOT EXISTS `delivery_gate_sort` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `delivery_id` BIGINT UNSIGNED NOT NULL,
  `item_id` BIGINT UNSIGNED NOT NULL,
  `good_kg` DECIMAL(14,3) NOT NULL,
  `bad_kg` DECIMAL(14,3) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_dgs_delivery` (`delivery_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- returns to the sellers: from the gate, from the gate sorting, or a lot preparation rejected from stock
CREATE TABLE IF NOT EXISTS `supplier_returns` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id` BIGINT UNSIGNED NOT NULL,
  `number` VARCHAR(50) NOT NULL,
  `source` ENUM('gate','gate_sort','preparation') NOT NULL,
  `delivery_id` BIGINT UNSIGNED NULL,
  `batch_id` BIGINT UNSIGNED NULL,
  `supplier_id` BIGINT UNSIGNED NULL,
  `item_id` BIGINT UNSIGNED NOT NULL,
  `kg` DECIMAL(14,3) NOT NULL,
  `unit_cost` DECIMAL(12,4) NULL,
  `deal` ENUM('full','one_day','keep_good') NULL,
  `due_at` DATETIME NULL,
  `reason` VARCHAR(500) NOT NULL,
  `status` ENUM('Pending_store','Pending','Returned','Cancelled') NOT NULL DEFAULT 'Pending',
  `truck_plate` VARCHAR(40) NULL,
  `driver_name` VARCHAR(120) NULL,
  `returned_at` DATETIME NULL,
  `returned_by` BIGINT UNSIGNED NULL,
  `store_approved_by` BIGINT UNSIGNED NULL,
  `sourcing_buy_id` BIGINT UNSIGNED NULL,
  `entry_id` BIGINT UNSIGNED NULL,
  `created_by` BIGINT UNSIGNED NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_sret_number` (`company_id`, `number`),
  KEY `idx_sret_status` (`company_id`, `status`, `due_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- (5) preparation works for a client order; destroying needs the store's permission
ALTER TABLE `prep_orders` ADD COLUMN `client_order_id` BIGINT UNSIGNED NULL AFTER `spec_id`;
ALTER TABLE `prep_waste` ADD COLUMN `store_approved_by` BIGINT UNSIGNED NULL, ADD COLUMN `store_approved_at` DATETIME NULL;
ALTER TABLE `prep_orders` ADD COLUMN `store_accepted_by` BIGINT UNSIGNED NULL, ADD COLUMN `store_accepted_at` DATETIME NULL, ADD COLUMN `store_accept_note` VARCHAR(500) NULL;

-- (6) packing per contract
ALTER TABLE `pack_specs` ADD COLUMN `pack_type` VARCHAR(60) NULL COMMENT 'plastic box, plastic bag, carton, tray…', ADD COLUMN `label_by` ENUM('client','us','none') NOT NULL DEFAULT 'us', ADD COLUMN `label_text` VARCHAR(500) NULL;

-- (7) the grade a client buys in its contract
ALTER TABLE `intake_profiles` ADD COLUMN `contract_grade` CHAR(1) NULL COMMENT 'A = high, B = second, C = low';

INSERT IGNORE INTO `settings` (`company_id`, `setting_key`, `setting_value`, `value_type`, `group_name`, `label_en`, `label_ar`)
SELECT c.id, s.k, s.v, s.t, s.g, s.en, s.ar FROM `companies` c JOIN (
  SELECT 'procurement.only_store_requests' AS k, '1' AS v, 'bool' AS t, 'purchasing' AS g, 'Only the store head sends purchase needs to purchasing' AS en, 'رئيس المخزن وحده يرسل احتياجات الشراء للمشتريات' AS ar
  UNION ALL SELECT 'finance.purchase_list_auto_approve', '0', 'bool', 'finance', 'Purchase lists are approved by Finance automatically', 'قوائم الشراء تُعتمد من المالية تلقائياً'
  UNION ALL SELECT 'finance.purchase_list_auto_limit', '0', 'decimal', 'finance', 'Automatic approval only up to this expected cost (SAR, 0 = any)', 'الاعتماد التلقائي حتى هذه التكلفة المتوقعة فقط (ريال، 0 = أي مبلغ)'
  UNION ALL SELECT 'finance.purchase_list_default_terms', 'immediate', 'string', 'finance', 'Default payment of a purchase list: immediate / end_of_month / days / on_delivery', 'طريقة الدفع الافتراضية لقائمة الشراء'
  UNION ALL SELECT 'receiving.one_day_return_hours', '24', 'int', 'purchasing', 'A "return within one day" must leave within this many hours', 'الإرجاع خلال يوم يجب أن يتم خلال هذا العدد من الساعات'
  UNION ALL SELECT 'production.destroy_needs_store', '1', 'bool', 'production', 'Destroying expired / bad goods needs the store''s permission', 'إعدام البضاعة التالفة يحتاج إذن المخزن'
  UNION ALL SELECT 'production.results_need_store', '1', 'bool', 'production', 'The store accepts the preparation results (grades and weights) before the final sign-off', 'المخزن يعتمد نتائج التجهيز (الدرجات والأوزان) قبل الاعتماد النهائي'
) s;

INSERT IGNORE INTO `role_permissions` (`role_id`, `permission`)
SELECT r.id, p.perm FROM `roles` r JOIN (
  SELECT 'store_head' AS k, 'deliveries.view' AS perm UNION ALL SELECT 'store_head', 'deliveries.store' UNION ALL SELECT 'store_head', 'supplier-returns.view' UNION ALL SELECT 'store_head', 'supplier-returns.store'
  UNION ALL SELECT 'store_head', 'prep-orders.view' UNION ALL SELECT 'store_head', 'prep-orders.store' UNION ALL SELECT 'store_head', 'purchase-requests.create'
  UNION ALL SELECT 'storekeeper', 'deliveries.store' UNION ALL SELECT 'storekeeper', 'supplier-returns.view' UNION ALL SELECT 'storekeeper', 'supplier-returns.store'
  UNION ALL SELECT 'head_of_preparation', 'deliveries.sort' UNION ALL SELECT 'head_of_preparation', 'supplier-returns.view' UNION ALL SELECT 'head_of_preparation', 'supplier-returns.create'
  UNION ALL SELECT 'head_of_preparation', 'client-orders.lookup' UNION ALL SELECT 'head_of_preparation', 'inbound-orders.lookup'
  UNION ALL SELECT 'purchasing_head', 'deliveries.deal' UNION ALL SELECT 'purchasing_head', 'supplier-returns.view' UNION ALL SELECT 'buyer', 'deliveries.deal'
  UNION ALL SELECT 'sales_accountant', 'sourcing.finance' UNION ALL SELECT 'sales_accountant', 'sourcing.view' UNION ALL SELECT 'sales_accountant', 'direct-sales.create' UNION ALL SELECT 'sales_accountant', 'direct-sales.view'
  UNION ALL SELECT 'receiving_finance', 'sourcing.finance' UNION ALL SELECT 'receiving_finance', 'sourcing.view'
) p ON p.k = r.role_key WHERE r.company_id IS NULL;

-- direct sales to walk-in buyers: paid on the spot, out of the store at once, with a simplified ZATCA invoice
ALTER TABLE `sales_invoices` ADD COLUMN `is_direct` TINYINT(1) NOT NULL DEFAULT 0, ADD COLUMN `paid_account_id` BIGINT UNSIGNED NULL;
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission`)
SELECT r.id, p.perm FROM `roles` r JOIN (SELECT 'store_head' AS k, 'direct-sales.view' AS perm UNION ALL SELECT 'store_head', 'direct-sales.create') p ON p.k = r.role_key WHERE r.company_id IS NULL;
-- the head of preparation works from the order queue: he opens the preparation orders himself
INSERT IGNORE INTO `role_permissions` (`role_id`, `permission`)
SELECT r.id, p.perm FROM `roles` r JOIN (SELECT 'head_of_preparation' AS k, 'prep-orders.view' AS perm UNION ALL SELECT 'head_of_preparation', 'prep-orders.create') p ON p.k = r.role_key WHERE r.company_id IS NULL;
