<?php
declare(strict_types=1);

if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
define('ROOT',dirname(__DIR__));
date_default_timezone_set('Asia/Kolkata');

function demo_actor(PDO $pdo,string $email): array
{
    $query=$pdo->prepare('SELECT u.*,r.code AS role_code,r.name AS role_name,o.name AS office_name,o.type AS office_type,
        CASE WHEN o.type="RO" THEN o.id ELSE o.region_id END AS region_id FROM users u
        JOIN roles r ON r.id=u.role_id JOIN offices o ON o.id=u.office_id WHERE u.email=?');
    $query->execute([$email]);
    $actor=$query->fetch();
    if (!$actor) { throw new RuntimeException('Demo user unavailable.'); }
    return $actor;
}

function demo_gstin(string $state,string $pan): string
{
    $base=$state.$pan.'1Z';
    $alphabet='0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ';
    $factor=2;
    $sum=0;
    foreach (str_split(strrev($base)) as $character) {
        $product=strpos($alphabet,$character)*$factor;
        $sum+=intdiv($product,36)+$product%36;
        $factor=3-$factor;
    }
    return $base.$alphabet[(36-$sum%36)%36];
}

function demo_transaction(PDO $pdo,callable $action)
{
    $pdo->beginTransaction();
    try {
        $result=$action();
        $pdo->commit();
        return $result;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $error;
    }
}

function demo_accounts_and_masters(PDO $pdo,string $password): array
{
    return demo_transaction($pdo,function () use ($pdo,$password) {
        $pdo->exec("UPDATE offices SET is_active=(code IN ('HO-KOL','RO-01','DPC-01','RO-02','DPC-02'))");
        $pdo->exec("UPDATE offices SET name=CASE code
            WHEN 'HO-KOL' THEN 'UAT Head Office Kolkata' WHEN 'RO-01' THEN 'UAT West Bengal Region'
            WHEN 'DPC-01' THEN 'UAT Kolkata Depot' WHEN 'RO-02' THEN 'UAT Assam Region' ELSE 'UAT Assam Depot' END,
            state_name=IF(code IN ('RO-02','DPC-02'),'Assam','West Bengal') WHERE is_active=1");
        $offices=array_map('intval',$pdo->query('SELECT code,id FROM offices WHERE is_active=1')->fetchAll(PDO::FETCH_KEY_PAIR));
        $local=$offices['DPC-01'];
        $regional=$offices['RO-01'];
        $pdo->exec("INSERT INTO departments(name) VALUES('UAT Business Operations')");
        $department=(int)$pdo->lastInsertId();
        $roles=array_map('intval',$pdo->query('SELECT code,id FROM roles')->fetchAll(PDO::FETCH_KEY_PAIR));
        $pdo->prepare("UPDATE role_permissions SET can_edit=1 WHERE module_code='finance' AND role_id=?")
            ->execute([$roles['FINANCE_MANAGER']]);
        $fixtures=[
            'admin'=>['UAT Administrator','ADMIN',$offices['HO-KOL']],
            'entry'=>['UAT Entry Officer','DPC_OFFICER',$local],
            'checker'=>['UAT Depot Approver','DPC_OFFICER',$local],
            'regional'=>['UAT Regional Approver','RO_MANAGER',$regional],
            'qc'=>['UAT Quality Officer','QC_OFFICER',$local],
            'sales'=>['UAT Sales Manager','SALES_MANAGER',$local],
            'finance'=>['UAT Finance Officer','FINANCE_OFFICER',$local],
            'financecheck'=>['UAT Finance Reviewer','FINANCE_MANAGER',$local],
        ];
        if (!recovery_password_is_valid($password,$password)) { throw new RuntimeException('Demo password fails the application password policy.'); }
        $userInsert=$pdo->prepare('INSERT INTO users(name,email,password_hash,role_id,office_id,department_id)
            VALUES(?,?,?,?,?,?)');
        $actors=[];
        foreach ($fixtures as $name=>[$label,$role,$office]) {
            $email=$name.'@jdp-uat.example.test';
            $userInsert->execute([$label,$email,password_hash($password,PASSWORD_DEFAULT),$roles[$role],$office,$department]);
            $actors[$name]=demo_actor($pdo,$email);
        }
        $_SESSION['user']=$actors['admin'];
        $vendorInsert=$pdo->prepare('INSERT INTO vendors(vendor_code,name,gstin,pan,phone,email,address,state_name,pincode,
            bank_account,ifsc,office_id,active,onboarding_status,onboarding_maker_id,onboarding_verified_by,onboarding_approved_by)
            VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $vendors=[];
        $names=['East Fibre','Delta Yarn','River Mills','New Supplier'];
        foreach ($names as $index=>$name) {
            $number=$index+1;
            $active=$number<4;
            $pan='ZZZCZ000'.$number.'Z';
            $gstin=demo_gstin('19',$pan);
            $party=['office_id'=>$local,'pan'=>$pan,'gstin'=>$gstin,'ifsc'=>'TEST0000001','bank_account'=>'99000000000'.$number];
            party_validate_submission('vendors',$party);
            $vendorInsert->execute(['UAT-V00'.$number,'UAT '.$name,$gstin,$pan,'990000000'.$number,
                'vendor'.$number.'@jdp-uat.example.test','Demo address, Kolkata','West Bengal','700001',$party['bank_account'],
                $party['ifsc'],$local,(int)$active,$active ? 'active' : 'draft',$actors['entry']['id'],
                $active ? $actors['checker']['id'] : null,$active ? $actors['admin']['id'] : null]);
            $vendors[]=(int)$pdo->lastInsertId();
        }
        $customerInsert=$pdo->prepare('INSERT INTO customers(customer_code,name,customer_type,pan,gstin,address,state_name,
            pincode,contact_person,email,phone,credit_limit,credit_days,office_id,active,onboarding_status,
            onboarding_maker_id,onboarding_verified_by,onboarding_approved_by) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $customers=[];
        foreach (['Kolkata Packaging','Assam Packaging','New Retail Customer'] as $index=>$name) {
            $number=$index+1;
            $active=$number<3;
            $interstate=$number===2;
            $type=$active ? 'Institutional' : 'Retail';
            $pan='XXXCX000'.$number.'X';
            $gstin=$active ? demo_gstin($interstate ? '18' : '19',$pan) : null;
            $phone='980000000'.$number;
            party_validate_submission('customers',['office_id'=>$local,'pan'=>$pan,'gstin'=>$gstin,'customer_type'=>$type,'phone'=>$phone]);
            $customerInsert->execute(['UAT-C00'.$number,'UAT '.$name,$type,$pan,$gstin,'Demo receiving address',
                $interstate ? 'Assam' : 'West Bengal',$interstate ? '781001' : '700001','UAT Contact',
                'customer'.$number.'@jdp-uat.example.test',$phone,$active ? '250000.00' : '0.00',$active ? 30 : 0,$local,
                (int)$active,$active ? 'active' : 'draft',$actors['entry']['id'],$active ? $actors['checker']['id'] : null,
                $active ? $actors['admin']['id'] : null]);
            $customers[]=(int)$pdo->lastInsertId();
        }
        return [$actors,$offices,$vendors,$customers,$department];
    });
}

function demo_inventory(PDO $pdo,array $actors,array $offices): array
{
    $_SESSION['user']=$actors['admin'];
    return demo_transaction($pdo,function () use ($pdo,$offices) {
        $local=$offices['DPC-01'];
        $regional=$offices['RO-01'];
        $bin=[];
        foreach ([$local=>'KOL',$regional=>'WB'] as $office=>$place) {
            $warehouse=create_inventory_location($pdo,'warehouse',$office,'UAT-'.$place,'UAT warehouse '.$place);
            $bin[$office]=create_inventory_location($pdo,'bin',$warehouse,'A-01','UAT rack A01');
        }
        $pdo->exec("INSERT INTO product_categories(name,gst_rate) VALUES('UAT Jute Yarn',5)");
        $products=[];
        $insert=$pdo->prepare("INSERT INTO products(product_code,sku,name,category,hsn_code,unit,unit_price,gst_rate,description)
            VALUES(?,?,?,'UAT Jute Yarn',?,'kg',?,5,'Fictional product for guided testing')");
        $stock=$pdo->prepare('INSERT INTO product_stock(product_id,office_id,quantity) VALUES(?,?,?)');
        foreach ([
            ['UAT-YARN-S','UAT Single Jute Yarn','53071000','100.00',date('Y-m-d',strtotime('-200 days'))],
            ['UAT-YARN-P','UAT Plied Jute Yarn','53072000','125.00',date('Y-m-d',strtotime('-60 days'))],
            ['UAT-YARN-L','UAT Legacy Jute Yarn','53071000','95.00',null],
        ] as [$sku,$name,$hsn,$price,$received]) {
            foreach (['sku'=>$sku,'hsn_code'=>$hsn,'gst_rate'=>'5','unit_price'=>$price] as $field=>$value) {
                $error=master_validation_error($field,$value,[
                    'type'=>in_array($field,['gst_rate','unit_price'],true) ? 'number' : 'text',
                    'label'=>$field,'required'=>true,
                ]);
                if ($error!==null) { throw new RuntimeException($error); }
            }
            $insert->execute([$sku,$sku,$name,$hsn,$price]);
            $product=(int)$pdo->lastInsertId();
            $products[]=$product;
            foreach ([$local=>100,$regional=>25] as $office=>$quantity) {
                $stock->execute([$product,$office,$quantity]);
                record_stock_movement($pdo,$product,$office,$quantity,0.0,'opening','uat_opening',$bin[$office],
                    (int)user()['id'],'UAT-LOT-'.$product.'-'.$office,$received,$bin[$office]);
            }
        }
        $count=schedule_inventory_cycle_count($pdo,[
            'office_id'=>$local,'name'=>'UAT stock count and variance review','due_on'=>date('Y-m-d'),
            'products'=>$products,'request_key'=>bin2hex(random_bytes(32)),
        ]);
        $transfer=request_warehouse_transfer($pdo,[
            'source_office_id'=>$local,'destination_office_id'=>$regional,'reason'=>'UAT two-product stock transfer',
            'request_key'=>bin2hex(random_bytes(32)),'item_count'=>2,
            'items'=>[
                ['product_id'=>$products[0],'quantity'=>'5.000','source_bin_id'=>$bin[$local],'destination_bin_id'=>$bin[$regional]],
                ['product_id'=>$products[1],'quantity'=>'3.000','source_bin_id'=>$bin[$local],'destination_bin_id'=>$bin[$regional]],
            ],
        ]);
        return [$products,$bin,$count,$transfer];
    });
}

function demo_procurement(PDO $pdo,array $actors,int $office,array $vendors,int $product,int $bin,int $department): array
{
    $today=date('Y-m-d');
    $future=date('Y-m-d',strtotime('+30 days'));
    $entryId=(int)$actors['entry']['id'];
    $checkerId=(int)$actors['checker']['id'];
    $regionalId=(int)$actors['regional']['id'];
    $_SESSION['user']=$actors['entry'];
    $pdo->prepare('INSERT INTO procurement_budgets(office_id,budget_year,approved_amount,updated_by) VALUES(?,?,?,?)')
        ->execute([$office,(int)date('Y'),'500000.00',$actors['admin']['id']]);
    $request=$pdo->prepare('INSERT INTO requisitions
        (office_id,created_by,department_id,product_id,title,description,quantity,required_date,estimated_amount,status,
        approval_level,approver_id,approved_by,approved_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    $line=$pdo->prepare('INSERT INTO requisition_items(requisition_id,product_id,line_number,quantity,estimated_amount,unit_rate)
        VALUES(?,?,1,15,1500,100)');
    $requestIds=[];
    $requests=[];
    foreach (['Request awaiting approval','RFQ ready for comparison','Purchase order and receipt test'] as $index=>$name) {
        $approved=$index>0;
        $request->execute([$office,$entryId,$department,$product,'UAT '.$name,'Fictional purchase request',15,$future,
            '1500.00',$approved ? 'approved' : 'pending',1,$regionalId,$approved ? $regionalId : null,
            $approved ? date('Y-m-d H:i:s') : null]);
        $id=(int)$pdo->lastInsertId();
        $line->execute([$id,$product]);
        $requestIds[]=$id;
        $requests[]=(int)$pdo->lastInsertId();
        $event=$pdo->prepare('INSERT INTO requisition_events(requisition_id,user_id,event,comment) VALUES(?,?,?,?)');
        $event->execute([$id,$entryId,'created','UAT starting point']);
        if ($approved) { $event->execute([$id,$regionalId,'approved','UAT approval fixture']); }
    }
    $rfqIds=[];
    $lowest=0;
    foreach ([1,2] as $index) {
        $pdo->prepare("INSERT INTO rfqs(rfq_number,requisition_id,office_id,issue_date,response_due_date,terms,created_by)
            VALUES(?,?,?,?,?,'Demo commercial terms',?)")->execute(['UAT-RFQ-00'.$index,$requestIds[$index],$office,$today,$future,$entryId]);
        $rfq=(int)$pdo->lastInsertId();
        $rfqIds[]=$rfq;
        foreach (array_slice($vendors,0,3) as $offer=>$vendor) {
            $pdo->prepare('INSERT INTO rfq_vendors(rfq_id,vendor_id) VALUES(?,?)')->execute([$rfq,$vendor]);
            $pdo->prepare('INSERT INTO rfq_vendor_portal_tokens(rfq_id,vendor_id,token_hash,expires_at) VALUES(?,?,?,?)')
                ->execute([$rfq,$vendor,hash('sha256',random_bytes(32)),$future.' 23:59:59']);
            save_procurement_quote($pdo,$rfq,$vendor,[
                'vendor_reference'=>'UAT-OFFER-'.$index.'-'.($offer+1),'quote_date'=>$today,'valid_until'=>$future,
                'delivery_days'=>'7','payment_terms'=>'30 days','evaluation_score'=>'85',
                'unit_price'=>[$requests[$index]=>number_format(100+10*$offer,2,'.','')],
                'gst_rate'=>[$requests[$index]=>'5.00'],
            ]);
        }
        $lowest=(int)procurement_comparison($pdo,$rfq,$today)[0]['id'];
    }

    $_SESSION['user']=$actors['checker'];
    select_procurement_quotation($pdo,$rfqIds[1],$lowest,'');
    $totals=procurement_quote_total($pdo,$lowest);
    $po=demo_transaction($pdo,function () use ($pdo,$office,$vendors,$requestIds,$lowest,$today,$future,$totals,$entryId,$checkerId,$product) {
        $pdo->prepare("INSERT INTO purchase_orders(po_number,requisition_id,quotation_id,vendor_id,office_id,order_date,delivery_date,
            payment_terms,subtotal,tax_amount,total_amount,status,approver_id,created_by,approved_by,approved_at,released_by,released_at)
            VALUES('UAT-PO-001',?,?,?,?,?,?,'30 days',?,?,?,'released',?,?,?,NOW(),?,NOW())")
            ->execute([$requestIds[2],$lowest,$vendors[0],$office,$today,$future,$totals['subtotal'],$totals['tax'],$totals['total'],
                $checkerId,$entryId,$checkerId,$checkerId]);
        $id=(int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO purchase_order_items(purchase_order_id,product_id,line_number,quantity,unit_price,gst_rate,
            taxable_amount,gst_amount,total_amount) VALUES(?,?,1,15,100,5,?,?,?)')
            ->execute([$id,$product,$totals['subtotal'],$totals['tax'],$totals['total']]);
        $lineId=(int)$pdo->lastInsertId();
        $pdo->prepare("INSERT INTO purchase_order_events(purchase_order_id,user_id,event,comment)
            VALUES(?,?,'released','UAT released purchase order fixture')")->execute([$id,$checkerId]);
        return [$id,$lineId];
    });
    $_SESSION['user']=$actors['entry'];
    $receipts=[];
    foreach ([1=>'4.000',2=>'2.000'] as $lot=>$quantity) {
        $receipts[]=record_goods_receipt($pdo,['id'=>$po[0]],$today,'UAT delivery note '.$lot,
            [$po[1]=>$quantity],[$po[1]=>'UAT-GRN-LOT-'.$lot],bin2hex(random_bytes(32)),[$po[1]=>$bin]);
    }
    $_SESSION['user']=$actors['qc'];
    $query=$pdo->prepare('SELECT id FROM goods_receipt_items WHERE goods_receipt_id=?');
    $query->execute([$receipts[0]]);
    inspect_goods_receipt_line($pdo,$receipts[0],(int)$query->fetchColumn(),[
        'date'=>$today,'decision'=>'accepted','defect_type'=>'','severity'=>'','comments'=>'UAT accepted sample',
    ]);
    return ['requisitions'=>$requestIds,'rfqs'=>$rfqIds,'purchase_order'=>$po[0],'receipts'=>$receipts];
}

function demo_sales_and_finance(PDO $pdo,array $actors,int $office,array $customers,array $products): array
{
    $today=date('Y-m-d');
    $_SESSION['user']=$actors['entry'];
    $input=[
        'customer_id'=>$customers[0],'valid_until'=>date('Y-m-d',strtotime('+30 days')),
        'notes'=>'UAT local B2B sale with dispatch, payment and return examples',
        'request_key'=>bin2hex(random_bytes(32)),
        'product_id'=>array_slice($products,0,2),'quantity'=>['5.000','2.000'],'unit_price'=>['100.00','125.00'],
    ];
    $quote=save_sales_quotation($pdo,0,$input);
    $other=save_sales_quotation($pdo,0,array_replace($input,[
        'customer_id'=>$customers[1],'notes'=>'UAT interstate draft quotation for IGST testing',
        'request_key'=>bin2hex(random_bytes(32)),
    ]));
    change_sales_quotation_status($pdo,$quote,'submit','UAT quotation submitted');
    $_SESSION['user']=$actors['admin'];
    change_sales_quotation_status($pdo,$quote,'approve','UAT quotation approved');
    $_SESSION['user']=$actors['entry'];
    $order=prepare_sales_order($pdo,$quote,$today);
    $_SESSION['user']=$actors['sales'];
    change_sales_order($pdo,find_sales_order($pdo,$order),'confirm',[]);
    $_SESSION['user']=$actors['entry'];
    change_sales_order($pdo,find_sales_order($pdo,$order),'request_qc',[]);
    $query=$pdo->prepare("SELECT id FROM extra_quality_checks WHERE sales_order_id=? ORDER BY id");
    $query->execute([$order]);
    $checks=$query->fetchAll(PDO::FETCH_COLUMN);
    $_SESSION['user']=$actors['qc'];
    foreach ($checks as $id) {
        demo_transaction($pdo,fn()=>inspect_extra_inventory_quality($pdo,(int)$id,[
            'decision'=>'accepted','inspected_on'=>$today,'comments'=>'UAT dispatch quality passed',
        ]));
    }
    $_SESSION['user']=$actors['entry'];
    change_sales_order($pdo,find_sales_order($pdo,$order),'dispatch',['dispatch_on'=>$today,'dispatch_vehicle'=>'UAT-CARRIER-001']);
    $invoice=change_sales_order($pdo,find_sales_order($pdo,$order),'invoice',[]);
    if (!$invoice) { throw new RuntimeException('The UAT dispatch did not produce an invoice.'); }
    record_sales_delivery($pdo,$order,[
        'delivered_on'=>$today,'received_by'=>'UAT Receiving Officer','reference'=>'UAT-POD-001',
    ],null);
    $invoiceItems=gst_sales_invoice_items($pdo,$invoice);
    $return=submit_sales_return($pdo,find_returnable_sale($pdo,$invoice),[
        'reason'=>'UAT return review sample','request_key'=>bin2hex(random_bytes(32)),
        'quantity'=>[$invoiceItems[0]['id']=>'1.000'],
    ]);
    $_SESSION['user']=$actors['admin'];
    $classifications=[];
    foreach ($invoiceItems as $item) { $classifications[$item['id']]=['hsn'=>$item['hsn_code'],'unit'=>'KGS']; }
    demo_transaction($pdo,function () use ($pdo,$office,$invoice,$classifications) {
        save_gst_seller_profile($pdo,$office,[
            'gstin'=>demo_gstin('19','UUUCU0000U'),'legal_name'=>'UAT Demo Seller Kolkata',
            'address1'=>'1 Demo Trade Road','locality'=>'Kolkata','pin'=>'700001',
        ]);
        save_gst_invoice_preparation($pdo,$invoice,[
            'document_number'=>'UAT-INV-001','supply_confirmed'=>'1',
            'buyer'=>['legal_name'=>'UAT Kolkata Packaging','address1'=>'2 Demo Receipt Road','locality'=>'Kolkata','pin'=>'700001'],
            'items'=>$classifications,
        ]);
        $mapping=[];
        foreach (array_keys(sales_gl_accounts()) as $index=>$account) { $mapping[$account]='UAT-GL-'.(100+$index); }
        save_sales_gl_mappings($pdo,$office,$mapping);
    });
    $_SESSION['user']=$actors['finance'];
    $payment=record_finance_receipt($pdo,$invoice,[
        'received_on'=>$today,'payment_method'=>'bank','external_reference'=>'UAT-BANK-001','notes'=>'Fictional bank reference',
        'request_key'=>bin2hex(random_bytes(32)),'amount'=>'100.00','allocation'=>[$invoice=>'100.00'],
    ]);
    return ['quotation'=>$quote,'interstate_draft'=>$other,'order'=>$order,'invoice'=>$invoice,'return'=>$return,'payment'=>$payment];
}

$demoRoot=realpath(dirname(ROOT).DIRECTORY_SEPARATOR.'JCI_JDP_UAT');
$live=require ROOT.'/config.php';
$db=$live['db'];
$demoDatabase='jci_jdp_uat';
if (!$demoRoot || $demoRoot===ROOT || is_file($demoRoot.'/config.php')
    || !is_file($demoRoot.'/index.php') || !preg_match('/^Require local\r?$/m',file_get_contents($demoRoot.'/.htaccess') ?: '')
    || !in_array($db['host'],['localhost','127.0.0.1'],true) || strcasecmp($db['name'],$demoDatabase)===0) {
    fwrite(STDERR,"The isolated local demo app directory is unavailable, configured already, or unsafe to seed.\n");
    exit(2);
}
$options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false];
$dsn="mysql:host={$db['host']};port={$db['port']};charset={$db['charset']}";
$server=new PDO($dsn,$db['user'],$db['password'],$options);
$created=false;
$stage='schema';
try {
    // An existing schema is never adopted, overwritten or reseeded.
    $server->exec('CREATE DATABASE jci_jdp_uat CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $created=true;
    $pdo=new PDO($dsn.';dbname='.$demoDatabase,$db['user'],$db['password'],$options);
    if (strcasecmp((string)$pdo->query('SELECT DATABASE()')->fetchColumn(),$demoDatabase)!==0) {
        throw new RuntimeException('Demo database selection failed.');
    }
    foreach (explode(';',file_get_contents(ROOT.'/database/schema.sql')) as $statement) {
        $statement=trim($statement);
        if ($statement!=='' && !preg_match('/\A(?:CREATE\s+DATABASE|USE)\s/i',$statement)) { $pdo->exec($statement); }
    }
    require ROOT.'/app/migrations.php';
    migrate_app($pdo);
    $db['name']=$demoDatabase;
    $config=[
        'app_name'=>'JCI JDP Local UAT','app_key'=>bin2hex(random_bytes(32)),'debug'=>false,
        'base_url'=>'http://127.0.0.1/JCI_JDP_UAT','db'=>$db,'demo_mode'=>true,
        'workflow_smtp_enabled'=>false,'procurement_report_enabled'=>false,'procurement_report_recipients'=>[],
        'workflow_sms'=>['enabled'=>false],'audit_backup'=>['enabled'=>false],'siem_syslog'=>['enabled'=>false],
    ];
    $path='demo-cli';
    $method='GET';
    foreach (['helpers','modules','account_recovery','party_onboarding','workflow','inventory_control',
        'inventory_locations','inventory_office_transfers','inventory_cycle_counts','tender_controls','procurement',
        'goods_receipts','sales_quotations','sales_orders','sales_delivery','inventory_extra_quality','credit_control',
        'receivables','finance_refunds','sales_returns','gst_invoice_preparation','supplier_invoice_matching',
        'supplier_gl_export','sales_gl'] as $module) {
        require_once ROOT.'/app/'.$module.'.php';
    }
    $password='JdpUat!7-'.bin2hex(random_bytes(6));
    $stage='masters';
    [$actors,$offices,$vendors,$customers,$department]=demo_accounts_and_masters($pdo,$password);
    $stage='inventory';
    [$products,$bins,$count,$transfer]=demo_inventory($pdo,$actors,$offices);
    $local=$offices['DPC-01'];
    $stage='procurement';
    $procurement=demo_procurement($pdo,$actors,$local,$vendors,$products[0],$bins[$local],$department);
    $stage='sales and finance';
    $sales=demo_sales_and_finance($pdo,$actors,$local,$customers,$products);

    $mismatches=(int)$pdo->query('SELECT COUNT(*) FROM product_stock s
        WHERE s.quantity<>COALESCE((SELECT SUM(b.quantity_on_hand) FROM inventory_batches b
        WHERE b.product_id=s.product_id AND b.office_id=s.office_id),0)')->fetchColumn();
    if ($mismatches!==0) { throw new RuntimeException('UAT batch and book stock do not reconcile.'); }

    $contents="<?php\nreturn ".var_export($config,true).";\n";
    $output=fopen($demoRoot.'/config.php','xb');
    if (!$output) { throw new RuntimeException('Could not configure the assembled UAT app.'); }
    try {
        if (fwrite($output,$contents)!==strlen($contents) || !fflush($output)) {
            throw new RuntimeException('The UAT configuration could not be fully written.');
        }
    } finally {
        fclose($output);
    }

    echo json_encode([
        'login'=>'http://127.0.0.1/JCI_JDP_UAT/login',
        'password'=>$password,
        'users'=>array_column($actors,'email'),
        'products'=>count($products),'vendors'=>count($vendors),'customers'=>count($customers),
        'cycle_count'=>$count,'transfer'=>$transfer,'procurement'=>$procurement,'sales'=>$sales,
        'inventory_mismatches'=>$mismatches,
    ],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES).PHP_EOL;
} catch (Throwable $error) {
    if (isset($pdo) && $pdo->inTransaction()) { $pdo->rollBack(); }
    if ($created && !is_file($demoRoot.'/config.php')) {
        // Only this invocation's newly created, fixed-name UAT schema is disposable.
        $server->exec('DROP DATABASE jci_jdp_uat');
    }
    fwrite(STDERR,'UAT seed failed at '.$stage.': '.$error->getMessage().PHP_EOL);
    exit(1);
}
