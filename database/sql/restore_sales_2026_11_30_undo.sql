-- Undo restore_sales_2026_11_30.sql: delete the moved '2026-11-30' rows from sales and put
-- the original rows (old figures, same ids) back into sales_histories. Run the whole file.

START TRANSACTION;

DELETE FROM sales WHERE `Date` = '2026-11-30';

INSERT INTO sales_histories
SELECT b.* FROM sales_histories_backup_20261130 b
WHERE NOT EXISTS (SELECT 1 FROM sales_histories h WHERE h.id = b.id);

COMMIT;

SELECT COUNT(*) AS back_in_history FROM sales_histories WHERE `Date` = '2026-11-30';
-- When everything is fine you can remove the backup: DROP TABLE sales_histories_backup_20261130;
