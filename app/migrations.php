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
    $officeTypeColumn=(string)$pdo->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='offices' AND COLUMN_NAME='type'")->fetchColumn();
    if(!str_starts_with(strtolower($officeTypeColumn),'varchar(')) $pdo->exec('ALTER TABLE offices MODIFY type VARCHAR(20) NOT NULL');
    $pdo->exec("CREATE TABLE IF NOT EXISTS designations (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(100) NOT NULL UNIQUE,
        is_active BOOLEAN NOT NULL DEFAULT TRUE, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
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
    ensure_column($pdo, 'vendors', 'bank_account', 'VARCHAR(40) NULL');
    ensure_column($pdo, 'vendors', 'ifsc', 'VARCHAR(11) NULL');
    ensure_column($pdo, 'vendors', 'address', 'VARCHAR(255) NULL');
    ensure_column($pdo, 'vendors', 'blacklisted', 'BOOLEAN NOT NULL DEFAULT FALSE');
    ensure_column($pdo, 'vendors', 'updated_at', 'TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP');
    ensure_column($pdo, 'requisitions', 'product_id', 'BIGINT UNSIGNED NULL');
    ensure_column($pdo, 'requisitions', 'required_date', 'DATE NULL');
    ensure_column($pdo, 'requisitions', 'approver_id', 'BIGINT UNSIGNED NULL');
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
    $pdo->exec("CREATE TABLE IF NOT EXISTS products (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, sku VARCHAR(40) NOT NULL UNIQUE,
        name VARCHAR(180) NOT NULL, category VARCHAR(80) NULL, hsn_code VARCHAR(12) NULL,
        unit VARCHAR(20) NOT NULL DEFAULT 'units', gst_rate DECIMAL(5,2) NOT NULL DEFAULT 0,
        description TEXT NULL, active BOOLEAN NOT NULL DEFAULT TRUE,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX(name), INDEX(category)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    ensure_column($pdo, 'products', 'unit_price', 'DECIMAL(14,2) NOT NULL DEFAULT 0');
    $pdo->exec("CREATE TABLE IF NOT EXISTS product_categories (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(80) NOT NULL UNIQUE,
        active BOOLEAN NOT NULL DEFAULT TRUE, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("INSERT IGNORE INTO product_categories(name)
        SELECT DISTINCT TRIM(category) FROM products WHERE category IS NOT NULL AND TRIM(category)<>''");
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

    $pdo->exec("CREATE TABLE IF NOT EXISTS role_permissions (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, role_id BIGINT UNSIGNED NOT NULL,
        module_code VARCHAR(40) NOT NULL, can_view BOOLEAN NOT NULL DEFAULT FALSE,
        can_create BOOLEAN NOT NULL DEFAULT FALSE, can_edit BOOLEAN NOT NULL DEFAULT FALSE,
        can_approve BOOLEAN NOT NULL DEFAULT FALSE, UNIQUE KEY(role_id,module_code),
        FOREIGN KEY(role_id) REFERENCES roles(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $modules=['dashboard','procurement','vendors','customers','products','inventory','sales','reports','users','offices','audit','role_access','role_master'];
    $defaults=[
        'ADMIN'=>$modules,
        'HO_MANAGER'=>['dashboard','procurement','vendors','customers','products','inventory','sales','reports','audit'],
        'RO_MANAGER'=>['dashboard','procurement','vendors','customers','products','inventory','sales','reports'],
        'DPC_OFFICER'=>['dashboard','procurement','customers','products','inventory','sales','reports'],
        'APPROVER'=>['dashboard','procurement','reports'],
        'AUDITOR'=>['dashboard','reports','audit'],
    ];
    $seed=$pdo->prepare('INSERT IGNORE INTO role_permissions(role_id,module_code,can_view,can_create,can_edit,can_approve) VALUES(?,?,?,?,?,?)');
    foreach($pdo->query('SELECT id,code FROM roles') as $r){
        foreach($modules as $module){$allowed=in_array($module,$defaults[$r['code']]??[],true);$seed->execute([(int)$r['id'],$module,$allowed,$allowed&&in_array($module,['procurement','vendors','customers','products','inventory','sales','users','offices'],true),$allowed&&in_array($module,['vendors','customers','products','inventory','users','offices'],true),$allowed&&in_array($module,['procurement','vendors','customers'],true)]);}
    }
}
