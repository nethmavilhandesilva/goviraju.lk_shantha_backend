-- Move the '2026-11-30' sales from sales_histories back into sales, with commission,
-- farmer price per kg, farmer total and profit recalculated using the current bands
-- (same as App\Support\DefaultCommissions). Run the whole file at once.
-- Undo with restore_sales_2026_11_30_undo.sql.

-- 0. Check first: expect the 30 Nov count in history, and 0 already in sales.
SELECT
  (SELECT COUNT(*) FROM sales_histories WHERE `Date` = '2026-11-30') AS in_history,
  (SELECT COUNT(*) FROM sales           WHERE `Date` = '2026-11-30') AS already_in_sales;

START TRANSACTION;

-- 1. Exact copy of the rows being moved (used by the undo file)
CREATE TABLE IF NOT EXISTS sales_histories_backup_20261130 LIKE sales_histories;
INSERT INTO sales_histories_backup_20261130
SELECT h.* FROM sales_histories h
WHERE h.`Date` = '2026-11-30'
  AND NOT EXISTS (SELECT 1 FROM sales_histories_backup_20261130 b WHERE b.id = h.id);

-- 2. Into sales, recalculated (skipped entirely if 30 Nov rows are already in sales)
INSERT INTO sales (`Date`, `customer_code`, `customer_name`, `supplier_code`, `code`, `item_code`, `item_name`, `weight`, `price_per_kg`, `total`, `packs`, `breakdown_history`, `bill_printed`, `bill_no`, `Processed`, `updated`, `is_printed`, `original_packs`, `original_weight`, `CustomerBillEnteredOn`, `FirstTimeBillPrintedOn`, `BillChangedOn`, `BillReprintAfterchanges`, `PerKGPrice`, `PerKGTotal`, `UniqueCode`, `SellingKGTotal`, `ip_address`, `created_at`, `updated_at`, `given_amount`, `payment_history`, `commission_amount`, `CustomerPackCost`, `CustomerPackLabour`, `SupplierWeight`, `SupplierPricePerKg`, `SupplierTotal`, `SupplierPackCost`, `SupplierPackLabour`, `profit`, `supplier_bill_printed`, `supplier_bill_no`, `supplier_paid_amount`, `supplier_paid_status`, `bag_real_weight`, `credit_transaction`, `loan_taken`, `pack_due`, `given_amount_applied`, `cheq_date`, `cheq_no`, `bank_name`, `payment_adjustment_type`, `bag_count`, `box_count`, `bag_value`, `box_value`, `target_customer_code`, `target_bill_no`, `target_bill_value`, `target_supplier_code`, `target_supplier_bill_no`, `target_supplier_bill_value`, `bad_debt_name`, `bad_debt_amount`, `adjustment_amount`, `bank_account_id`, `transfer_reference_no`, `transfer_date`, `transfer_notes`, `payment_type`, `Debtor_no`, `Creditor_no`, `Kuliya`)
SELECT
    c.`Date`,
    c.`customer_code`,
    c.`customer_name`,
    c.`supplier_code`,
    c.`code`,
    c.`item_code`,
    c.`item_name`,
    c.`weight`,
    c.`price_per_kg`,
    c.`total`,
    c.`packs`,
    c.`breakdown_history`,
    c.`bill_printed`,
    c.`bill_no`,
    c.`Processed`,
    c.`updated`,
    c.`is_printed`,
    c.`original_packs`,
    c.`original_weight`,
    c.`CustomerBillEnteredOn`,
    c.`FirstTimeBillPrintedOn`,
    c.`BillChangedOn`,
    c.`BillReprintAfterchanges`,
    c.`PerKGPrice`,
    c.`PerKGTotal`,
    c.`UniqueCode`,
    c.`SellingKGTotal`,
    c.`ip_address`,
    COALESCE(c.created_at, NOW()),
    COALESCE(c.updated_at, NOW()),
    c.`given_amount`,
    c.`payment_history`,
    c.comm,
    c.`CustomerPackCost`,
    c.`CustomerPackLabour`,
    c.`SupplierWeight`,
    ROUND(ABS(c.price_per_kg - c.comm), 2),
    ROUND(c.weight * ABS(c.price_per_kg - c.comm), 2),
    c.`SupplierPackCost`,
    c.`SupplierPackLabour`,
    ROUND(c.total - c.weight * ABS(c.price_per_kg - c.comm), 2),
    c.`supplier_bill_printed`,
    c.`supplier_bill_no`,
    c.`supplier_paid_amount`,
    c.`supplier_paid_status`,
    c.`bag_real_weight`,
    c.`credit_transaction`,
    c.`loan_taken`,
    c.`pack_due`,
    c.`given_amount_applied`,
    c.`cheq_date`,
    c.`cheq_no`,
    c.`bank_name`,
    c.`payment_adjustment_type`,
    c.`bag_count`,
    c.`box_count`,
    c.`bag_value`,
    c.`box_value`,
    c.`target_customer_code`,
    c.`target_bill_no`,
    c.`target_bill_value`,
    c.`target_supplier_code`,
    c.`target_supplier_bill_no`,
    c.`target_supplier_bill_value`,
    c.`bad_debt_name`,
    c.`bad_debt_amount`,
    c.`adjustment_amount`,
    c.`bank_account_id`,
    c.`transfer_reference_no`,
    c.`transfer_date`,
    c.`transfer_notes`,
    c.`payment_type`,
    c.`Debtor_no`,
    c.`Creditor_no`,
    c.`Kuliya`
