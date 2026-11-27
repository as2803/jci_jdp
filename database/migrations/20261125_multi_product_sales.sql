-- Multi-product invoice migration for the existing JCI JDP database.
-- The application applies the equivalent idempotent migration at startup.
ALTER TABLE products
  ADD COLUMN unit_price DECIMAL(14,2) NOT NULL DEFAULT 0;

CREATE TABLE sales_invoices (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  invoice_number VARCHAR(50) NOT NULL UNIQUE,
  request_key CHAR(64) NULL UNIQUE,
  office_id BIGINT UNSIGNED NOT NULL,
  customer_id BIGINT UNSIGNED NOT NULL,
  invoice_date DATE NOT NULL,
  subtotal DECIMAL(14,2) NOT NULL DEFAULT 0,
  total_cgst DECIMAL(14,2) NOT NULL DEFAULT 0,
  total_sgst DECIMAL(14,2) NOT NULL DEFAULT 0,
  total_igst DECIMAL(14,2) NOT NULL DEFAULT 0,
  grand_total DECIMAL(14,2) NOT NULL DEFAULT 0,
  round_off DECIMAL(8,2) NOT NULL DEFAULT 0,
  net_payable DECIMAL(14,2) NOT NULL DEFAULT 0,
  remarks VARCHAR(500) NULL,
  created_by BIGINT UNSIGNED NOT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (office_id) REFERENCES offices(id),
  FOREIGN KEY (customer_id) REFERENCES customers(id),
  FOREIGN KEY (created_by) REFERENCES users(id),
  INDEX (office_id, invoice_date),
  INDEX (customer_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE sales_invoice_items (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  invoice_id BIGINT UNSIGNED NOT NULL,
  product_id BIGINT UNSIGNED NOT NULL,
  quantity DECIMAL(14,3) NOT NULL,
  unit_price DECIMAL(14,2) NOT NULL,
  gst_rate DECIMAL(5,2) NOT NULL,
  taxable_amount DECIMAL(14,2) NOT NULL,
  gst_amount DECIMAL(14,2) NOT NULL,
  cgst_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
  sgst_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
  igst_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
  total_amount DECIMAL(14,2) NOT NULL,
  FOREIGN KEY (invoice_id) REFERENCES sales_invoices(id) ON DELETE CASCADE,
  FOREIGN KEY (product_id) REFERENCES products(id),
  UNIQUE KEY (invoice_id, product_id),
  INDEX (product_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Retain every existing single-product sales record as a one-line invoice.
INSERT IGNORE INTO sales_invoices
  (invoice_number, office_id, customer_id, invoice_date, subtotal, total_cgst,
   total_sgst, total_igst, grand_total, round_off, net_payable, remarks, created_by, created_at)
SELECT s.invoice_no, s.office_id, s.customer_id, s.sale_date, s.taxable_amount,
       IF(COALESCE(c.state_name,'')<>'' AND BINARY UPPER(c.state_name)=BINARY UPPER(COALESCE(o.state_name,'')), ROUND(s.tax_amount/2,2), 0),
       IF(COALESCE(c.state_name,'')<>'' AND BINARY UPPER(c.state_name)=BINARY UPPER(COALESCE(o.state_name,'')), s.tax_amount-ROUND(s.tax_amount/2,2), 0),
       IF(COALESCE(c.state_name,'')<>'' AND BINARY UPPER(c.state_name)=BINARY UPPER(COALESCE(o.state_name,'')), 0, s.tax_amount),
       s.total_amount, ROUND(s.total_amount,0)-s.total_amount, ROUND(s.total_amount,0), s.notes, s.created_by, s.created_at
FROM sales_orders s JOIN customers c ON c.id=s.customer_id JOIN offices o ON o.id=s.office_id;

INSERT IGNORE INTO sales_invoice_items
  (invoice_id, product_id, quantity, unit_price, gst_rate, taxable_amount, gst_amount,
   cgst_amount, sgst_amount, igst_amount, total_amount)
SELECT i.id, s.product_id, s.quantity, s.unit_price, s.gst_rate, s.taxable_amount, s.tax_amount,
       IF(COALESCE(c.state_name,'')<>'' AND BINARY UPPER(c.state_name)=BINARY UPPER(COALESCE(o.state_name,'')), ROUND(s.tax_amount/2,2), 0),
       IF(COALESCE(c.state_name,'')<>'' AND BINARY UPPER(c.state_name)=BINARY UPPER(COALESCE(o.state_name,'')), s.tax_amount-ROUND(s.tax_amount/2,2), 0),
       IF(COALESCE(c.state_name,'')<>'' AND BINARY UPPER(c.state_name)=BINARY UPPER(COALESCE(o.state_name,'')), 0, s.tax_amount), s.total_amount
FROM sales_orders s JOIN customers c ON c.id=s.customer_id JOIN offices o ON o.id=s.office_id
JOIN sales_invoices i ON BINARY i.invoice_number=BINARY s.invoice_no;
