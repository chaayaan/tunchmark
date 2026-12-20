-- Maintenance bill: Advance Paid, Services Included (numbered) and Quantity per service row
-- Run once (phpMyAdmin > SQL) on the tunchmark database.

-- 1) Advance paid (whole taka, stored like the other amounts)
ALTER TABLE machines_billing
  ADD COLUMN advance_paid DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER grand_total;

-- 2) Services Included, stored as numbered lines: "1. Yearly two physical services\n2. ..."
--    NULL = not set (the PDF then prints the default list); '' = no services included section
ALTER TABLE machines_billing
  ADD COLUMN services_included TEXT NULL AFTER payment_status;

-- Existing bills keep the 4 services they always printed
UPDATE machines_billing
   SET services_included = CONCAT_WS('\n',
         '1. Yearly two physical services',
         '2. Yearly one Calibration',
         '3. All time online service',
         '4. All kind of business support')
 WHERE services_included IS NULL;

-- 3) Quantity per service row (existing rows become 1, so their totals stay the same)
ALTER TABLE machines_billing_items
  ADD COLUMN quantity INT UNSIGNED NOT NULL DEFAULT 1 AFTER service;
