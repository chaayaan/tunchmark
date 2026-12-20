-- Service / Installation report: Amount Paid (stored and shown in the report list only; not printed on the PDF)
-- Whole taka, stored like the other amounts. NULL = not recorded.
ALTER TABLE machines_report
  ADD COLUMN amount_paid DECIMAL(12,2) NULL DEFAULT NULL AFTER engineer_name;
