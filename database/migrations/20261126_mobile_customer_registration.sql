-- Allow quick customer registration from the sales form without inventing a PAN.
-- Existing PAN values are preserved; only the column constraint changes.
ALTER TABLE customers MODIFY pan VARCHAR(10) NULL;