FROM (
    SELECT h.*,
      CASE
        WHEN h.price_per_kg < 1 THEN 0
        WHEN h.price_per_kg <= 9.5 THEN 0.5
        WHEN h.price_per_kg <= 19.5 THEN 1
        WHEN h.price_per_kg <= 29.5 THEN 1.5
        WHEN h.price_per_kg <= 44 THEN 2
        WHEN h.price_per_kg <= 59 THEN 2.5
        WHEN h.price_per_kg <= 79 THEN 3
        WHEN h.price_per_kg <= 99 THEN 4
        WHEN h.price_per_kg <= 124 THEN 5
        WHEN h.price_per_kg <= 149 THEN 6
        WHEN h.price_per_kg <= 199 THEN 7.5
        WHEN h.price_per_kg <= 249 THEN 10
        WHEN h.price_per_kg <= 299 THEN 12.5
        WHEN h.price_per_kg <= 349 THEN 15
        WHEN h.price_per_kg <= 399 THEN 17.5
        WHEN h.price_per_kg <= 449 THEN 20
        WHEN h.price_per_kg <= 500 THEN 22.5
        WHEN h.price_per_kg <= 749 THEN 25
        WHEN h.price_per_kg <= 999 THEN 35
        ELSE 50
      END AS comm
    FROM sales_histories h
    WHERE h.`Date` = '2026-11-30'
) c
WHERE NOT EXISTS (SELECT 1 FROM sales WHERE `Date` = '2026-11-30');

-- 3. Remove them from history: only rows that are in the backup, and only when sales now
--    holds the same number of 30 Nov rows (so nothing is removed if step 2 was skipped)
DELETE FROM sales_histories
WHERE `Date` = '2026-11-30'
  AND id IN (SELECT id FROM sales_histories_backup_20261130)
  AND (SELECT COUNT(*) FROM sales WHERE `Date` = '2026-11-30')
    = (SELECT COUNT(*) FROM sales_histories_backup_20261130 WHERE `Date` = '2026-11-30');

COMMIT;

-- 4. Result
SELECT supplier_code, COUNT(*) AS records, SUM(commission_amount * weight) AS commission,
       SUM(SupplierTotal) AS farmer_total, SUM(packs * CustomerPackCost) AS malu,
       SUM(SupplierTotal) + SUM(packs * CustomerPackCost) AS farmer_bill_total
FROM sales WHERE `Date` = '2026-11-30' GROUP BY supplier_code;
