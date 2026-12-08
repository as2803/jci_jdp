<?php
declare(strict_types=1);

function ensure_column(PDO $pdo, string $table, string $column, string $definition): void
{
    $q = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?');
    $q->execute([$table, $column]);
    if (!(int)$q->fetchColumn()) {
        $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}");
    }
}

function migrate_app(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS office_types (
        code VARCHAR(20) PRIMARY KEY, name VARCHAR(100) NOT NULL UNIQUE,
        is_active BOOLEAN NOT NULL DEFAULT TRUE, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("INSERT IGNORE INTO office_types(code,name) VALUES('HO','Head Office'),('RO','Regional Office'),('DPC','DPC'),('SHOP','Shop')");
    $pdo->exec("UPDATE office_types SET name='JDP Shop' WHERE code='SHOP' AND name='Shop'");
    $officeTypeColumn=(string)$pdo->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='offices' AND COLUMN_NAME='type'")->fetchColumn();
    if(!str_starts_with(strtolower($officeTypeColumn),'varchar(')) $pdo->exec('ALTER TABLE offices MODIFY type VARCHAR(20) NOT NULL');
    ensure_column($pdo, 'offices', 'house_no', 'VARCHAR(80) NULL');
    ensure_column($pdo, 'offices', 'road_name', 'VARCHAR(180) NULL');
    ensure_column($pdo, 'offices', 'pincode', 'VARCHAR(6) NULL');
    ensure_column($pdo, 'offices', 'district_name', 'VARCHAR(100) NULL');
    ensure_column($pdo, 'offices', 'post_office', 'VARCHAR(150) NULL');
    ensure_column($pdo, 'offices', 'police_station', 'VARCHAR(150) NULL');
    // Shops are level 2 units. Older installs attached them below a DPC; move
    // them alongside their DPC's Regional Office when that parent is known.
    $pdo->exec("UPDATE offices shop JOIN offices dpc ON dpc.id=shop.region_id AND dpc.type='DPC' SET shop.region_id=dpc.region_id WHERE shop.type='SHOP' AND dpc.region_id IS NOT NULL");
    $pdo->exec("CREATE TABLE IF NOT EXISTS designations (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(100) NOT NULL UNIQUE,
        is_active BOOLEAN NOT NULL DEFAULT TRUE, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $designationSeed = $pdo->prepare('INSERT IGNORE INTO designations(name) VALUES(?)');
    foreach (['JA','JI','Accountant','DPCM','Assistant Manager','Regional Manager','Deputy Manager',
              'Manager','Senior Manager','Chief Manager','DGP','General Manager','Director (Finance)','Managing Director'] as $designation) {
        $designationSeed->execute([$designation]);
    }
    ensure_column($pdo, 'users', 'designation_id', 'BIGINT UNSIGNED NULL AFTER name');
    $designationFk=$pdo->query("SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='users' AND COLUMN_NAME='designation_id' AND REFERENCED_TABLE_NAME='designations'")->fetchColumn();
    if(!(int)$designationFk) $pdo->exec('ALTER TABLE users ADD CONSTRAINT fk_users_designation FOREIGN KEY(designation_id) REFERENCES designations(id)');
    $pdo->exec("CREATE TABLE IF NOT EXISTS departments (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(100) NOT NULL UNIQUE,
        is_active BOOLEAN NOT NULL DEFAULT TRUE, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    ensure_column($pdo, 'users', 'department_id', 'BIGINT UNSIGNED NULL AFTER designation_id');
    $departmentFk=$pdo->query("SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='users' AND COLUMN_NAME='department_id' AND REFERENCED_TABLE_NAME='departments'")->fetchColumn();
    if(!(int)$departmentFk) $pdo->exec('ALTER TABLE users ADD CONSTRAINT fk_users_department FOREIGN KEY(department_id) REFERENCES departments(id)');
    ensure_column($pdo, 'vendors', 'pan', 'VARCHAR(10) NULL AFTER gstin');
    ensure_column($pdo, 'vendors', 'msme_number', 'VARCHAR(30) NULL');
    ensure_column($pdo, 'vendors', 'bank_name', 'VARCHAR(120) NULL');
    ensure_column($pdo, 'vendors', 'bank_branch', 'VARCHAR(120) NULL');
    ensure_column($pdo, 'vendors', 'bank_account', 'VARCHAR(40) NULL');
    ensure_column($pdo, 'vendors', 'ifsc', 'VARCHAR(11) NULL');
    ensure_column($pdo, 'vendors', 'address', 'VARCHAR(255) NULL');
    ensure_column($pdo, 'vendors', 'state_name', 'VARCHAR(100) NULL');
    ensure_column($pdo, 'vendors', 'pincode', 'VARCHAR(10) NULL');
    ensure_column($pdo, 'vendors', 'district_name', 'VARCHAR(100) NULL');
    ensure_column($pdo, 'vendors', 'post_office', 'VARCHAR(150) NULL');
    ensure_column($pdo, 'vendors', 'police_station', 'VARCHAR(150) NULL');
    ensure_column($pdo, 'vendors', 'gstin_verification_status', "VARCHAR(20) NOT NULL DEFAULT 'not_verified'");
    ensure_column($pdo, 'vendors', 'gstin_verification_reference', 'VARCHAR(80) NULL');
    ensure_column($pdo, 'vendors', 'gstin_verified_at', 'DATETIME NULL');
    ensure_column($pdo, 'vendors', 'bank_verification_status', "VARCHAR(20) NOT NULL DEFAULT 'not_verified'");
    ensure_column($pdo, 'vendors', 'bank_verified_name', 'VARCHAR(180) NULL');
    ensure_column($pdo, 'vendors', 'bank_verification_reference', 'VARCHAR(80) NULL');
    ensure_column($pdo, 'vendors', 'bank_verified_at', 'DATETIME NULL');
    ensure_column($pdo, 'vendors', 'blacklisted', 'BOOLEAN NOT NULL DEFAULT FALSE');
    ensure_column($pdo, 'vendors', 'updated_at', 'TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP');
    ensure_column($pdo, 'requisitions', 'department_id', 'BIGINT UNSIGNED NULL');
    $departmentFk=$pdo->query("SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='requisitions' AND COLUMN_NAME='department_id' AND REFERENCED_TABLE_NAME='departments'")->fetchColumn();
    if(!(int)$departmentFk) $pdo->exec('ALTER TABLE requisitions ADD CONSTRAINT fk_requisition_department FOREIGN KEY(department_id) REFERENCES departments(id)');
ensure_column($pdo, 'requisitions', 'product_id', 'BIGINT UNSIGNED NULL');
    ensure_column($pdo, 'requisitions', 'required_date', 'DATE NULL');
    ensure_column($pdo, 'requisitions', 'approver_id', 'BIGINT UNSIGNED NULL');
    ensure_column($pdo, 'requisitions', 'approval_level', 'TINYINT UNSIGNED NOT NULL DEFAULT 1');
    ensure_column($pdo, 'requisitions', 'regional_approver_id', 'BIGINT UNSIGNED NULL');
    ensure_column($pdo, 'requisitions', 'head_approver_id', 'BIGINT UNSIGNED NULL');
    ensure_column($pdo, 'requisitions', 'previous_approval_rank', 'SMALLINT UNSIGNED NOT NULL DEFAULT 0');
    ensure_column($pdo, 'requisitions', 'receive_date', 'DATE NULL');
    ensure_column($pdo, 'requisitions', 'vendor_id', 'BIGINT UNSIGNED NULL');
    ensure_column($pdo, 'requisitions', 'vendor_invoice_number', 'VARCHAR(100) NULL');

    $pdo->exec("CREATE TABLE IF NOT EXISTS customers (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, customer_code VARCHAR(30) NOT NULL UNIQUE,
        name VARCHAR(180) NOT NULL, customer_type VARCHAR(40) NOT NULL DEFAULT 'Corporate',
        gstin VARCHAR(15) NULL UNIQUE, pan VARCHAR(10) NOT NULL, address VARCHAR(255) NULL,
        state_name VARCHAR(100) NULL, pincode VARCHAR(10) NULL, contact_person VARCHAR(120) NULL,
        email VARCHAR(190) NULL, phone VARCHAR(25) NULL, credit_limit DECIMAL(14,2) NOT NULL DEFAULT 0,
        credit_days SMALLINT UNSIGNED NOT NULL DEFAULT 0, risk_category VARCHAR(30) NOT NULL DEFAULT 'Normal',
        office_id BIGINT UNSIGNED NULL, active BOOLEAN NOT NULL DEFAULT TRUE,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        FOREIGN KEY(office_id) REFERENCES offices(id), INDEX(name), INDEX(state_name)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $panNullable=$pdo->query("SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='customers' AND COLUMN_NAME='pan'")->fetchColumn();
    if($panNullable==='NO') $pdo->exec('ALTER TABLE customers MODIFY pan VARCHAR(10) NULL');
    ensure_column($pdo, 'customers', 'district_name', 'VARCHAR(100) NULL AFTER state_name');
    ensure_column($pdo, 'customers', 'post_office', 'VARCHAR(150) NULL AFTER district_name');
    ensure_column($pdo, 'customers', 'police_station', 'VARCHAR(150) NULL AFTER post_office');
    foreach (['customers','vendors'] as $partyTable) {
        ensure_column($pdo,$partyTable,'onboarding_status',"ENUM('draft','submitted','verified','approved','active','rejected','suspended') NULL");
        ensure_column($pdo,$partyTable,'onboarding_maker_id','BIGINT UNSIGNED NULL');
        ensure_column($pdo,$partyTable,'onboarding_verified_by','BIGINT UNSIGNED NULL');
        ensure_column($pdo,$partyTable,'onboarding_approved_by','BIGINT UNSIGNED NULL');
        ensure_column($pdo,$partyTable,'onboarding_changed_at','DATETIME NULL');
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS vendor_compliance_documents (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, vendor_id BIGINT UNSIGNED NOT NULL,
        document_type ENUM('gst','pan','msme','iso','license') NOT NULL, reference_no VARCHAR(100) NOT NULL,
        description VARCHAR(250) NULL, issued_on DATE NULL, expires_on DATE NULL,
        previous_id BIGINT UNSIGNED NULL, superseded_at DATETIME NULL, uploaded_by BIGINT UNSIGNED NOT NULL,
        uploaded_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, mime_type ENUM('application/pdf','image/jpeg','image/png') NOT NULL,
        contents MEDIUMBLOB NOT NULL, content_sha256 CHAR(64) NOT NULL,
        FOREIGN KEY(vendor_id) REFERENCES vendors(id), FOREIGN KEY(previous_id) REFERENCES vendor_compliance_documents(id),
        FOREIGN KEY(uploaded_by) REFERENCES users(id), UNIQUE KEY(previous_id),
        INDEX(vendor_id,superseded_at), INDEX(superseded_at,expires_on)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS vendor_compliance_alerts (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, document_id BIGINT UNSIGNED NOT NULL, user_id BIGINT UNSIGNED NOT NULL,
        milestone ENUM('thirty_days','seven_days','today','expired') NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, read_at DATETIME NULL,
        FOREIGN KEY(document_id) REFERENCES vendor_compliance_documents(id), FOREIGN KEY(user_id) REFERENCES users(id),
        UNIQUE KEY(document_id,user_id,milestone), INDEX(user_id,read_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS party_history (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        kind ENUM('customers','vendors') NOT NULL, record_id BIGINT UNSIGNED NOT NULL,
        office_id BIGINT UNSIGNED NULL, actor_id BIGINT UNSIGNED NULL, action VARCHAR(30) NOT NULL,
        changes_json LONGTEXT NOT NULL, comment VARCHAR(500) NULL, created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        INDEX(kind,record_id,id), INDEX(office_id,created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS products (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, product_code VARCHAR(30) NULL, sku VARCHAR(40) NOT NULL UNIQUE,
        name VARCHAR(180) NOT NULL, category VARCHAR(80) NULL, hsn_code VARCHAR(12) NULL,
        unit VARCHAR(20) NOT NULL DEFAULT 'units', gst_rate DECIMAL(5,2) NOT NULL DEFAULT 0,
        description TEXT NULL, active BOOLEAN NOT NULL DEFAULT TRUE,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX(name), INDEX(category)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    ensure_column($pdo, 'products', 'product_code', 'VARCHAR(30) NULL AFTER id');
    ensure_column($pdo, 'products', 'length', 'DECIMAL(12,3) NULL AFTER unit');
    ensure_column($pdo, 'products', 'width', 'DECIMAL(12,3) NULL AFTER length');
    ensure_column($pdo, 'products', 'height', 'DECIMAL(12,3) NULL AFTER width');
    ensure_column($pdo, 'products', 'dimension_unit', "VARCHAR(10) NULL AFTER height");
    ensure_column($pdo, 'products', 'diameter', 'DECIMAL(12,3) NULL AFTER dimension_unit');
    ensure_column($pdo, 'products', 'thickness', 'DECIMAL(12,3) NULL AFTER diameter');
    ensure_column($pdo, 'products', 'thickness_unit', "VARCHAR(10) NULL AFTER thickness");
    ensure_column($pdo, 'products', 'gsm', 'DECIMAL(12,3) NULL AFTER thickness_unit');
    ensure_column($pdo, 'products', 'net_weight', 'DECIMAL(12,3) NULL AFTER gsm');
    ensure_column($pdo, 'products', 'weight_unit', "VARCHAR(10) NULL AFTER net_weight");
    $pdo->exec("UPDATE products SET product_code=CONCAT('JDP-P',LPAD(id,6,'0')) WHERE product_code IS NULL OR product_code=''");
    $index=$pdo->query("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='products' AND INDEX_NAME='uq_products_product_code'")->fetchColumn();
    if(!(int)$index) $pdo->exec('CREATE UNIQUE INDEX uq_products_product_code ON products(product_code)');
    ensure_column($pdo, 'products', 'unit_price', 'DECIMAL(14,2) NOT NULL DEFAULT 0');
    $pdo->exec("CREATE TABLE IF NOT EXISTS product_categories (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(80) NOT NULL UNIQUE,
        gst_rate DECIMAL(5,2) NOT NULL DEFAULT 0,
        active BOOLEAN NOT NULL DEFAULT TRUE, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    ensure_column($pdo, 'product_categories', 'gst_rate', 'DECIMAL(5,2) NOT NULL DEFAULT 0 AFTER name');
    $pdo->exec("INSERT IGNORE INTO product_categories(name)
        SELECT DISTINCT TRIM(category) FROM products WHERE category IS NOT NULL AND TRIM(category)<>''");
    $pdo->exec("UPDATE product_categories c SET c.gst_rate=COALESCE((SELECT p.gst_rate FROM products p WHERE p.category=c.name COLLATE utf8mb4_unicode_ci GROUP BY p.gst_rate ORDER BY COUNT(*) DESC,p.gst_rate DESC LIMIT 1),0) WHERE c.gst_rate=0");
    $pdo->exec('UPDATE products p JOIN product_categories c ON c.name COLLATE utf8mb4_unicode_ci=p.category SET p.gst_rate=c.gst_rate');
    $fk=$pdo->query("SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='requisitions' AND COLUMN_NAME='product_id' AND REFERENCED_TABLE_NAME='products'")->fetchColumn();
    if(!(int)$fk) $pdo->exec('ALTER TABLE requisitions ADD CONSTRAINT fk_requisition_product FOREIGN KEY(product_id) REFERENCES products(id)');
    $fk=$pdo->query("SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='requisitions' AND COLUMN_NAME='approver_id' AND REFERENCED_TABLE_NAME='users'")->fetchColumn();
    if(!(int)$fk) $pdo->exec('ALTER TABLE requisitions ADD CONSTRAINT fk_requisition_approver FOREIGN KEY(approver_id) REFERENCES users(id)');
    $pdo->exec("CREATE TABLE IF NOT EXISTS requisition_items (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, requisition_id BIGINT UNSIGNED NOT NULL,
        product_id BIGINT UNSIGNED NOT NULL, line_number SMALLINT UNSIGNED NOT NULL,
        quantity DECIMAL(14,3) NOT NULL, estimated_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
        unit_rate DECIMAL(14,2) NULL, received_quantity DECIMAL(14,3) NULL,
        received_rate DECIMAL(14,2) NULL,
        remarks VARCHAR(500) NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY(requisition_id) REFERENCES requisitions(id) ON DELETE CASCADE,
        FOREIGN KEY(product_id) REFERENCES products(id), UNIQUE KEY(requisition_id,line_number), INDEX(product_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    ensure_column($pdo, 'requisition_items', 'unit_rate', 'DECIMAL(14,2) NULL');
    ensure_column($pdo, 'requisition_items', 'received_quantity', 'DECIMAL(14,3) NULL');
    ensure_column($pdo, 'requisition_items', 'received_rate', 'DECIMAL(14,2) NULL');
    $pdo->exec("INSERT INTO requisition_items(requisition_id,product_id,line_number,quantity,estimated_amount)
        SELECT r.id,r.product_id,1,r.quantity,r.estimated_amount FROM requisitions r
        WHERE r.product_id IS NOT NULL AND NOT EXISTS(SELECT 1 FROM requisition_items ri WHERE ri.requisition_id=r.id)");
    $pdo->exec('UPDATE requisition_items SET unit_rate=estimated_amount WHERE unit_rate IS NULL');
    $pdo->exec("CREATE TABLE IF NOT EXISTS sales_quotations (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, quotation_number VARCHAR(40) NOT NULL UNIQUE,
        request_key CHAR(64) NOT NULL UNIQUE, office_id BIGINT UNSIGNED NOT NULL,
        created_by BIGINT UNSIGNED NOT NULL, quoted_on DATE NOT NULL, customer_id BIGINT UNSIGNED NOT NULL,
        customer_code VARCHAR(30) NOT NULL, customer_name VARCHAR(180) NOT NULL,
        valid_until DATE NOT NULL, notes VARCHAR(500) NULL, subtotal DECIMAL(14,2) NOT NULL,
        tax_amount DECIMAL(14,2) NOT NULL, total_amount DECIMAL(14,2) NOT NULL,
        status ENUM('draft','submitted','approved','returned') NOT NULL DEFAULT 'draft',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        FOREIGN KEY(office_id) REFERENCES offices(id), FOREIGN KEY(customer_id) REFERENCES customers(id),
        FOREIGN KEY(created_by) REFERENCES users(id), INDEX(office_id,status,id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS sales_quotation_items (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, quotation_id BIGINT UNSIGNED NOT NULL,
        line_number SMALLINT UNSIGNED NOT NULL, product_id BIGINT UNSIGNED NOT NULL,
        sku VARCHAR(40) NOT NULL, product_name VARCHAR(180) NOT NULL, unit VARCHAR(20) NOT NULL,
        quantity DECIMAL(14,3) NOT NULL, unit_price DECIMAL(14,2) NOT NULL, gst_rate DECIMAL(5,2) NOT NULL,
        taxable_amount DECIMAL(14,2) NOT NULL, tax_amount DECIMAL(14,2) NOT NULL, total_amount DECIMAL(14,2) NOT NULL,
        FOREIGN KEY(quotation_id) REFERENCES sales_quotations(id), FOREIGN KEY(product_id) REFERENCES products(id),
        UNIQUE KEY(quotation_id,line_number), UNIQUE KEY(quotation_id,product_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS sales_orders (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, invoice_no VARCHAR(35) NOT NULL UNIQUE,
        office_id BIGINT UNSIGNED NOT NULL, customer_id BIGINT UNSIGNED NOT NULL,
        product_id BIGINT UNSIGNED NOT NULL, created_by BIGINT UNSIGNED NOT NULL,
        quantity DECIMAL(14,3) NOT NULL, unit_price DECIMAL(14,2) NOT NULL,
        gst_rate DECIMAL(5,2) NOT NULL, taxable_amount DECIMAL(14,2) NOT NULL,
        tax_amount DECIMAL(14,2) NOT NULL, total_amount DECIMAL(14,2) NOT NULL,
        status ENUM('draft','confirmed','dispatched','cancelled') NOT NULL DEFAULT 'confirmed',
        sale_date DATE NOT NULL, notes VARCHAR(500) NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY(office_id) REFERENCES offices(id), FOREIGN KEY(customer_id) REFERENCES customers(id),
        FOREIGN KEY(product_id) REFERENCES products(id), FOREIGN KEY(created_by) REFERENCES users(id),
        INDEX(office_id,sale_date), INDEX(customer_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS product_stock (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, product_id BIGINT UNSIGNED NOT NULL,
        office_id BIGINT UNSIGNED NOT NULL, quantity DECIMAL(14,3) NOT NULL DEFAULT 0,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY(product_id,office_id), FOREIGN KEY(product_id) REFERENCES products(id),
        FOREIGN KEY(office_id) REFERENCES offices(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS stock_movements (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, product_id BIGINT UNSIGNED NOT NULL,
        office_id BIGINT UNSIGNED NOT NULL, movement_type ENUM('opening','receipt','sale','adjustment') NOT NULL,
        quantity_in DECIMAL(14,3) NOT NULL DEFAULT 0, quantity_out DECIMAL(14,3) NOT NULL DEFAULT 0,
        balance_after DECIMAL(14,3) NOT NULL, source_type VARCHAR(40) NOT NULL, source_id BIGINT UNSIGNED NULL,
        created_by BIGINT UNSIGNED NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY(product_id) REFERENCES products(id), FOREIGN KEY(office_id) REFERENCES offices(id),
        FOREIGN KEY(created_by) REFERENCES users(id), UNIQUE KEY uq_stock_source(source_type,source_id,product_id),
        INDEX(office_id,created_at), INDEX(product_id,created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("INSERT INTO stock_movements(product_id,office_id,movement_type,quantity_in,quantity_out,balance_after,source_type,source_id,created_at)
        SELECT s.product_id,s.office_id,'opening',s.quantity,0,s.quantity,'migration_opening',s.id,s.updated_at
        FROM product_stock s WHERE NOT EXISTS(SELECT 1 FROM stock_movements m WHERE m.product_id=s.product_id AND m.office_id=s.office_id)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS sales_invoices (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, invoice_number VARCHAR(50) NOT NULL UNIQUE,
        request_key CHAR(64) NULL UNIQUE, office_id BIGINT UNSIGNED NOT NULL, customer_id BIGINT UNSIGNED NOT NULL,
        invoice_date DATE NOT NULL, subtotal DECIMAL(14,2) NOT NULL DEFAULT 0,
        total_cgst DECIMAL(14,2) NOT NULL DEFAULT 0, total_sgst DECIMAL(14,2) NOT NULL DEFAULT 0,
        total_igst DECIMAL(14,2) NOT NULL DEFAULT 0, grand_total DECIMAL(14,2) NOT NULL DEFAULT 0,
        round_off DECIMAL(8,2) NOT NULL DEFAULT 0, net_payable DECIMAL(14,2) NOT NULL DEFAULT 0,
        remarks VARCHAR(500) NULL, created_by BIGINT UNSIGNED NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY(office_id) REFERENCES offices(id), FOREIGN KEY(customer_id) REFERENCES customers(id),
        FOREIGN KEY(created_by) REFERENCES users(id), INDEX(office_id,invoice_date), INDEX(customer_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    ensure_column($pdo,'sales_invoices','due_on','DATE NULL');
    $pdo->exec("CREATE TABLE IF NOT EXISTS sales_order_headers (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, order_number VARCHAR(40) NOT NULL UNIQUE,
        quotation_id BIGINT UNSIGNED NOT NULL UNIQUE, office_id BIGINT UNSIGNED NOT NULL, customer_id BIGINT UNSIGNED NOT NULL,
        created_by BIGINT UNSIGNED NOT NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        status ENUM('pending','confirmed','dispatched','invoiced','cancelled') NOT NULL DEFAULT 'pending',
        delivery_on DATE NOT NULL, net_payable DECIMAL(14,2) NOT NULL,
        confirmed_by BIGINT UNSIGNED NULL, confirmed_on DATE NULL, dispatched_by BIGINT UNSIGNED NULL,
        dispatched_on DATE NULL, dispatch_vehicle VARCHAR(100) NULL, intra_state BOOLEAN NULL,
        invoice_id BIGINT UNSIGNED NULL UNIQUE, cancel_reason VARCHAR(500) NULL,
        FOREIGN KEY(quotation_id) REFERENCES sales_quotations(id), FOREIGN KEY(office_id) REFERENCES offices(id),
        FOREIGN KEY(customer_id) REFERENCES customers(id), FOREIGN KEY(created_by) REFERENCES users(id),
        FOREIGN KEY(confirmed_by) REFERENCES users(id), FOREIGN KEY(dispatched_by) REFERENCES users(id),
        FOREIGN KEY(invoice_id) REFERENCES sales_invoices(id), INDEX(customer_id,status), INDEX(office_id,status,id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS sales_order_deliveries (
        order_id BIGINT UNSIGNED PRIMARY KEY, delivered_on DATE NOT NULL,
        received_by VARCHAR(120) NOT NULL, reference VARCHAR(150) NOT NULL,
        document_mime VARCHAR(30) NULL, document MEDIUMBLOB NULL, document_hash CHAR(64) NULL,
        recorded_by BIGINT UNSIGNED NOT NULL, recorded_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
        FOREIGN KEY(order_id) REFERENCES sales_order_headers(id), FOREIGN KEY(recorded_by) REFERENCES users(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS finance_receipts (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, receipt_number VARCHAR(45) NOT NULL UNIQUE,
        request_key CHAR(64) NOT NULL UNIQUE, office_id BIGINT UNSIGNED NOT NULL, customer_id BIGINT UNSIGNED NOT NULL,
        received_on DATE NOT NULL, payment_method ENUM('bank','upi','cheque','cash','card') NOT NULL,
        external_reference VARCHAR(100) NULL, amount DECIMAL(14,2) NOT NULL, notes VARCHAR(500) NULL,
        created_by BIGINT UNSIGNED NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY(office_id) REFERENCES offices(id), FOREIGN KEY(customer_id) REFERENCES customers(id),
        FOREIGN KEY(created_by) REFERENCES users(id), INDEX(office_id,received_on), INDEX(received_on),
        INDEX(office_id,payment_method,external_reference)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS finance_payment_allocations (
        receipt_id BIGINT UNSIGNED NOT NULL, invoice_id BIGINT UNSIGNED NOT NULL, amount DECIMAL(14,2) NOT NULL,
        PRIMARY KEY(receipt_id,invoice_id), FOREIGN KEY(receipt_id) REFERENCES finance_receipts(id),
        FOREIGN KEY(invoice_id) REFERENCES sales_invoices(id), INDEX(invoice_id,receipt_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS finance_payment_reversals (
        receipt_id BIGINT UNSIGNED PRIMARY KEY, reversed_on DATE NOT NULL,
        reversed_by BIGINT UNSIGNED NOT NULL, reason VARCHAR(500) NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY(receipt_id) REFERENCES finance_receipts(id), FOREIGN KEY(reversed_by) REFERENCES users(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS finance_refunds (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, refund_number VARCHAR(40) NOT NULL UNIQUE, request_key CHAR(64) NOT NULL UNIQUE,
        invoice_id BIGINT UNSIGNED NOT NULL, office_id BIGINT UNSIGNED NOT NULL, amount DECIMAL(14,2) NOT NULL,
        payment_method ENUM('bank','upi','cheque','cash','card') NOT NULL,
        status ENUM('requested','approved','paid','rejected','withdrawn') NOT NULL DEFAULT 'requested',
        request_reason VARCHAR(500) NOT NULL, created_by BIGINT UNSIGNED NOT NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        decided_by BIGINT UNSIGNED NULL, decided_at DATETIME NULL, decision_reason VARCHAR(500) NULL,
        paid_by BIGINT UNSIGNED NULL, paid_on DATE NULL, paid_at DATETIME NULL, payout_reference VARCHAR(100) NULL,
        reversed_by BIGINT UNSIGNED NULL, reversed_on DATE NULL, reversed_at DATETIME NULL, reversal_reason VARCHAR(500) NULL,
        UNIQUE KEY uq_refund_payout_reference(office_id,payment_method,payout_reference),
        INDEX(invoice_id,status,paid_on), INDEX(office_id,status,id),
        FOREIGN KEY(invoice_id) REFERENCES sales_invoices(id), FOREIGN KEY(office_id) REFERENCES offices(id),
        FOREIGN KEY(created_by) REFERENCES users(id), FOREIGN KEY(decided_by) REFERENCES users(id),
        FOREIGN KEY(paid_by) REFERENCES users(id), FOREIGN KEY(reversed_by) REFERENCES users(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS finance_credit_allocations (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, allocation_number VARCHAR(40) NOT NULL UNIQUE,
        request_key CHAR(64) NOT NULL UNIQUE, source_invoice_id BIGINT UNSIGNED NOT NULL, target_invoice_id BIGINT UNSIGNED NOT NULL,
        amount DECIMAL(14,2) NOT NULL, applied_on DATE NOT NULL, created_by BIGINT UNSIGNED NOT NULL, notes VARCHAR(500) NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, reversed_on DATE NULL, reversed_at DATETIME NULL,
        reversed_by BIGINT UNSIGNED NULL, reversal_reason VARCHAR(500) NULL,
        INDEX(source_invoice_id,applied_on), INDEX(target_invoice_id,applied_on),
        FOREIGN KEY(source_invoice_id) REFERENCES sales_invoices(id), FOREIGN KEY(target_invoice_id) REFERENCES sales_invoices(id),
        FOREIGN KEY(created_by) REFERENCES users(id), FOREIGN KEY(reversed_by) REFERENCES users(id),
        CHECK(amount>0), CHECK(source_invoice_id<>target_invoice_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS finance_writeoffs (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, writeoff_number VARCHAR(40) NOT NULL UNIQUE,
        request_key CHAR(64) NOT NULL UNIQUE, invoice_id BIGINT UNSIGNED NOT NULL,
        amount DECIMAL(14,2) NOT NULL, approval_basis DECIMAL(14,2) NOT NULL, approval_role_id BIGINT UNSIGNED NOT NULL,
        status ENUM('requested','posted','rejected','withdrawn') NOT NULL DEFAULT 'requested',
        request_reason VARCHAR(500) NOT NULL, created_by BIGINT UNSIGNED NOT NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        posted_on DATE NULL, decided_at DATETIME NULL, decided_by BIGINT UNSIGNED NULL, decision_reason VARCHAR(500) NULL,
        reversed_on DATE NULL, reversed_at DATETIME NULL, reversed_by BIGINT UNSIGNED NULL, reversal_reason VARCHAR(500) NULL,
        open_invoice_id BIGINT UNSIGNED AS (CASE WHEN status='requested' THEN invoice_id ELSE NULL END) STORED,
        UNIQUE KEY uq_invoice_open_writeoff(open_invoice_id), INDEX(invoice_id,status,posted_on), INDEX(approval_role_id,status),
        FOREIGN KEY(invoice_id) REFERENCES sales_invoices(id), FOREIGN KEY(approval_role_id) REFERENCES roles(id),
        FOREIGN KEY(created_by) REFERENCES users(id), FOREIGN KEY(decided_by) REFERENCES users(id),
        FOREIGN KEY(reversed_by) REFERENCES users(id), CHECK(amount>0), CHECK(approval_basis>=amount)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS customer_credit_controls (
        customer_id BIGINT UNSIGNED PRIMARY KEY, enforce_limit BOOLEAN NOT NULL DEFAULT FALSE,
        manual_hold BOOLEAN NOT NULL DEFAULT FALSE, hold_reason VARCHAR(500) NULL,
        reconciled_by BIGINT UNSIGNED NULL, reconciled_at DATETIME NULL,
        updated_by BIGINT UNSIGNED NOT NULL, updated_at DATETIME NOT NULL,
        FOREIGN KEY(customer_id) REFERENCES customers(id), FOREIGN KEY(reconciled_by) REFERENCES users(id),
        FOREIGN KEY(updated_by) REFERENCES users(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS customer_credit_requests (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, request_key CHAR(64) NOT NULL UNIQUE,
        customer_id BIGINT UNSIGNED NOT NULL, office_id BIGINT UNSIGNED NULL, requested_by BIGINT UNSIGNED NOT NULL,
        status ENUM('submitted','evaluated','approved','rejected','withdrawn') NOT NULL DEFAULT 'submitted',
        previous_limit DECIMAL(14,2) NOT NULL, previous_days SMALLINT UNSIGNED NOT NULL, previous_risk VARCHAR(30) NOT NULL,
        proposed_limit DECIMAL(14,2) NOT NULL, proposed_days SMALLINT UNSIGNED NOT NULL, proposed_risk VARCHAR(30) NOT NULL,
        request_reason VARCHAR(500) NOT NULL, required_role VARCHAR(60) NOT NULL, required_role_id BIGINT UNSIGNED NULL,
        evaluated_by BIGINT UNSIGNED NULL, evaluated_at DATETIME NULL, reviewed_risk VARCHAR(30) NULL,
        evaluation_note VARCHAR(500) NULL, evaluation_exposure DECIMAL(24,2) NULL,
        decided_by BIGINT UNSIGNED NULL, decided_at DATETIME NULL, decision_note VARCHAR(500) NULL, decision_exposure DECIMAL(24,2) NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        open_customer_id BIGINT UNSIGNED AS (CASE WHEN status IN ('submitted','evaluated') THEN customer_id ELSE NULL END) STORED,
        UNIQUE KEY uq_customer_credit_open(open_customer_id), INDEX(customer_id,status), INDEX(status,required_role,id),
        INDEX(requested_by,id), FOREIGN KEY(customer_id) REFERENCES customers(id),
        FOREIGN KEY(requested_by) REFERENCES users(id), FOREIGN KEY(evaluated_by) REFERENCES users(id),
        FOREIGN KEY(decided_by) REFERENCES users(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    ensure_column($pdo,'customer_credit_requests','required_role_id','BIGINT UNSIGNED NULL');
    $roleColumn=$pdo->query("SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
                              AND TABLE_NAME='customer_credit_requests' AND COLUMN_NAME='required_role'")->fetchColumn();
    if ($roleColumn==='enum') { $pdo->exec('ALTER TABLE customer_credit_requests MODIFY required_role VARCHAR(60) NOT NULL'); }
    $pdo->exec("CREATE TABLE IF NOT EXISTS sales_invoice_items (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, invoice_id BIGINT UNSIGNED NOT NULL,
        product_id BIGINT UNSIGNED NOT NULL, quantity DECIMAL(14,3) NOT NULL,
        unit_price DECIMAL(14,2) NOT NULL, gst_rate DECIMAL(5,2) NOT NULL,
        taxable_amount DECIMAL(14,2) NOT NULL, gst_amount DECIMAL(14,2) NOT NULL,
        cgst_amount DECIMAL(14,2) NOT NULL DEFAULT 0, sgst_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
        igst_amount DECIMAL(14,2) NOT NULL DEFAULT 0, total_amount DECIMAL(14,2) NOT NULL,
        FOREIGN KEY(invoice_id) REFERENCES sales_invoices(id) ON DELETE CASCADE,
        FOREIGN KEY(product_id) REFERENCES products(id), UNIQUE KEY(invoice_id,product_id), INDEX(product_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS gst_seller_profiles (
        office_id BIGINT UNSIGNED PRIMARY KEY,
        gstin CHAR(15) NOT NULL,
        legal_name VARCHAR(100) NOT NULL,
        address1 VARCHAR(100) NOT NULL,
        address2 VARCHAR(100) NULL,
        locality VARCHAR(50) NOT NULL,
        pin CHAR(6) NOT NULL,
        updated_by BIGINT UNSIGNED NOT NULL,
        updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
        FOREIGN KEY (office_id) REFERENCES offices(id),
        FOREIGN KEY (updated_by) REFERENCES users(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS gst_invoice_preparations (
        invoice_id BIGINT UNSIGNED PRIMARY KEY,
        seller_gstin CHAR(15) NOT NULL,
        fiscal_year_start SMALLINT UNSIGNED NOT NULL,
        document_number VARCHAR(16) NOT NULL,
        payload_json JSON NOT NULL,
        prepared_by BIGINT UNSIGNED NOT NULL,
        prepared_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
        UNIQUE KEY gst_invoice_document_identity (seller_gstin,fiscal_year_start,document_number),
        FOREIGN KEY (invoice_id) REFERENCES sales_invoices(id),
        FOREIGN KEY (prepared_by) REFERENCES users(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS sales_returns (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, return_number VARCHAR(40) NOT NULL UNIQUE,
        request_key CHAR(64) NOT NULL UNIQUE, invoice_id BIGINT UNSIGNED NOT NULL, created_by BIGINT UNSIGNED NOT NULL,
        status ENUM('requested','inspected','posted','rejected','withdrawn') NOT NULL DEFAULT 'requested',
        reason VARCHAR(500) NOT NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        inspected_by BIGINT UNSIGNED NULL, inspected_at DATETIME NULL, inspection_note VARCHAR(500) NULL,
        decided_by BIGINT UNSIGNED NULL, decided_at DATETIME NULL, decision_note VARCHAR(500) NULL,
        credit_note_number VARCHAR(40) NULL UNIQUE, posted_on DATE NULL, net_credit DECIMAL(14,2) NOT NULL DEFAULT 0,
        INDEX(invoice_id,status,posted_on), FOREIGN KEY(invoice_id) REFERENCES sales_invoices(id),
        FOREIGN KEY(created_by) REFERENCES users(id), FOREIGN KEY(inspected_by) REFERENCES users(id),
        FOREIGN KEY(decided_by) REFERENCES users(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS sales_return_items (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, return_id BIGINT UNSIGNED NOT NULL, invoice_item_id BIGINT UNSIGNED NOT NULL,
        quantity DECIMAL(14,3) NOT NULL, restock_quantity DECIMAL(14,3) NULL, taxable_credit DECIMAL(14,2) NULL,
        cgst_credit DECIMAL(14,2) NULL, sgst_credit DECIMAL(14,2) NULL, igst_credit DECIMAL(14,2) NULL, net_credit DECIMAL(14,2) NULL,
        UNIQUE KEY(return_id,invoice_item_id), FOREIGN KEY(return_id) REFERENCES sales_returns(id),
        FOREIGN KEY(invoice_item_id) REFERENCES sales_invoice_items(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    // Keep existing single-product sales accessible as one-line invoices.
    $pdo->exec("INSERT IGNORE INTO sales_invoices(invoice_number,office_id,customer_id,invoice_date,subtotal,total_cgst,total_sgst,total_igst,grand_total,round_off,net_payable,remarks,created_by,created_at)
        SELECT s.invoice_no,s.office_id,s.customer_id,s.sale_date,s.taxable_amount,
        IF(COALESCE(c.state_name,'')<>'' AND BINARY UPPER(c.state_name)=BINARY UPPER(COALESCE(o.state_name,'')),ROUND(s.tax_amount/2,2),0),
        IF(COALESCE(c.state_name,'')<>'' AND BINARY UPPER(c.state_name)=BINARY UPPER(COALESCE(o.state_name,'')),s.tax_amount-ROUND(s.tax_amount/2,2),0),
        IF(COALESCE(c.state_name,'')<>'' AND BINARY UPPER(c.state_name)=BINARY UPPER(COALESCE(o.state_name,'')),0,s.tax_amount),s.total_amount,
        ROUND(s.total_amount,0)-s.total_amount,ROUND(s.total_amount,0),s.notes,s.created_by,s.created_at
        FROM sales_orders s JOIN customers c ON c.id=s.customer_id JOIN offices o ON o.id=s.office_id");
    $pdo->exec("INSERT IGNORE INTO sales_invoice_items(invoice_id,product_id,quantity,unit_price,gst_rate,taxable_amount,gst_amount,cgst_amount,sgst_amount,igst_amount,total_amount)
        SELECT i.id,s.product_id,s.quantity,s.unit_price,s.gst_rate,s.taxable_amount,s.tax_amount,
        IF(COALESCE(c.state_name,'')<>'' AND BINARY UPPER(c.state_name)=BINARY UPPER(COALESCE(o.state_name,'')),ROUND(s.tax_amount/2,2),0),
        IF(COALESCE(c.state_name,'')<>'' AND BINARY UPPER(c.state_name)=BINARY UPPER(COALESCE(o.state_name,'')),s.tax_amount-ROUND(s.tax_amount/2,2),0),
        IF(COALESCE(c.state_name,'')<>'' AND BINARY UPPER(c.state_name)=BINARY UPPER(COALESCE(o.state_name,'')),0,s.tax_amount),s.total_amount
        FROM sales_orders s JOIN customers c ON c.id=s.customer_id JOIN offices o ON o.id=s.office_id JOIN sales_invoices i ON BINARY i.invoice_number=BINARY s.invoice_no");
    $pdo->exec("CREATE TABLE IF NOT EXISTS password_resets (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id BIGINT UNSIGNED NOT NULL,
        token_hash CHAR(64) NOT NULL UNIQUE, expires_at DATETIME NOT NULL, used_at DATETIME NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    ensure_column($pdo, 'password_resets', 'delivery_failed_at', 'DATETIME NULL');

    $pdo->exec("CREATE TABLE IF NOT EXISTS procurement_rules (
        id TINYINT UNSIGNED PRIMARY KEY, competitive_threshold DECIMAL(14,2) NOT NULL DEFAULT 0,
        minimum_quotes SMALLINT UNSIGNED NOT NULL DEFAULT 3, updated_by BIGINT UNSIGNED NULL,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        FOREIGN KEY(updated_by) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("INSERT IGNORE INTO procurement_rules(id,competitive_threshold,minimum_quotes) VALUES(1,0,3)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS procurement_budgets (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, office_id BIGINT UNSIGNED NOT NULL,
        budget_year SMALLINT UNSIGNED NOT NULL, approved_amount DECIMAL(14,2) NOT NULL,
        updated_by BIGINT UNSIGNED NULL, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY(office_id,budget_year), FOREIGN KEY(office_id) REFERENCES offices(id),
        FOREIGN KEY(updated_by) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");    $pdo->exec("INSERT IGNORE INTO roles(code,name) VALUES('PROCUREMENT_HEAD','Procurement Head'),('DIRECTOR','Director'),('QC_OFFICER','Quality Control Officer'),('FINANCE_OFFICER','Finance Officer'),('FINANCE_MANAGER','Finance Manager'),('FINANCE_HEAD','Finance Head'),('TENDER_COORDINATOR','Tender Coordinator'),('SALES_MANAGER','Sales Manager'),('SALES_HEAD','Sales Head')");    $pdo->exec("CREATE TABLE IF NOT EXISTS procurement_approval_limits (
        role_id BIGINT UNSIGNED PRIMARY KEY, max_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
        updated_by BIGINT UNSIGNED NULL, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        FOREIGN KEY(role_id) REFERENCES roles(id) ON DELETE CASCADE,
        FOREIGN KEY(updated_by) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("INSERT IGNORE INTO procurement_approval_limits(role_id,max_amount)
        SELECT id,0 FROM roles WHERE code IN ('ADMIN','HO_MANAGER','RO_MANAGER','APPROVER','DPC_OFFICER','PROCUREMENT_HEAD','DIRECTOR')");
    $pdo->exec("UPDATE procurement_approval_limits l JOIN roles r ON r.id=l.role_id SET l.max_amount=CASE r.code WHEN 'ADMIN' THEN 999999999999.99 WHEN 'DPC_OFFICER' THEN 100000 WHEN 'RO_MANAGER' THEN 500000 WHEN 'PROCUREMENT_HEAD' THEN 2500000 WHEN 'DIRECTOR' THEN 999999999999.99 ELSE l.max_amount END WHERE l.max_amount=0 AND l.updated_by IS NULL AND r.code IN ('ADMIN','DPC_OFFICER','RO_MANAGER','PROCUREMENT_HEAD','DIRECTOR')");    $pdo->exec("CREATE TABLE IF NOT EXISTS rfqs (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, rfq_number VARCHAR(40) NOT NULL UNIQUE,
        requisition_id BIGINT UNSIGNED NOT NULL UNIQUE, office_id BIGINT UNSIGNED NOT NULL,
        issue_date DATE NOT NULL, response_due_date DATE NOT NULL, terms TEXT NULL,
        status ENUM('issued','closed','awarded','cancelled') NOT NULL DEFAULT 'issued',
        created_by BIGINT UNSIGNED NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        FOREIGN KEY(requisition_id) REFERENCES requisitions(id), FOREIGN KEY(office_id) REFERENCES offices(id),
        FOREIGN KEY(created_by) REFERENCES users(id), INDEX(office_id,status,response_due_date)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    ensure_column($pdo,'rfqs','is_tender','BOOLEAN NOT NULL DEFAULT FALSE');
    ensure_column($pdo,'rfqs','is_open','BOOLEAN NOT NULL DEFAULT FALSE');
    ensure_column($pdo,'rfqs','opened_at','DATETIME NULL');
    ensure_column($pdo,'rfqs','opened_by','BIGINT UNSIGNED NULL');
    $pdo->exec("CREATE TABLE IF NOT EXISTS rfq_vendors (
        rfq_id BIGINT UNSIGNED NOT NULL, vendor_id BIGINT UNSIGNED NOT NULL,
        invitation_status ENUM('invited','responded','declined') NOT NULL DEFAULT 'invited',
        invited_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY(rfq_id,vendor_id), FOREIGN KEY(rfq_id) REFERENCES rfqs(id) ON DELETE CASCADE,
        FOREIGN KEY(vendor_id) REFERENCES vendors(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS rfq_vendor_portal_tokens (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, rfq_id BIGINT UNSIGNED NOT NULL,
        vendor_id BIGINT UNSIGNED NOT NULL, token_hash CHAR(64) NOT NULL UNIQUE,
        expires_at DATETIME NOT NULL, used_at DATETIME NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY(rfq_id,vendor_id), FOREIGN KEY(rfq_id,vendor_id) REFERENCES rfq_vendors(rfq_id,vendor_id) ON DELETE CASCADE,
        INDEX(expires_at,used_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");    $pdo->exec("CREATE TABLE IF NOT EXISTS supplier_quotations (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, rfq_id BIGINT UNSIGNED NOT NULL,
        vendor_id BIGINT UNSIGNED NOT NULL, vendor_reference VARCHAR(100) NOT NULL,
        quote_date DATE NOT NULL, valid_until DATE NULL, delivery_days SMALLINT UNSIGNED NULL,
        payment_terms VARCHAR(500) NULL, evaluation_score DECIMAL(5,2) NULL,
        status ENUM('submitted','selected','not_selected','withdrawn') NOT NULL DEFAULT 'submitted',
        submitted_by BIGINT UNSIGNED NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY(rfq_id,vendor_id), FOREIGN KEY(rfq_id,vendor_id) REFERENCES rfq_vendors(rfq_id,vendor_id),
        FOREIGN KEY(submitted_by) REFERENCES users(id), INDEX(rfq_id,status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS supplier_quotation_items (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, quotation_id BIGINT UNSIGNED NOT NULL,
        requisition_item_id BIGINT UNSIGNED NOT NULL, unit_price DECIMAL(14,2) NOT NULL,
        gst_rate DECIMAL(5,2) NOT NULL DEFAULT 0, remarks VARCHAR(500) NULL,
        UNIQUE KEY(quotation_id,requisition_item_id),
        FOREIGN KEY(quotation_id) REFERENCES supplier_quotations(id) ON DELETE CASCADE,
        FOREIGN KEY(requisition_item_id) REFERENCES requisition_items(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS rfq_public_responses (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, rfq_id BIGINT UNSIGNED NOT NULL,
        supplier_name VARCHAR(150) NOT NULL, contact_email VARCHAR(190) NOT NULL,
        gstin VARCHAR(15) NULL, vendor_reference VARCHAR(100) NOT NULL, quote_payload JSON NOT NULL,
        quotation_id BIGINT UNSIGNED NULL, received_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY(rfq_id,contact_email,vendor_reference),
        FOREIGN KEY(rfq_id) REFERENCES rfqs(id) ON DELETE CASCADE,
        FOREIGN KEY(quotation_id) REFERENCES supplier_quotations(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS purchase_orders (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, po_number VARCHAR(40) NOT NULL UNIQUE,
        requisition_id BIGINT UNSIGNED NOT NULL UNIQUE, quotation_id BIGINT UNSIGNED NOT NULL UNIQUE,
        vendor_id BIGINT UNSIGNED NOT NULL, office_id BIGINT UNSIGNED NOT NULL,
        order_date DATE NOT NULL, delivery_date DATE NULL, payment_terms VARCHAR(500) NULL,
        subtotal DECIMAL(14,2) NOT NULL, tax_amount DECIMAL(14,2) NOT NULL, total_amount DECIMAL(14,2) NOT NULL,
        status ENUM('draft','submitted','approved','released','rejected','cancelled') NOT NULL DEFAULT 'draft',
        approver_id BIGINT UNSIGNED NULL, created_by BIGINT UNSIGNED NOT NULL,
        approved_by BIGINT UNSIGNED NULL, approved_at DATETIME NULL, released_by BIGINT UNSIGNED NULL, released_at DATETIME NULL,
        revision SMALLINT UNSIGNED NOT NULL DEFAULT 1, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        FOREIGN KEY(requisition_id) REFERENCES requisitions(id), FOREIGN KEY(quotation_id) REFERENCES supplier_quotations(id),
        FOREIGN KEY(vendor_id) REFERENCES vendors(id), FOREIGN KEY(office_id) REFERENCES offices(id),
        FOREIGN KEY(approver_id) REFERENCES users(id), FOREIGN KEY(created_by) REFERENCES users(id),
        FOREIGN KEY(approved_by) REFERENCES users(id), FOREIGN KEY(released_by) REFERENCES users(id), INDEX(office_id,status,order_date)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS purchase_order_supplier_acknowledgements (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, purchase_order_id BIGINT UNSIGNED NOT NULL UNIQUE,
        token_hash CHAR(64) NOT NULL UNIQUE, expires_at DATETIME NOT NULL,
        status ENUM('pending','accepted','declined') NOT NULL DEFAULT 'pending',
        response_comment VARCHAR(500) NULL, responded_at DATETIME NULL,
        sent_at DATETIME NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY(purchase_order_id) REFERENCES purchase_orders(id) ON DELETE CASCADE,
        INDEX(expires_at,status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");    $pdo->exec("CREATE TABLE IF NOT EXISTS purchase_order_items (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, purchase_order_id BIGINT UNSIGNED NOT NULL,
        product_id BIGINT UNSIGNED NOT NULL, line_number SMALLINT UNSIGNED NOT NULL,
        quantity DECIMAL(14,3) NOT NULL, unit_price DECIMAL(14,2) NOT NULL, gst_rate DECIMAL(5,2) NOT NULL,
        taxable_amount DECIMAL(14,2) NOT NULL, gst_amount DECIMAL(14,2) NOT NULL, total_amount DECIMAL(14,2) NOT NULL,
        UNIQUE KEY(purchase_order_id,line_number), FOREIGN KEY(purchase_order_id) REFERENCES purchase_orders(id) ON DELETE CASCADE,
        FOREIGN KEY(product_id) REFERENCES products(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS procurement_emails (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        kind ENUM('rfq_invitation','po_release','po_cancellation') NOT NULL,
        source_id BIGINT UNSIGNED NOT NULL, vendor_id BIGINT UNSIGNED NOT NULL,
        revision SMALLINT UNSIGNED NOT NULL DEFAULT 0, reason VARCHAR(500) NULL,
        status ENUM('pending','sent','failed','skipped') NOT NULL DEFAULT 'pending',
        attempts TINYINT UNSIGNED NOT NULL DEFAULT 0, send_cycle INT UNSIGNED NOT NULL DEFAULT 1,
        next_attempt_at DATETIME NULL, sent_at DATETIME NULL, last_error VARCHAR(255) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY procurement_email_notice(kind,source_id,vendor_id,revision),
        KEY procurement_email_due(status,next_attempt_at,id),
        FOREIGN KEY(vendor_id) REFERENCES vendors(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS procurement_delegations (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, delegator_id BIGINT UNSIGNED NOT NULL,
        delegatee_id BIGINT UNSIGNED NOT NULL, start_date DATE NOT NULL, end_date DATE NOT NULL,
        reason VARCHAR(500) NOT NULL, status ENUM('pending','approved','rejected','revoked','expired') NOT NULL DEFAULT 'pending',
        created_by BIGINT UNSIGNED NOT NULL, approved_by BIGINT UNSIGNED NULL, decided_at DATETIME NULL,
        decision_comment VARCHAR(500) NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        FOREIGN KEY(delegator_id) REFERENCES users(id), FOREIGN KEY(delegatee_id) REFERENCES users(id),
        FOREIGN KEY(created_by) REFERENCES users(id), FOREIGN KEY(approved_by) REFERENCES users(id),
        INDEX(delegatee_id,status,start_date,end_date), INDEX(delegator_id,status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");    $pdo->exec("CREATE TABLE IF NOT EXISTS inventory_adjustments (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, product_id BIGINT UNSIGNED NOT NULL,
        office_id BIGINT UNSIGNED NOT NULL, quantity_delta DECIMAL(14,3) NOT NULL,
        reason VARCHAR(500) NOT NULL, status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
        requested_by BIGINT UNSIGNED NOT NULL, decided_by BIGINT UNSIGNED NULL,
        decision_comment VARCHAR(500) NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        decided_at DATETIME NULL, FOREIGN KEY(product_id) REFERENCES products(id),
        FOREIGN KEY(office_id) REFERENCES offices(id), FOREIGN KEY(requested_by) REFERENCES users(id),
        FOREIGN KEY(decided_by) REFERENCES users(id), INDEX(office_id,status,created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS inventory_verifications (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, product_id BIGINT UNSIGNED NOT NULL,
        office_id BIGINT UNSIGNED NOT NULL, system_quantity DECIMAL(14,3) NOT NULL,
        counted_quantity DECIMAL(14,3) NOT NULL, variance DECIMAL(14,3) NOT NULL,
        reason VARCHAR(500) NOT NULL, status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
        requested_by BIGINT UNSIGNED NOT NULL, decided_by BIGINT UNSIGNED NULL,
        decision_comment VARCHAR(500) NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        decided_at DATETIME NULL, FOREIGN KEY(product_id) REFERENCES products(id),
        FOREIGN KEY(office_id) REFERENCES offices(id), FOREIGN KEY(requested_by) REFERENCES users(id),
        FOREIGN KEY(decided_by) REFERENCES users(id), INDEX(office_id,status,created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE INDEX IF NOT EXISTS inventory_stock_movement_snapshot ON stock_movements(product_id,office_id,id)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS inventory_cycle_counts (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        office_id BIGINT UNSIGNED NOT NULL,
        name VARCHAR(120) NOT NULL,
        due_on DATE NOT NULL,
        status ENUM('scheduled','counting','submitted','approved') NOT NULL DEFAULT 'scheduled',
        scheduled_by BIGINT UNSIGNED NOT NULL,
        counted_by BIGINT UNSIGNED NULL,
        reviewed_by BIGINT UNSIGNED NULL,
        started_at DATETIME NULL,
        submitted_at DATETIME(6) NULL,
        reviewed_at DATETIME NULL,
        review_comment VARCHAR(500) NULL,
        request_key CHAR(64) NOT NULL UNIQUE,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (office_id) REFERENCES offices(id),
        FOREIGN KEY (scheduled_by) REFERENCES users(id),
        FOREIGN KEY (counted_by) REFERENCES users(id),
        FOREIGN KEY (reviewed_by) REFERENCES users(id),
        INDEX inventory_cycle_counts_due (office_id,status,due_on)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS inventory_cycle_count_lines (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        cycle_count_id BIGINT UNSIGNED NOT NULL,
        product_id BIGINT UNSIGNED NOT NULL,
        book_quantity DECIMAL(14,3) NULL,
        snapshot_movement_id BIGINT UNSIGNED NULL,
        counted_quantity DECIMAL(14,3) NULL,
        verification_id BIGINT UNSIGNED NULL UNIQUE,
        FOREIGN KEY (cycle_count_id) REFERENCES inventory_cycle_counts(id),
        FOREIGN KEY (product_id) REFERENCES products(id),
        FOREIGN KEY (verification_id) REFERENCES inventory_verifications(id),
        UNIQUE KEY inventory_cycle_count_product (cycle_count_id,product_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS inventory_transfers (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, transfer_number VARCHAR(40) NOT NULL UNIQUE,
        product_id BIGINT UNSIGNED NOT NULL, source_office_id BIGINT UNSIGNED NOT NULL,
        destination_office_id BIGINT UNSIGNED NOT NULL, quantity DECIMAL(14,3) NOT NULL,
        received_quantity DECIMAL(14,3) NULL, reason VARCHAR(500) NOT NULL,
        status ENUM('requested','approved','rejected','dispatched','received') NOT NULL DEFAULT 'requested',
        requested_by BIGINT UNSIGNED NOT NULL, approved_by BIGINT UNSIGNED NULL,
        dispatched_by BIGINT UNSIGNED NULL, received_by BIGINT UNSIGNED NULL,
        approval_comment VARCHAR(500) NULL, receipt_comment VARCHAR(500) NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, approved_at DATETIME NULL,
        dispatched_at DATETIME NULL, received_at DATETIME NULL,
        FOREIGN KEY(product_id) REFERENCES products(id), FOREIGN KEY(source_office_id) REFERENCES offices(id),
        FOREIGN KEY(destination_office_id) REFERENCES offices(id), FOREIGN KEY(requested_by) REFERENCES users(id),
        FOREIGN KEY(approved_by) REFERENCES users(id), FOREIGN KEY(dispatched_by) REFERENCES users(id),
        FOREIGN KEY(received_by) REFERENCES users(id), INDEX(source_office_id,status,created_at),
        INDEX(destination_office_id,status,created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");    $pdo->exec("CREATE TABLE IF NOT EXISTS goods_receipts (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, receipt_number VARCHAR(40) NOT NULL UNIQUE,
        purchase_order_id BIGINT UNSIGNED NOT NULL, received_on DATE NOT NULL, delivery_note VARCHAR(100) NULL,
        created_by BIGINT UNSIGNED NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY(purchase_order_id) REFERENCES purchase_orders(id), FOREIGN KEY(created_by) REFERENCES users(id),
        INDEX(purchase_order_id,received_on)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS goods_receipt_items (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, goods_receipt_id BIGINT UNSIGNED NOT NULL,
        purchase_order_item_id BIGINT UNSIGNED NOT NULL, quantity_accepted DECIMAL(14,3) NOT NULL DEFAULT 0,
        quantity_rejected DECIMAL(14,3) NOT NULL DEFAULT 0, rejection_reason VARCHAR(500) NULL,
        FOREIGN KEY(goods_receipt_id) REFERENCES goods_receipts(id), FOREIGN KEY(purchase_order_item_id) REFERENCES purchase_order_items(id),
        UNIQUE KEY(goods_receipt_id,purchase_order_item_id), INDEX(purchase_order_item_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    ensure_column($pdo, 'goods_receipt_items', 'batch_number', 'VARCHAR(80) NULL');
    ensure_column($pdo, 'goods_receipts', 'request_key', 'CHAR(64) NULL UNIQUE');
    ensure_column($pdo, 'goods_receipt_items', 'quantity_pending', 'DECIMAL(14,3) NOT NULL DEFAULT 0');
    $pdo->exec("CREATE TABLE IF NOT EXISTS goods_receipt_inspections (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, goods_receipt_item_id BIGINT UNSIGNED NOT NULL,
        inspected_on DATE NOT NULL, inspected_by BIGINT UNSIGNED NOT NULL,
        decision ENUM('accepted','rejected','conditional') NOT NULL, quantity DECIMAL(14,3) NOT NULL,
        defect_type VARCHAR(100) NULL, severity ENUM('minor','major','critical') NULL, comments VARCHAR(500) NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY(goods_receipt_item_id) REFERENCES goods_receipt_items(id),
        FOREIGN KEY(inspected_by) REFERENCES users(id), INDEX(goods_receipt_item_id,id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS quality_capa (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        receipt_line_id BIGINT UNSIGNED NOT NULL, inspection_id BIGINT UNSIGNED NOT NULL, defect_key VARCHAR(100) NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, due_on DATE NULL,
        root_cause VARCHAR(1000) NULL, corrective_action VARCHAR(1000) NULL, preventive_action VARCHAR(1000) NULL,
        planned_by BIGINT UNSIGNED NULL, planned_at DATETIME NULL,
        closed_by BIGINT UNSIGNED NULL, closed_at DATETIME NULL, closure_note VARCHAR(1000) NULL,
        FOREIGN KEY(receipt_line_id) REFERENCES goods_receipt_items(id),
        FOREIGN KEY(inspection_id) REFERENCES goods_receipt_inspections(id),
        FOREIGN KEY(planned_by) REFERENCES users(id), FOREIGN KEY(closed_by) REFERENCES users(id),
        UNIQUE KEY(receipt_line_id,defect_key), INDEX(created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS goods_receipt_inspection_photos (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, inspection_id BIGINT UNSIGNED NOT NULL,
        mime_type ENUM('image/jpeg','image/png') NOT NULL, contents MEDIUMBLOB NOT NULL,
        FOREIGN KEY(inspection_id) REFERENCES goods_receipt_inspections(id), INDEX(inspection_id,id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS inventory_warehouses (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        office_id BIGINT UNSIGNED NOT NULL,
        code VARCHAR(30) NOT NULL,
        name VARCHAR(120) NOT NULL,
        UNIQUE KEY inventory_warehouse_office_code (office_id,code),
        FOREIGN KEY (office_id) REFERENCES offices(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS inventory_bins (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        warehouse_id BIGINT UNSIGNED NOT NULL,
        code VARCHAR(30) NOT NULL,
        name VARCHAR(120) NOT NULL,
        UNIQUE KEY inventory_bin_warehouse_code (warehouse_id,code),
        FOREIGN KEY (warehouse_id) REFERENCES inventory_warehouses(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS inventory_batches (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, product_id BIGINT UNSIGNED NOT NULL,
        office_id BIGINT UNSIGNED NOT NULL, batch_number VARCHAR(80) NOT NULL,
        received_on DATE NULL, quantity_on_hand DECIMAL(14,3) NOT NULL DEFAULT 0,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY(product_id,office_id,batch_number),
        FOREIGN KEY(product_id) REFERENCES products(id), FOREIGN KEY(office_id) REFERENCES offices(id),
        INDEX(office_id,received_on), INDEX(product_id,quantity_on_hand)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    ensure_column($pdo, 'goods_receipt_items', 'inventory_bin_id', 'BIGINT UNSIGNED NULL');
    $receiptBinForeignKey=$pdo->query("SELECT 1 FROM information_schema.KEY_COLUMN_USAGE
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='goods_receipt_items'
        AND COLUMN_NAME='inventory_bin_id' AND REFERENCED_TABLE_NAME='inventory_bins' LIMIT 1");
    if (!$receiptBinForeignKey->fetchColumn()) {
        $pdo->exec('ALTER TABLE goods_receipt_items ADD CONSTRAINT fk_goods_receipt_inventory_bin
            FOREIGN KEY (inventory_bin_id) REFERENCES inventory_bins(id)');
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS inventory_transfer_locations (
        transfer_id BIGINT UNSIGNED PRIMARY KEY,
        source_bin_id BIGINT UNSIGNED NULL,
        destination_bin_id BIGINT UNSIGNED NULL,
        request_key CHAR(64) NOT NULL UNIQUE,
        FOREIGN KEY (transfer_id) REFERENCES inventory_transfers(id),
        FOREIGN KEY (source_bin_id) REFERENCES inventory_bins(id),
        FOREIGN KEY (destination_bin_id) REFERENCES inventory_bins(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $legacyTransferProduct=$pdo->query("SELECT IS_NULLABLE FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='inventory_transfers' AND COLUMN_NAME='product_id'")->fetchColumn();
    if ($legacyTransferProduct==='NO') {
        $pdo->exec('ALTER TABLE inventory_transfers MODIFY product_id BIGINT UNSIGNED NULL, MODIFY quantity DECIMAL(14,3) NULL');
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS inventory_transfer_items (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        transfer_id BIGINT UNSIGNED NOT NULL,
        line_number INT UNSIGNED NOT NULL,
        product_id BIGINT UNSIGNED NOT NULL,
        quantity DECIMAL(14,3) NOT NULL,
        source_bin_id BIGINT UNSIGNED NULL,
        destination_bin_id BIGINT UNSIGNED NULL,
        received_quantity DECIMAL(14,3) NULL,
        receipt_comment VARCHAR(500) NULL,
        UNIQUE KEY inventory_transfer_line (transfer_id,line_number),
        FOREIGN KEY (transfer_id) REFERENCES inventory_transfers(id),
        FOREIGN KEY (product_id) REFERENCES products(id),
        FOREIGN KEY (source_bin_id) REFERENCES inventory_bins(id),
        FOREIGN KEY (destination_bin_id) REFERENCES inventory_bins(id),
        CHECK (quantity>0),
        CHECK (received_quantity>=0 AND received_quantity<=quantity)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS inventory_bin_balances (
        batch_id BIGINT UNSIGNED NOT NULL,
        bin_id BIGINT UNSIGNED NOT NULL,
        quantity_on_hand DECIMAL(14,3) NOT NULL,
        PRIMARY KEY(batch_id,bin_id),
        FOREIGN KEY (batch_id) REFERENCES inventory_batches(id),
        FOREIGN KEY (bin_id) REFERENCES inventory_bins(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS inventory_bin_transfers (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        batch_id BIGINT UNSIGNED NOT NULL,
        source_bin_id BIGINT UNSIGNED NOT NULL,
        destination_bin_id BIGINT UNSIGNED NOT NULL,
        quantity DECIMAL(14,3) NOT NULL,
        reason VARCHAR(500) NOT NULL,
        created_by BIGINT UNSIGNED NOT NULL,
        request_key CHAR(64) NOT NULL UNIQUE,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (batch_id) REFERENCES inventory_batches(id),
        FOREIGN KEY (source_bin_id) REFERENCES inventory_bins(id),
        FOREIGN KEY (destination_bin_id) REFERENCES inventory_bins(id),
        FOREIGN KEY (created_by) REFERENCES users(id),
        CHECK (quantity>0),
        CHECK (source_bin_id<>destination_bin_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS extra_quality_checks (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        kind ENUM('direct_receipt','sales_dispatch') NOT NULL,
        office_id BIGINT UNSIGNED NOT NULL,
        product_id BIGINT UNSIGNED NOT NULL,
        requisition_item_id BIGINT UNSIGNED NULL UNIQUE,
        sales_order_id BIGINT UNSIGNED NULL,
        quotation_item_id BIGINT UNSIGNED NULL UNIQUE,
        quantity DECIMAL(14,3) NOT NULL,
        batch_number VARCHAR(80) NULL,
        bin_id BIGINT UNSIGNED NULL,
        source_on DATE NOT NULL,
        prepared_by BIGINT UNSIGNED NOT NULL,
        status ENUM('pending','conditional','accepted','rejected') NOT NULL DEFAULT 'pending',
        queued_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
        last_inspected_on DATE NULL,
        FOREIGN KEY (office_id) REFERENCES offices(id),
        FOREIGN KEY (product_id) REFERENCES products(id),
        FOREIGN KEY (requisition_item_id) REFERENCES requisition_items(id),
        FOREIGN KEY (sales_order_id) REFERENCES sales_order_headers(id),
        FOREIGN KEY (quotation_item_id) REFERENCES sales_quotation_items(id),
        FOREIGN KEY (bin_id) REFERENCES inventory_bins(id),
        FOREIGN KEY (prepared_by) REFERENCES users(id),
        CHECK (quantity>0),
        CHECK ((kind='direct_receipt' AND requisition_item_id IS NOT NULL AND sales_order_id IS NULL
                AND quotation_item_id IS NULL AND batch_number IS NOT NULL)
            OR (kind='sales_dispatch' AND requisition_item_id IS NULL AND sales_order_id IS NOT NULL
                AND quotation_item_id IS NOT NULL AND batch_number IS NULL AND bin_id IS NULL)),
        INDEX extra_quality_queue (kind,status,office_id,queued_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS extra_quality_decisions (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        check_id BIGINT UNSIGNED NOT NULL,
        decision ENUM('conditional','accepted','rejected') NOT NULL,
        inspected_on DATE NOT NULL,
        inspected_by BIGINT UNSIGNED NOT NULL,
        defect_type VARCHAR(100) NULL,
        severity ENUM('minor','major','critical') NULL,
        comments VARCHAR(500) NULL,
        created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
        FOREIGN KEY (check_id) REFERENCES extra_quality_checks(id),
        FOREIGN KEY (inspected_by) REFERENCES users(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS extra_quality_photos (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        decision_id BIGINT UNSIGNED NOT NULL,
        mime_type VARCHAR(50) NOT NULL,
        contents MEDIUMBLOB NOT NULL,
        FOREIGN KEY (decision_id) REFERENCES extra_quality_decisions(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS inventory_finance_reviews (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        office_id BIGINT UNSIGNED NOT NULL,
        name VARCHAR(120) NOT NULL,
        snapshot_on DATE NOT NULL,
        status ENUM('draft','submitted','returned','approved') NOT NULL DEFAULT 'draft',
        created_by BIGINT UNSIGNED NOT NULL,
        reviewed_by BIGINT UNSIGNED NULL,
        reviewed_at DATETIME(6) NULL,
        review_comment VARCHAR(500) NULL,
        uat_reference VARCHAR(200) NULL,
        request_key CHAR(64) NOT NULL UNIQUE,
        created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
        FOREIGN KEY (office_id) REFERENCES offices(id),
        FOREIGN KEY (created_by) REFERENCES users(id),
        FOREIGN KEY (reviewed_by) REFERENCES users(id),
        INDEX inventory_finance_review_status (office_id,status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS inventory_finance_snapshot_lines (
        review_id BIGINT UNSIGNED NOT NULL,
        sku VARCHAR(40) NOT NULL,
        product_name VARCHAR(180) NOT NULL,
        unit VARCHAR(20) NOT NULL,
        book_qty DECIMAL(20,3) NOT NULL,
        batch_qty DECIMAL(20,3) NOT NULL,
        bin_qty DECIMAL(20,3) NOT NULL,
        movement_qty DECIMAL(20,3) NOT NULL,
        PRIMARY KEY (review_id,sku),
        FOREIGN KEY (review_id) REFERENCES inventory_finance_reviews(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS inventory_finance_submissions (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        review_id BIGINT UNSIGNED NOT NULL,
        finance_on DATE NOT NULL,
        schedule_reference VARCHAR(200) NOT NULL,
        gl_reference VARCHAR(200) NOT NULL,
        gl_value DECIMAL(20,2) NOT NULL,
        submitted_by BIGINT UNSIGNED NOT NULL,
        submitted_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
        FOREIGN KEY (review_id) REFERENCES inventory_finance_reviews(id),
        FOREIGN KEY (submitted_by) REFERENCES users(id),
        INDEX inventory_finance_submission_review (review_id,id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS inventory_finance_schedule_lines (
        submission_id BIGINT UNSIGNED NOT NULL,
        sku VARCHAR(40) NOT NULL,
        finance_qty DECIMAL(20,3) NOT NULL,
        carrying_value DECIMAL(20,2) NOT NULL,
        PRIMARY KEY (submission_id,sku),
        FOREIGN KEY (submission_id) REFERENCES inventory_finance_submissions(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS supplier_invoices (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        purchase_order_id BIGINT UNSIGNED NOT NULL,
        vendor_id BIGINT UNSIGNED NOT NULL,
        office_id BIGINT UNSIGNED NOT NULL,
        invoice_number VARCHAR(100) NOT NULL,
        status ENUM('submitted','returned','approved') NOT NULL,
        reviewed_by BIGINT UNSIGNED NULL,
        reviewed_at DATETIME(6) NULL,
        review_comment VARCHAR(500) NULL,
        created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
        UNIQUE KEY supplier_invoice_number (vendor_id,invoice_number),
        FOREIGN KEY (purchase_order_id) REFERENCES purchase_orders(id),
        FOREIGN KEY (vendor_id) REFERENCES vendors(id),
        FOREIGN KEY (office_id) REFERENCES offices(id),
        FOREIGN KEY (reviewed_by) REFERENCES users(id),
        INDEX supplier_invoice_order_status (purchase_order_id,status),
        INDEX supplier_invoice_office_status (office_id,status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS supplier_invoice_versions (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        invoice_id BIGINT UNSIGNED NOT NULL,
        invoice_number VARCHAR(100) NOT NULL,
        invoice_date DATE NOT NULL,
        taxable_amount DECIMAL(14,2) NOT NULL,
        gst_amount DECIMAL(14,2) NOT NULL,
        invoice_total DECIMAL(14,2) NOT NULL,
        submitted_by BIGINT UNSIGNED NOT NULL,
        request_key CHAR(64) NOT NULL UNIQUE,
        payload_hash CHAR(64) NOT NULL,
        submitted_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
        FOREIGN KEY (invoice_id) REFERENCES supplier_invoices(id),
        FOREIGN KEY (submitted_by) REFERENCES users(id),
        INDEX supplier_invoice_version_order (invoice_id,id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS supplier_invoice_items (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        version_id BIGINT UNSIGNED NOT NULL,
        purchase_order_item_id BIGINT UNSIGNED NOT NULL,
        quantity DECIMAL(14,3) NOT NULL,
        unit_price DECIMAL(14,2) NOT NULL,
        gst_rate DECIMAL(5,2) NOT NULL,
        taxable_amount DECIMAL(14,2) NOT NULL,
        gst_amount DECIMAL(14,2) NOT NULL,
        FOREIGN KEY (version_id) REFERENCES supplier_invoice_versions(id),
        FOREIGN KEY (purchase_order_item_id) REFERENCES purchase_order_items(id),
        UNIQUE KEY supplier_invoice_version_line (version_id,purchase_order_item_id),
        CHECK (quantity>0),
        CHECK (unit_price>=0 AND gst_amount>=0)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS supplier_invoice_allocations (
        invoice_item_id BIGINT UNSIGNED NOT NULL,
        receipt_item_id BIGINT UNSIGNED NOT NULL,
        quantity DECIMAL(14,3) NOT NULL,
        PRIMARY KEY (invoice_item_id,receipt_item_id),
        FOREIGN KEY (invoice_item_id) REFERENCES supplier_invoice_items(id),
        FOREIGN KEY (receipt_item_id) REFERENCES goods_receipt_items(id),
        CHECK (quantity>0)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS supplier_payables (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        supplier_invoice_id BIGINT UNSIGNED NOT NULL UNIQUE,
        invoice_version_id BIGINT UNSIGNED NOT NULL UNIQUE,
        due_on DATE NULL,
        opened_by BIGINT UNSIGNED NOT NULL,
        opened_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
        FOREIGN KEY (supplier_invoice_id) REFERENCES supplier_invoices(id),
        FOREIGN KEY (invoice_version_id) REFERENCES supplier_invoice_versions(id),
        FOREIGN KEY (opened_by) REFERENCES users(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS supplier_payments (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        payable_id BIGINT UNSIGNED NOT NULL,
        amount DECIMAL(14,2) NOT NULL,
        payment_date DATE NOT NULL,
        method ENUM('bank','upi','cheque','cash','card') NOT NULL,
        external_reference VARCHAR(120) NOT NULL,
        active_reference VARCHAR(120) AS (CASE WHEN status IN ('submitted','posted') THEN external_reference END) STORED,
        status ENUM('submitted','returned','posted','reversed') NOT NULL DEFAULT 'submitted',
        submitted_by BIGINT UNSIGNED NOT NULL,
        submitted_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
        reviewed_by BIGINT UNSIGNED NULL,
        reviewed_at DATETIME(6) NULL,
        review_comment VARCHAR(500) NULL,
        reversed_by BIGINT UNSIGNED NULL,
        reversed_at DATETIME(6) NULL,
        reversal_reason VARCHAR(500) NULL,
        request_key CHAR(64) NOT NULL UNIQUE,
        UNIQUE KEY supplier_payment_reference (payable_id,method,active_reference),
        FOREIGN KEY (payable_id) REFERENCES supplier_payables(id),
        FOREIGN KEY (submitted_by) REFERENCES users(id),
        FOREIGN KEY (reviewed_by) REFERENCES users(id),
        FOREIGN KEY (reversed_by) REFERENCES users(id),
        CHECK (amount>0),
        INDEX supplier_payment_status (payable_id,status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS supplier_journals (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        payable_id BIGINT UNSIGNED NOT NULL,
        payment_id BIGINT UNSIGNED NULL,
        entry_type ENUM('invoice','payment','payment_reversal') NOT NULL,
        source_id BIGINT UNSIGNED NOT NULL,
        posted_by BIGINT UNSIGNED NOT NULL,
        posted_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
        UNIQUE KEY supplier_journal_source (entry_type,source_id),
        FOREIGN KEY (payable_id) REFERENCES supplier_payables(id),
        FOREIGN KEY (payment_id) REFERENCES supplier_payments(id),
        FOREIGN KEY (posted_by) REFERENCES users(id),
        CHECK ((entry_type='invoice' AND payment_id IS NULL AND source_id=payable_id)
            OR (entry_type IN ('payment','payment_reversal') AND payment_id IS NOT NULL AND source_id=payment_id))
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS supplier_journal_lines (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        journal_id BIGINT UNSIGNED NOT NULL,
        account_code ENUM('PURCHASE_CLEARING','PURCHASE_TAX_CLEARING','SUPPLIER_PAYABLE','PAYMENT_CLEARING') NOT NULL,
        debit DECIMAL(14,2) NOT NULL,
        credit DECIMAL(14,2) NOT NULL,
        FOREIGN KEY (journal_id) REFERENCES supplier_journals(id),
        CHECK ((debit>0 AND credit=0) OR (credit>0 AND debit=0))
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS sales_gl_account_map (
        office_id BIGINT UNSIGNED NOT NULL, local_account VARCHAR(32) NOT NULL, gl_account VARCHAR(60) NOT NULL,
        updated_by BIGINT UNSIGNED NOT NULL, updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
        PRIMARY KEY(office_id,local_account), FOREIGN KEY(office_id) REFERENCES offices(id),
        FOREIGN KEY(updated_by) REFERENCES users(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS sales_gl_exports (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, office_id BIGINT UNSIGNED NOT NULL, office_code VARCHAR(20) NOT NULL,
        from_on DATE NOT NULL, to_on DATE NOT NULL, created_by BIGINT UNSIGNED NOT NULL,
        request_key CHAR(64) NOT NULL UNIQUE, created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
        FOREIGN KEY(office_id) REFERENCES offices(id), FOREIGN KEY(created_by) REFERENCES users(id),
        INDEX sales_gl_export_office(office_id,id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS sales_gl_journals (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, export_id BIGINT UNSIGNED NOT NULL,
        kind VARCHAR(24) NOT NULL, source_id BIGINT UNSIGNED NOT NULL, posted_on DATE NOT NULL,
        reference VARCHAR(80) NOT NULL, customer_code VARCHAR(60) NOT NULL, payment_method VARCHAR(10) NULL,
        total DECIMAL(14,2) NOT NULL, lines_json LONGTEXT NOT NULL,
        UNIQUE KEY sales_gl_event(kind,source_id), FOREIGN KEY(export_id) REFERENCES sales_gl_exports(id), CHECK(total>0)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS sales_gl_results (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, export_id BIGINT UNSIGNED NOT NULL, reference VARCHAR(200) NOT NULL,
        request_key CHAR(64) NOT NULL UNIQUE, payload_hash CHAR(64) NOT NULL, recorded_by BIGINT UNSIGNED NOT NULL,
        recorded_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
        FOREIGN KEY(export_id) REFERENCES sales_gl_exports(id), FOREIGN KEY(recorded_by) REFERENCES users(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS sales_gl_result_lines (
        result_id BIGINT UNSIGNED NOT NULL, journal_id BIGINT UNSIGNED NOT NULL,
        outcome ENUM('matched','amount_mismatch','rejected') NOT NULL, gl_reference VARCHAR(120) NULL,
        actual_debit DECIMAL(14,2) NULL, actual_credit DECIMAL(14,2) NULL, message VARCHAR(500) NULL,
        PRIMARY KEY(result_id,journal_id), INDEX sales_gl_journal_results(journal_id,result_id),
        FOREIGN KEY(result_id) REFERENCES sales_gl_results(id), FOREIGN KEY(journal_id) REFERENCES sales_gl_journals(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS supplier_gl_account_map (
        office_id BIGINT UNSIGNED NOT NULL,
        local_account ENUM('PURCHASE_CLEARING','PURCHASE_TAX_CLEARING','SUPPLIER_PAYABLE','PAYMENT_CLEARING') NOT NULL,
        gl_account VARCHAR(60) NOT NULL,
        updated_by BIGINT UNSIGNED NOT NULL,
        updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
        PRIMARY KEY (office_id,local_account),
        FOREIGN KEY (office_id) REFERENCES offices(id),
        FOREIGN KEY (updated_by) REFERENCES users(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS supplier_gl_exports (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        office_id BIGINT UNSIGNED NOT NULL,
        office_code VARCHAR(20) NOT NULL,
        cutoff_on DATE NOT NULL,
        journal_count INT UNSIGNED NOT NULL,
        line_count INT UNSIGNED NOT NULL,
        created_by BIGINT UNSIGNED NOT NULL,
        request_key CHAR(64) NOT NULL UNIQUE,
        created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
        FOREIGN KEY (office_id) REFERENCES offices(id),
        FOREIGN KEY (created_by) REFERENCES users(id),
        INDEX supplier_gl_export_office (office_id,id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS supplier_gl_export_lines (
        journal_line_id BIGINT UNSIGNED PRIMARY KEY,
        export_id BIGINT UNSIGNED NOT NULL,
        journal_id BIGINT UNSIGNED NOT NULL,
        entry_type ENUM('invoice','payment','payment_reversal') NOT NULL,
        posted_at DATETIME(6) NOT NULL,
        vendor_code VARCHAR(60) NOT NULL,
        invoice_number VARCHAR(100) NOT NULL,
        payment_reference VARCHAR(120) NULL,
        local_account ENUM('PURCHASE_CLEARING','PURCHASE_TAX_CLEARING','SUPPLIER_PAYABLE','PAYMENT_CLEARING') NOT NULL,
        gl_account VARCHAR(60) NOT NULL,
        debit DECIMAL(14,2) NOT NULL,
        credit DECIMAL(14,2) NOT NULL,
        FOREIGN KEY (journal_line_id) REFERENCES supplier_journal_lines(id),
        FOREIGN KEY (export_id) REFERENCES supplier_gl_exports(id),
        FOREIGN KEY (journal_id) REFERENCES supplier_journals(id),
        CHECK ((debit>0 AND credit=0) OR (credit>0 AND debit=0))
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS supplier_gl_results (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        export_id BIGINT UNSIGNED NOT NULL,
        result_reference VARCHAR(200) NOT NULL,
        recorded_by BIGINT UNSIGNED NOT NULL,
        recorded_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
        request_key CHAR(64) NOT NULL UNIQUE,
        payload_hash CHAR(64) NOT NULL,
        FOREIGN KEY (export_id) REFERENCES supplier_gl_exports(id),
        FOREIGN KEY (recorded_by) REFERENCES users(id),
        INDEX supplier_gl_result_export (export_id,id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS supplier_gl_result_lines (
        result_id BIGINT UNSIGNED NOT NULL,
        journal_id BIGINT UNSIGNED NOT NULL,
        reported_status ENUM('posted','rejected') NOT NULL,
        outcome ENUM('matched','amount_mismatch','rejected') NOT NULL,
        gl_reference VARCHAR(120) NULL,
        actual_debit DECIMAL(14,2) NULL,
        actual_credit DECIMAL(14,2) NULL,
        message VARCHAR(500) NULL,
        PRIMARY KEY (result_id,journal_id),
        FOREIGN KEY (result_id) REFERENCES supplier_gl_results(id),
        FOREIGN KEY (journal_id) REFERENCES supplier_journals(id),
        CHECK ((reported_status='posted' AND outcome IN ('matched','amount_mismatch') AND gl_reference IS NOT NULL
                AND actual_debit IS NOT NULL AND actual_credit IS NOT NULL AND actual_debit>=0 AND actual_credit>=0)
            OR (reported_status='rejected' AND outcome='rejected' AND message IS NOT NULL AND actual_debit IS NULL AND actual_credit IS NULL))
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS inventory_putaway_events (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        batch_id BIGINT UNSIGNED NOT NULL,
        action ENUM('assign','date') NOT NULL,
        bin_id BIGINT UNSIGNED NULL,
        quantity DECIMAL(14,3) NULL,
        received_on DATE NULL,
        reason VARCHAR(500) NOT NULL,
        created_by BIGINT UNSIGNED NOT NULL,
        request_key CHAR(64) NOT NULL UNIQUE,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (batch_id) REFERENCES inventory_batches(id),
        FOREIGN KEY (bin_id) REFERENCES inventory_bins(id),
        FOREIGN KEY (created_by) REFERENCES users(id),
        CHECK ((action='assign' AND bin_id IS NOT NULL AND quantity IS NOT NULL AND quantity>0 AND received_on IS NULL)
            OR (action='date' AND bin_id IS NULL AND quantity IS NULL AND received_on IS NOT NULL))
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS inventory_batch_movements (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, batch_id BIGINT UNSIGNED NOT NULL,
        quantity_in DECIMAL(14,3) NOT NULL DEFAULT 0, quantity_out DECIMAL(14,3) NOT NULL DEFAULT 0,
        source_type VARCHAR(40) NOT NULL, source_id BIGINT UNSIGNED NULL, created_by BIGINT UNSIGNED NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, FOREIGN KEY(batch_id) REFERENCES inventory_batches(id),
        FOREIGN KEY(created_by) REFERENCES users(id), INDEX(source_type,source_id), INDEX(batch_id,created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS inventory_age_recoveries (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        batch_id BIGINT UNSIGNED NOT NULL, status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
        snapshot LONGTEXT NOT NULL, requested_by BIGINT UNSIGNED NOT NULL, reviewed_by BIGINT UNSIGNED NULL,
        review_comment VARCHAR(500) NULL, reviewed_at DATETIME NULL, created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
        request_key CHAR(64) NOT NULL UNIQUE, payload_hash CHAR(64) NOT NULL,
        FOREIGN KEY(batch_id) REFERENCES inventory_batches(id),
        FOREIGN KEY(requested_by) REFERENCES users(id), FOREIGN KEY(reviewed_by) REFERENCES users(id),
        INDEX inventory_age_recovery_status(status,id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS inventory_age_recovery_lines (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, recovery_id BIGINT UNSIGNED NOT NULL,
        line_number SMALLINT UNSIGNED NOT NULL, quantity DECIMAL(14,3) NOT NULL,
        bin_id BIGINT UNSIGNED NULL, received_on DATE NOT NULL, source_reference VARCHAR(200) NOT NULL,
        dated_batch_id BIGINT UNSIGNED NULL UNIQUE,
        FOREIGN KEY(recovery_id) REFERENCES inventory_age_recoveries(id),
        FOREIGN KEY(bin_id) REFERENCES inventory_bins(id), FOREIGN KEY(dated_batch_id) REFERENCES inventory_batches(id),
        UNIQUE KEY inventory_age_recovery_line(recovery_id,line_number), CHECK (quantity>0)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("INSERT INTO inventory_batches(product_id,office_id,batch_number,received_on,quantity_on_hand)
        SELECT s.product_id,s.office_id,CONCAT('LEGACY-',s.product_id,'-',s.office_id),NULL,s.quantity
        FROM product_stock s WHERE s.quantity>0 AND NOT EXISTS(
            SELECT 1 FROM inventory_batches b WHERE b.product_id=s.product_id AND b.office_id=s.office_id
        )");
    $pdo->exec("INSERT INTO inventory_batch_movements(batch_id,quantity_in,quantity_out,source_type,source_id)
        SELECT b.id,b.quantity_on_hand,0,'legacy_balance_seed',NULL FROM inventory_batches b
        WHERE b.batch_number LIKE 'LEGACY-%' AND NOT EXISTS(
            SELECT 1 FROM inventory_batch_movements m WHERE m.batch_id=b.id
        )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS purchase_order_events (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, purchase_order_id BIGINT UNSIGNED NOT NULL,
        user_id BIGINT UNSIGNED NOT NULL, event VARCHAR(30) NOT NULL, comment VARCHAR(500) NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY(purchase_order_id) REFERENCES purchase_orders(id) ON DELETE CASCADE,
        FOREIGN KEY(user_id) REFERENCES users(id), INDEX(purchase_order_id,created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS purchase_order_revisions (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, purchase_order_id BIGINT UNSIGNED NOT NULL,
        revision_no SMALLINT UNSIGNED NOT NULL, header_snapshot LONGTEXT NOT NULL, items_snapshot LONGTEXT NOT NULL,
        reason VARCHAR(500) NOT NULL, updated_by BIGINT UNSIGNED NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY(purchase_order_id,revision_no),
        FOREIGN KEY(purchase_order_id) REFERENCES purchase_orders(id) ON DELETE CASCADE,
        FOREIGN KEY(updated_by) REFERENCES users(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS audit_archive (
        archive_seq BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, audit_id BIGINT UNSIGNED NOT NULL UNIQUE,
        user_id BIGINT UNSIGNED NULL, office_id BIGINT UNSIGNED NULL, action VARCHAR(50) NOT NULL,
        entity_type VARCHAR(80) NOT NULL, entity_id BIGINT UNSIGNED NULL, details_json LONGTEXT NULL,
        ip_address VARCHAR(45) NULL, created_at DATETIME NULL, payload_sha256 CHAR(64) NOT NULL,
        archived_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, INDEX(created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS enterprise_settings (
        setting_key VARCHAR(70) PRIMARY KEY, setting_value TEXT NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS workflow_rules (
        kind VARCHAR(40) PRIMARY KEY, sla_hours SMALLINT UNSIGNED NOT NULL, interval_hours SMALLINT UNSIGNED NOT NULL,
        notify_enabled BOOLEAN NOT NULL DEFAULT FALSE, required_role_id BIGINT UNSIGNED NULL,
        level_1_role BIGINT UNSIGNED NULL, level_2_role BIGINT UNSIGNED NULL,
        level_3_role BIGINT UNSIGNED NULL, level_4_role BIGINT UNSIGNED NULL,
        FOREIGN KEY(required_role_id) REFERENCES roles(id), FOREIGN KEY(level_1_role) REFERENCES roles(id),
        FOREIGN KEY(level_2_role) REFERENCES roles(id), FOREIGN KEY(level_3_role) REFERENCES roles(id),
        FOREIGN KEY(level_4_role) REFERENCES roles(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS workflow_rule_versions (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, kind VARCHAR(40) NOT NULL,
        sla_hours SMALLINT UNSIGNED NOT NULL, effective_at DATETIME(6) NOT NULL,
        INDEX(kind,effective_at,id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS workflow_escalations (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, kind VARCHAR(40) NOT NULL,
        record_id BIGINT UNSIGNED NOT NULL, office_id BIGINT UNSIGNED NOT NULL,
        cycle_at DATETIME NOT NULL, level_no TINYINT UNSIGNED NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY(kind,record_id,cycle_at,level_no), FOREIGN KEY(office_id) REFERENCES offices(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS workflow_alerts (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, escalation_id BIGINT UNSIGNED NOT NULL,
        user_id BIGINT UNSIGNED NOT NULL, read_at DATETIME NULL,
        UNIQUE KEY(escalation_id,user_id), INDEX(user_id,read_at),
        FOREIGN KEY(escalation_id) REFERENCES workflow_escalations(id), FOREIGN KEY(user_id) REFERENCES users(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    ensure_column($pdo,'workflow_alerts','email_state',"ENUM('disabled','pending','sent','failed') NOT NULL DEFAULT 'disabled'");
    ensure_column($pdo,'workflow_alerts','email_next_at','DATETIME NULL');
    ensure_column($pdo,'workflow_alerts','email_attempts','TINYINT UNSIGNED NOT NULL DEFAULT 0');
    ensure_column($pdo,'workflow_alerts','email_sent_at','DATETIME NULL');
    ensure_column($pdo,'workflow_alerts','sms_state',"ENUM('disabled','pending','accepted','delivered','undelivered','failed','uncertain') NOT NULL DEFAULT 'disabled'");
    $smsType = $pdo->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
                            AND TABLE_NAME='workflow_alerts' AND COLUMN_NAME='sms_state'")->fetchColumn();
    if (!str_contains((string)$smsType,"'delivered'")) {
        $pdo->exec("ALTER TABLE workflow_alerts MODIFY sms_state ENUM('disabled','pending','accepted','delivered','undelivered','failed','uncertain') NOT NULL DEFAULT 'disabled'");
    }
    ensure_column($pdo,'workflow_alerts','sms_next_at','DATETIME NULL');
    ensure_column($pdo,'workflow_alerts','sms_attempts','TINYINT UNSIGNED NOT NULL DEFAULT 0');
    ensure_column($pdo,'workflow_alerts','sms_provider_id','VARCHAR(40) NULL');
    $pdo->exec("CREATE TABLE IF NOT EXISTS workflow_sms_preferences (
        user_id BIGINT UNSIGNED PRIMARY KEY, phone_number VARCHAR(16) NULL,
        opted_in BOOLEAN NOT NULL DEFAULT FALSE, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        FOREIGN KEY(user_id) REFERENCES users(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS role_permissions (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, role_id BIGINT UNSIGNED NOT NULL,
        module_code VARCHAR(40) NOT NULL, can_view BOOLEAN NOT NULL DEFAULT FALSE,
        can_create BOOLEAN NOT NULL DEFAULT FALSE, can_edit BOOLEAN NOT NULL DEFAULT FALSE,
        can_approve BOOLEAN NOT NULL DEFAULT FALSE, UNIQUE KEY(role_id,module_code),
        FOREIGN KEY(role_id) REFERENCES roles(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    foreach (['credit_limit_policy'=>[500000,2000000],'finance_writeoff_policy'=>[50000,500000]] as $table=>$ceilings) {
        $pdo->exec("CREATE TABLE IF NOT EXISTS $table (
        id TINYINT UNSIGNED PRIMARY KEY, first_ceiling DECIMAL(14,2) NOT NULL, second_ceiling DECIMAL(14,2) NOT NULL,
        first_role_id BIGINT UNSIGNED NOT NULL, second_role_id BIGINT UNSIGNED NOT NULL, highest_role_id BIGINT UNSIGNED NOT NULL,
        revision INT UNSIGNED NOT NULL DEFAULT 1, updated_by BIGINT UNSIGNED NULL, updated_at DATETIME NULL,
        FOREIGN KEY(first_role_id) REFERENCES roles(id), FOREIGN KEY(second_role_id) REFERENCES roles(id),
        FOREIGN KEY(highest_role_id) REFERENCES roles(id), FOREIGN KEY(updated_by) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $seedPolicy=$pdo->prepare("INSERT IGNORE INTO $table(id,first_ceiling,second_ceiling,first_role_id,second_role_id,highest_role_id)
            SELECT 1,?,?,f.id,h.id,d.id FROM roles f CROSS JOIN roles h CROSS JOIN roles d
            WHERE f.code='FINANCE_MANAGER' AND h.code='FINANCE_HEAD' AND d.code='DIRECTOR'");
        $seedPolicy->execute($ceilings);
    }
    $pdo->exec("UPDATE customer_credit_requests r JOIN roles authority ON BINARY authority.code=BINARY r.required_role
                SET r.required_role_id=authority.id WHERE r.required_role_id IS NULL");

    $modules=['dashboard','procurement','tenders','quality','vendors','customers','products','inventory','sales','sales_orders','finance','credit_limits','credit_limit_settings','writeoffs','writeoff_settings','reports','users','offices','audit','role_access','role_master'];
    $defaults=[
        'ADMIN'=>$modules,
        'HO_MANAGER'=>['dashboard','procurement','vendors','customers','products','inventory','sales','reports','audit'],
        'RO_MANAGER'=>['dashboard','procurement','vendors','customers','products','inventory','sales','reports'],
        'DPC_OFFICER'=>['dashboard','procurement','customers','products','inventory','sales','reports'],
        'APPROVER'=>['dashboard','procurement','reports'],
        'PROCUREMENT_HEAD'=>['dashboard','procurement','vendors','products','inventory','reports','audit'],
        'DIRECTOR'=>['dashboard','procurement','sales_orders','credit_limits','writeoffs','reports','audit'],
        'SALES_MANAGER'=>['dashboard','sales_orders'],
        'SALES_HEAD'=>['dashboard','sales_orders'],
        'QC_OFFICER'=>['dashboard','quality'],
        'FINANCE_OFFICER'=>['dashboard','finance','credit_limits','writeoffs'],
        'FINANCE_MANAGER'=>['dashboard','finance','credit_limits','writeoffs','reports'],
        'FINANCE_HEAD'=>['dashboard','credit_limits','writeoffs'],
        'TENDER_COORDINATOR'=>['dashboard','procurement','tenders'],
        'AUDITOR'=>['dashboard','reports','audit'],
    ];
    $seed=$pdo->prepare('INSERT IGNORE INTO role_permissions(role_id,module_code,can_view,can_create,can_edit,can_approve) VALUES(?,?,?,?,?,?)');
    foreach($pdo->query('SELECT id,code FROM roles') as $r){
        foreach ($modules as $module) {
            $allowed=in_array($module,$defaults[$r['code']] ?? [],true);
            $coordinator=$r['code']==='TENDER_COORDINATOR';
            $create=$coordinator ? $module==='tenders' : in_array($module,['procurement','tenders','vendors','customers','products','inventory','sales','finance','users','offices'],true);
            $creditMaker=in_array($r['code'],['FINANCE_OFFICER','FINANCE_MANAGER','FINANCE_HEAD'],true);
            $create=$create || (in_array($module,['credit_limits','writeoffs'],true) && $creditMaker);
            $edit=in_array($module,['vendors','customers','products','inventory','users','offices'],true)
                || ($module==='credit_limits' && $creditMaker)
                || in_array($module,['credit_limit_settings','writeoff_settings'],true);
            $approve=!$coordinator && (in_array($module,['procurement','vendors','customers','quality'],true)
                || ($module==='finance' && $r['code']==='FINANCE_MANAGER')
                || ($module==='sales_orders' && in_array($r['code'],['SALES_MANAGER','SALES_HEAD','DIRECTOR'],true))
                || (in_array($module,['credit_limits','writeoffs'],true)
                    && in_array($r['code'],['FINANCE_MANAGER','FINANCE_HEAD','DIRECTOR'],true)));
            $seed->execute([(int)$r['id'],$module,$allowed,$allowed && $create,$allowed && $edit,$allowed && $approve]);
        }
    }
}
