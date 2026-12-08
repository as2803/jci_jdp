<?php
require __DIR__.'/app/bootstrap.php';$uriPath=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH)??'/';$basePath=trim((string)(parse_url($config['base_url'],PHP_URL_PATH)??''),'/');if($basePath&&str_starts_with(trim($uriPath,'/'),$basePath))$uriPath=substr(trim($uriPath,'/'),strlen($basePath));$path=trim($uriPath,'/')?:'dashboard';$method=$_SERVER['REQUEST_METHOD'];
if (user()) {
    $sessionAccount = $pdo->prepare('SELECT password_hash,is_active,role_id,office_id FROM users WHERE id=?');
    $sessionAccount->execute([(int)user()['id']]);
    $sessionStatus = $sessionAccount->fetch();
    if (!$sessionStatus || !$sessionStatus['is_active']
        || !hash_equals($sessionStatus['password_hash'],(string)(user()['password_hash'] ?? ''))
        || (int)$sessionStatus['role_id']!==(int)user()['role_id'] || (int)$sessionStatus['office_id']!==(int)user()['office_id']) {
        $_SESSION=[];
        session_regenerate_id(true);
    }
}
require ROOT.'/app/account_recovery.php';
handle_account_recovery($pdo,$config,$path,$method);
require ROOT.'/app/workflow.php';
require ROOT.'/app/party_onboarding.php';
require ROOT.'/app/vendor_compliance.php';
require ROOT.'/app/vendor_performance.php';
require ROOT.'/app/receivables.php';
require ROOT.'/app/credit_control.php';
require ROOT.'/app/credit_limits.php';
require ROOT.'/app/credit_limit_settings.php';
require ROOT.'/app/credit_limit_views.php';
require ROOT.'/app/sales_orders.php';
require ROOT.'/app/inventory_cycle_counts.php';
require ROOT.'/app/modules.php';
require ROOT.'/app/inventory_control.php';
require ROOT.'/app/tender_controls.php';
require ROOT.'/app/procurement_email.php';
require ROOT.'/app/procurement_email_views.php';
require ROOT.'/app/procurement_rfq_views.php';
require ROOT.'/app/procurement_open_rfq.php';
require ROOT.'/app/procurement.php';
require ROOT.'/app/goods_receipts.php';
require ROOT.'/app/inventory_extra_quality.php';
require ROOT.'/app/quality_reports.php';
require ROOT.'/app/quality_capa.php';
require ROOT.'/app/sales_quotations.php';
require ROOT.'/app/sales_delivery.php';
require ROOT.'/app/sales_order_views.php';
require ROOT.'/app/sales_returns.php';
require ROOT.'/app/sales_return_views.php';
require ROOT.'/app/receivables_views.php';
require ROOT.'/app/finance_refunds.php';
require ROOT.'/app/finance_refund_views.php';
require ROOT.'/app/finance_credit_allocations.php';
require ROOT.'/app/finance_credit_allocation_views.php';
require ROOT.'/app/finance_writeoffs.php';
require ROOT.'/app/finance_writeoff_views.php';
require ROOT.'/app/audit_archive.php';
require ROOT.'/app/workflow_sms.php';
require ROOT.'/app/enterprise_admin.php';
require ROOT.'/app/enterprise_reporting.php';
require ROOT.'/app/procurement_delegations.php';
require ROOT.'/app/supplier_portal.php';
require ROOT.'/app/hierarchy.php';
require ROOT.'/app/requisition_approval.php';
require ROOT.'/app/requisition_form.php';
handle_hierarchy_routes($pdo,$path,$method);
if ($path==='requisitions/new' || $path==='requisitions/approval-route') {
    requisition_form($pdo,$path==='requisitions/approval-route',$method);
}
if ($path==='requisitions' && $method==='POST') {
    requisition_action($pdo);
}
require ROOT.'/app/inventory_locations.php';
if ($path==='inventory-locations') { inventory_locations_page($pdo,$method); }
if ($path==='inventory-putaway') {
    require ROOT.'/app/inventory_putaway.php';
    inventory_putaway_page($pdo,$method);
}
if ($path==='inventory-bin-transfers') {
    require ROOT.'/app/inventory_bin_transfers.php';
    inventory_bin_transfers_page($pdo,$method);
}
if ($path==='inventory-transfers') {
    require ROOT.'/app/inventory_office_transfers.php';
    warehouse_transfers_page($pdo,$method);
}
if ($path==='inventory-cycle-counts') { inventory_cycle_counts_page($pdo,$method); }
if ($path==='inventory-age-recovery') {
    require ROOT.'/app/inventory_age_recovery.php';
    require ROOT.'/app/inventory_age_recovery_views.php';
    inventory_age_recovery_page($pdo,$method);
}
if ($path==='inventory-finance-reconciliation') {
    require ROOT.'/app/inventory_finance_review.php';
    inventory_finance_review_page($pdo,$method);
}
if ($path==='sales-gl') {
    require ROOT.'/app/supplier_invoice_matching.php';
    require ROOT.'/app/supplier_gl_export.php';
    require ROOT.'/app/sales_gl.php';
    require ROOT.'/app/sales_gl_views.php';
    sales_gl_page($pdo,$method);
}
if (in_array($path,['supplier-invoice-matching','supplier-payables','supplier-gl-export'],true)) {
    require ROOT.'/app/supplier_invoice_matching.php';
    if ($path==='supplier-gl-export') {
        require ROOT.'/app/supplier_gl_export.php';
        supplier_gl_page($pdo,$method);
    }
    if ($path==='supplier-payables') { supplier_payables_page($pdo,$method); }
    supplier_invoice_match_page($pdo,$method);
}
if ($path==='gst-invoices') {
    require ROOT.'/app/gst_invoice_preparation.php';
    gst_invoice_page($pdo,$method);
}
inventory_control_routes($pdo,$path,$method);
if ($path==='inventory-quality') { extra_quality_page($pdo,$method); }
handle_goods_receipt_routes($pdo,$path,$method);
handle_quality_report($pdo,$path,$method);
handle_quality_capa($pdo,$path,$method);
handle_sales_quotations($pdo,$path,$method);
handle_sales_orders($pdo,$path,$method);
handle_sales_returns($pdo,$path,$method);
handle_receivables($pdo,$path,$method);
handle_finance_refunds($pdo,$path,$method);
handle_finance_credit_allocations($pdo,$path,$method);
handle_finance_writeoffs($pdo,$path,$method);
handle_credit_control($pdo,$path,$method);
handle_credit_limit_requests($pdo,$path,$method);
handle_finance_approval_settings($pdo,$path,$method);
handle_party_onboarding($pdo,$path,$method);
handle_vendor_compliance($pdo,$path,$method);
handle_vendor_performance($pdo,$path,$method);
handle_workflow_pages($pdo,$path,$method);
if ($path==='operations-status') {
    require ROOT.'/app/operations_status.php';
    operations_status_page($pdo,$config,$method);
}
handle_audit_controls($pdo,$path,$method);
handle_bi_credentials($pdo,$path,$method);
handle_enterprise_reporting($pdo,$path,$method);
handle_procurement_delegation_routes($pdo,$path,$method);
if($path==='login'&&$method==='POST'){verify_csrf();$q=$pdo->prepare("SELECT u.*,r.code role_code,r.name role_name,o.name office_name,o.type office_type,CASE WHEN o.type='RO' THEN o.id ELSE o.region_id END region_id FROM users u JOIN roles r ON r.id=u.role_id JOIN offices o ON o.id=u.office_id WHERE u.email=? AND u.is_active=1");$q->execute([strtolower(trim($_POST['email']??''))]);$x=$q->fetch();if($x&&password_verify($_POST['password']??'',$x['password_hash'])){session_regenerate_id(true);$_SESSION['user']=$x;$pdo->prepare('UPDATE users SET last_login_at=NOW() WHERE id=?')->execute([$x['id']]);audit($pdo,'login','user',$x['id']);go('dashboard');}flash('Email or password was not recognized.','error');go('login');}
if($path==='logout'&&$method==='POST'){verify_csrf();if(user())audit($pdo,'logout','user',user()['id']);$_SESSION=[];session_destroy();go('login');}
if($path==='login'){auth_layout('Sign in','Welcome back','Sign in with your work account to continue.',function(){?><form method="post"><input type="hidden" name="_csrf" value="<?=e(csrf())?>"><label>Work email<input name="email" type="email" required autocomplete="username" placeholder="name@jci.gov.in"></label><label>Password<input name="password" type="password" required autocomplete="current-password" placeholder="Enter your password"></label><button class="btn">Sign in <span aria-hidden="true">→</span></button></form><a class="forgot" href="<?=e(url('forgot-password'))?>">Forgot password?</a><?php });exit;}if($path==='open-supplier-quote'){open_rfq_supplier_portal($pdo,$method);exit;}if($path==='supplier-quote'){handle_supplier_quote_portal($pdo,$path,$method);exit;}if($path==='supplier-po-ack'){handle_supplier_po_ack($pdo);exit;}auth();require_access('dashboard');
handle_procurement_routes($pdo,$path,$method);
if($path==='dashboard'){[$of,$rg]=scope();$where=$of?' AND r.office_id=?':($rg?' AND (o.id=? OR o.region_id=?)':'');$args=$of?[$of]:($rg?[$rg,$rg]:[]);$q=$pdo->prepare("SELECT r.status,COUNT(*) n FROM requisitions r JOIN offices o ON o.id=r.office_id WHERE 1=1 $where GROUP BY r.status");$q->execute($args);$stats=['pending'=>0,'approved'=>0,'rejected'=>0];foreach($q as $x)$stats[$x['status']]=(int)$x['n'];$q=$pdo->prepare("SELECT r.*,o.name office_name,u.name requester,p.sku product_sku,p.name product_name,v.name vendor_name,(SELECT GROUP_CONCAT(CONCAT(rp.sku,CHAR(32),CHAR(45),CHAR(32),rp.name) ORDER BY ri.line_number) FROM requisition_items ri JOIN products rp ON rp.id=ri.product_id WHERE ri.requisition_id=r.id) product_summary,au.name approved_by_name,ap.name assigned_approver_name FROM requisitions r JOIN offices o ON o.id=r.office_id JOIN users u ON u.id=r.created_by LEFT JOIN products p ON p.id=r.product_id LEFT JOIN users au ON au.id=r.approved_by LEFT JOIN users ap ON ap.id=r.approver_id LEFT JOIN vendors v ON v.id=r.vendor_id WHERE 1=1 $where ORDER BY r.created_at DESC LIMIT 6");$q->execute($args);$recent=$q->fetchAll();$q=$pdo->prepare('SELECT COUNT(*) FROM product_stock s JOIN offices o ON o.id=s.office_id WHERE s.quantity>0'.($of?' AND s.office_id=?':($rg?' AND (o.id=? OR o.region_id=?)':'')));$q->execute($args);$stock=$q->fetchColumn();$q=$pdo->prepare('SELECT COUNT(*) FROM vendors v WHERE active=1'.($of?' AND (v.office_id=? OR v.office_id IS NULL)':($rg?' AND (v.office_id IS NULL OR v.office_id=? OR v.office_id IN (SELECT id FROM offices WHERE region_id=?))':'')));$q->execute($of?[$of]:($rg?[$rg,$rg]:[]));$vendors=$q->fetchColumn();$roleCode=user()['role_code'];$context=match($roleCode){'ADMIN','HO_MANAGER'=>'Head Office enterprise view across the organization.','RO_MANAGER'=>'Regional portfolio for your Regional Office and its DPCs.','DPC_OFFICER'=>'Local operations for your assigned DPC.','APPROVER'=>'Approval desk for requests in your assigned scope.','AUDITOR'=>'Read-only oversight and audit activity for your scope.',default=>'Operations snapshot for your assigned office.'};$activityLabel='MONTH-TO-DATE SALES';$activityValue='₹ 0.00';$activityFoot='Recorded sales value';$showActivity=can_access('sales');if($roleCode==='APPROVER'){$aq=$pdo->prepare("SELECT COUNT(*) FROM requisitions r JOIN offices o ON o.id=r.office_id WHERE r.status='pending' AND r.created_by<>? $where");$aq->execute([user()['id'],...$args]);$activityLabel='AWAITING YOUR REVIEW';$activityValue=(string)(int)$aq->fetchColumn();$activityFoot='Requests awaiting your decision';$showActivity=can_access('procurement');}elseif($roleCode==='AUDITOR'){$aq=$pdo->prepare('SELECT COUNT(*) FROM audit_logs a'.($of?' WHERE a.office_id=?':($rg?' JOIN offices o ON o.id=a.office_id WHERE o.id=? OR o.region_id=?':'')));$aq->execute($of?[$of]:($rg?[$rg,$rg]:[]));$activityLabel='AUDIT EVENTS';$activityValue=number_format((int)$aq->fetchColumn());$activityFoot='Recorded actions';$showActivity=can_access('audit');}else{$sa="SELECT COALESCE(SUM(net_payable),0) FROM sales_invoices i JOIN offices o ON o.id=i.office_id WHERE i.invoice_date>=DATE_FORMAT(CURDATE(),'%Y-%m-01')";$saArgs=[];if($of){$sa.=' AND i.office_id=?';$saArgs[]=$of;}elseif($rg){$sa.=' AND (i.office_id=? OR o.region_id=?)';$saArgs[]=$rg;$saArgs[]=$rg;}$aq=$pdo->prepare($sa);$aq->execute($saArgs);$activityValue='₹ '.number_format((float)$aq->fetchColumn(),2);}layout('Overview',function()use($stats,$recent,$stock,$vendors,$context,$activityLabel,$activityValue,$activityFoot,$showActivity){?><div class="hero dashboard-hero"><div class="dashboard-hero-head"><small>OPERATIONS SNAPSHOT · <?=e(user()['role_name'])?></small><span class="dashboard-date"><?=e(date('l, j F Y'))?></span></div><h2>Good <?=date('H')<12?'morning':(date('H')<17?'afternoon':'evening')?>, <?=e(strtok(user()['name'],' '))?></h2><p><?=e($context)?></p><div class="dashboard-actions"><?php if(can_access('procurement','create')):?><a href="<?=e(url('requisitions/new'))?>">＋ New requisition</a><?php endif;?><?php if(can_access('sales')):?><a href="<?=e(url('sales'))?>">Open sales →</a><?php endif;?><?php if(can_access('reports')):?><a href="<?=e(url('reports'))?>">View reports →</a><?php endif;?></div><strong>J</strong></div><div class="metrics dashboard-metrics"><?php if(can_access('procurement')):?><article><small>AWAITING APPROVAL</small><b><?=$stats['pending']?></b><span>Purchase requisitions</span></article><article><small>APPROVED REQUESTS</small><b><?=$stats['approved']?></b><span>Ready for procurement</span></article><?php endif;?><?php if(can_access('inventory')):?><article><small>STOCK ON HAND</small><b><?=number_format((float)$stock)?></b><span>Units in your scope</span></article><?php endif;?><?php if($showActivity):?><article><small><?=e($activityLabel)?></small><b><?=e($activityValue)?></b><span><?=e($activityFoot)?></span></article><?php endif;?></div><?php if(can_access('procurement')):?><div class="section dashboard-section"><div><h3>Recent requisitions</h3><p>Latest procurement activity in your scope</p></div><a href="<?=e(url('requisitions'))?>">View all →</a></div><div class="card"><?php req_table($recent);?></div><?php endif;?><div class="notes dashboard-notes"><div><b>◎　Organization-wide visibility</b><p>Records are scoped to your assigned office and regional hierarchy.</p></div><div><b>◷　Audit-ready workflow</b><p>Key approvals and account actions are recorded in the audit trail.</p></div></div><?php });exit;}
if($path==='requisitions/receive'&&$method==='POST'){
require_access('procurement','view');
require_access('procurement','create');
verify_csrf();
$id=(int)filter_var($_POST['id']??null,FILTER_VALIDATE_INT);
$requisition=requisition_receiving_record($pdo,$id);
if (!$requisition || !can_enter_requisition_receiving($requisition)) {
    http_response_code(403);
    exit('Only the requester or staff assigned to the requester’s office can enter Order Receiving Details.');
}
$returnPage=max(1,(int)($_POST['return_page']??1));$returnSearch=substr(trim((string)($_POST['return_q']??'')),0,200);$returnUrl='requisitions?'.http_build_query(['page'=>$returnPage,'q'=>$returnSearch]);$receiveUrl='requisitions/receive?'.http_build_query(['id'=>$id,'page'=>$returnPage,'q'=>$returnSearch]);$receiveDate=(string)($_POST['receive_date']??'');$vendorId=(int)($_POST['vendor_id']??0);$vendorInvoiceNumber=trim((string)($_POST['vendor_invoice_number']??''));if(!valid_iso_date($receiveDate)||$receiveDate>date('Y-m-d')){flash('Enter a valid order receive date that is not in the future.','error');go($receiveUrl);}if($vendorId<1||$vendorInvoiceNumber===''||strlen($vendorInvoiceNumber)>100){flash('Select a vendor and enter a valid invoice number.','error');go($receiveUrl);}$vendorCheck=$pdo->prepare('SELECT id FROM vendors WHERE id=? AND active=1');$vendorCheck->execute([$vendorId]);if(!$vendorCheck->fetchColumn()){flash('Select an active vendor.','error');go($receiveUrl);}$lineIds=$_POST['line_id']??[];$receiveQuantities=$_POST['received_quantity']??[];$receiveRates=$_POST['received_rate']??[];$valid=is_array($lineIds)&&is_array($receiveQuantities)&&is_array($receiveRates)&&count($lineIds)>0&&count($lineIds)===count($receiveQuantities)&&count($lineIds)===count($receiveRates);$lineQuery=$pdo->prepare('SELECT id,product_id FROM requisition_items WHERE requisition_id=? ORDER BY line_number');$lineQuery->execute([$id]);$lineRows=$lineQuery->fetchAll();$expected=array_map(fn($row)=>(int)$row['id'],$lineRows);$productByLine=[];foreach($lineRows as $lineRow)$productByLine[(int)$lineRow['id']]=(int)$lineRow['product_id'];$submitted=[];if($valid)foreach($lineIds as $rawId){if(!is_scalar($rawId)){$valid=false;break;}$submitted[]=(int)$rawId;}$expectedSorted=$expected;$submittedSorted=$submitted;sort($expectedSorted);sort($submittedSorted);if(!$valid||$expectedSorted!==$submittedSorted){flash('The receive rows do not match this requisition. Reload the receive page and try again.','error');go($receiveUrl);}$receiveTotal=0.0;$receivedLines=[];$hasReceivedQuantity=false;foreach($lineIds as $index=>$lineId){$rawQty=$receiveQuantities[$index]??null;$rawRate=$receiveRates[$index]??null;if(!is_scalar($rawQty)||!is_scalar($rawRate)){flash('Enter valid receive quantities and rates.','error');go($receiveUrl);}$qtyText=trim((string)$rawQty);$rateText=trim((string)$rawRate);if($qtyText===''&&$rateText===''){$qty=null;$rate=null;}elseif($qtyText===''||$rateText===''||!is_numeric($qtyText)||!is_numeric($rateText)){flash('Enter both receive quantity and receive rate for each completed line.','error');go($receiveUrl);}else{$qty=(float)$qtyText;$rate=(float)$rateText;if($qty<0||floor($qty)!==$qty||$qty>99999999999.999||$rate<0||$rate>999999999999.99||$qty*$rate>999999999999.99){flash('Receive quantities must be whole numbers and rates must be valid non-negative values.','error');go($receiveUrl);}$receiveTotal+=round($qty*$rate,2);if($qty>0)$hasReceivedQuantity=true;}$receivedLines[]=['line_id'=>(int)$lineId,'product_id'=>$productByLine[(int)$lineId],'quantity'=>$qty,'rate'=>$rate];}if(!$hasReceivedQuantity){flash('Enter at least one positive receive quantity before saving receipt.','error');go($receiveUrl);}if($receiveTotal>999999999999.99){flash('The total received amount is too large.','error');go($receiveUrl);}$pdo->beginTransaction();
try {
    $locked=requisition_receiving_record($pdo,$id,true);
    if (!$locked || !can_enter_requisition_receiving($locked)) {
        $pdo->rollBack();
        http_response_code(403);
        exit('Only the requester or staff assigned to the requester’s office can enter Order Receiving Details.');
    }
    if ($locked['receive_date']!==null || $locked['status']!=='approved') {$pdo->rollBack();flash('Only an approved requisition awaiting a receipt can be received.','error');go($returnUrl);}$order=$pdo->prepare("SELECT id FROM purchase_orders WHERE requisition_id=? AND status<>'cancelled' ORDER BY id DESC LIMIT 1");
$order->execute([$id]);
if($purchaseOrderId=$order->fetchColumn()){
    $pdo->rollBack();
    flash('Receive deliveries for this purchase order through the goods receipt and inspection workflow.','error');
    go('purchase-order?id='.(int)$purchaseOrderId);
}
if ($tenderId=tender_for_requisition($pdo,$id)) {
    $pdo->rollBack();
    flash('Receive this requisition through the awarded tender and its purchase order.','error');
    go('rfq-view?id='.$tenderId);
}
$batches=$_POST['receipt_batch']??[];
$receiveBins=$_POST['receipt_bin']??[];
if(!is_array($batches)||!is_array($receiveBins))throw new DomainException('Reload the receipt form and check the batch and bin fields.');
queue_direct_receipt_quality($pdo,(int)$locked['office_id'],$receiveDate,$receivedLines,$batches,$receiveBins);
$update=$pdo->prepare('UPDATE requisition_items SET received_quantity=?,received_rate=? WHERE id=? AND requisition_id=?');
foreach($receivedLines as $line){
    $update->execute([$line['quantity'],$line['rate'],$line['line_id'],$id]);
}
$pdo->prepare('UPDATE requisitions SET receive_date=?,vendor_id=?,vendor_invoice_number=? WHERE id=?')->execute([$receiveDate,$vendorId,$vendorInvoiceNumber,$id]);audit($pdo,'receive_update','requisition',$id,['received_amount'=>$receiveTotal,'vendor_id'=>$vendorId,'vendor_invoice_number'=>$vendorInvoiceNumber,'lines'=>count($receivedLines)]);$nextPage=inventory_office_visible($pdo,(int)$locked['office_id'])?'inventory-quality?requisition_id='.$id:$receiveUrl;$pdo->commit();}catch(DomainException $e){if($pdo->inTransaction())$pdo->rollBack();flash($e->getMessage(),'error');go($receiveUrl);}catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();error_log($e->getMessage());flash('The direct receipt could not be saved. No stock was changed.','error');go($receiveUrl);}flash('Receipt saved. Received batches are on hold for quality inspection.');go($nextPage);}if(in_array($path,['requisitions/view','requisitions/receive','inventory/requisition-view'],true)){$receiveMode=$path==='requisitions/receive';$inventoryView=$path==='inventory/requisition-view';if($receiveMode){require_access('procurement','view');require_access('procurement','create');}elseif($inventoryView)require_access('inventory','view');else require_access('procurement','view');$id=(int)($_GET['id']??0);[$of,$rg]=scope();$sql='SELECT r.*,o.name office_name,u.name requester,ap.name assigned_approver_name,au.name approved_by_name,v.name vendor_name,u.office_id AS requester_office_id FROM requisitions r JOIN offices o ON o.id=r.office_id JOIN users u ON u.id=r.created_by LEFT JOIN users ap ON ap.id=r.approver_id LEFT JOIN users au ON au.id=r.approved_by LEFT JOIN vendors v ON v.id=r.vendor_id WHERE r.id=?';$args=[$id];if(!$receiveMode&&!$inventoryView){$sql.=requisition_read_scope($of,$rg,$args);}elseif($inventoryView&&$of!==null){$sql.=' AND r.office_id=?';$args[]=$of;}elseif($inventoryView&&$rg!==null){$sql.=' AND (o.id=? OR o.region_id=?)';$args[]=$rg;$args[]=$rg;}$q=$pdo->prepare($sql);$q->execute($args);$requisition=$q->fetch();if(!$requisition){http_response_code(404);exit('Requisition not found in your permitted scope.');}
if ($receiveMode && !can_enter_requisition_receiving($requisition)) {
    http_response_code(403);
    exit('Only the requester or staff assigned to the requester’s office can enter Order Receiving Details.');
}
if ($receiveMode && ($tenderId=tender_for_requisition($pdo,$id))) {
    flash('Receive this requisition through the awarded tender and its purchase order.','error');
    go('rfq-view?id='.$tenderId);
}
$q=$pdo->prepare('SELECT ri.*,p.sku,p.name product_name,p.unit FROM requisition_items ri JOIN products p ON p.id=ri.product_id WHERE ri.requisition_id=? ORDER BY ri.line_number');$q->execute([$id]);$requisitionItems=$q->fetchAll();$vendors=$pdo->query('SELECT id,name,vendor_code FROM vendors WHERE active=1 ORDER BY name')->fetchAll();$returnPage=max(1,(int)($_GET['page']??1));$returnSearch=substr(trim((string)($_GET['q']??'')),0,200);$returnUrl='requisitions?'.http_build_query(['page'=>$returnPage,'q'=>$returnSearch]);$selectedVendorId=(int)($_GET['vendor_id']??($requisition['vendor_id']??0));$canReceive=$receiveMode&&$requisition['status']==='approved'&&$requisition['receive_date']===null;$receiveBins=$canReceive?inventory_bins_for_office($pdo,(int)$requisition['office_id']):[];$receiveTotal=0.0;foreach($requisitionItems as $line)if($line['received_quantity']!==null&&$line['received_rate']!==null)$receiveTotal+=round((float)$line['received_quantity']*(float)$line['received_rate'],2);$showDecision = !$receiveMode && !$inventoryView && $requisition['status']==='pending';
$decision = $showDecision && can_access('procurement','approve')
    ? requisition_review_assignment($pdo,requisition_approval_context($pdo),$requisition,(int)user()['id'])
    : null;
layout($receiveMode?'Order Receiving Details':($inventoryView?'Add Operation Cost':'Requisition details'),function()use($requisition,$requisitionItems,$vendors,$selectedVendorId,$canReceive,$receiveBins,$receiveTotal,$id,$receiveMode,$inventoryView,$returnPage,$returnSearch,$returnUrl,$showDecision,$decision){?><div class="card requisition-detail-card"><div class="section"><div><h3><?=e($requisition['title'])?></h3><p>JDP-<?=e(date('dmy',strtotime($requisition['created_at'])))?>-<?=str_pad((string)$requisition['id'],5,'0',STR_PAD_LEFT)?></p></div><em class="<?=e($requisition['status'])?>"><?=e(strtoupper($requisition['status']))?></em></div><div class="requisition-detail-grid"><div><small>REQUESTING DPC</small><b><?=e($requisition['office_name'])?></b></div><div><small>REQUESTED BY</small><b><?=e($requisition['requester'])?></b></div><div><small>REQUIRED BY</small><b><?=e($requisition['required_date']?:'—')?></b></div><div><small>APPROVER</small><b><?=e($requisition['assigned_approver_name']?:'—')?></b></div><div><small>ORDER RECEIVE DATE</small><?php if($canReceive):?><input class="receive-date" type="date" name="receive_date" form="requisition-receive-form" value="<?=e($requisition['receive_date']??'')?>" max="<?=date('Y-m-d')?>" required><?php else:?><b><?=e($requisition['receive_date']?:'—')?></b><?php endif;?></div><div><small>VENDOR</small><?php if($canReceive):?><select class="receive-date" name="vendor_id" form="requisition-receive-form" required><option value="">Select vendor</option><?php foreach($vendors as $vendor):?><option value="<?=$vendor['id']?>" <?=$selectedVendorId===(int)$vendor['id']?'selected':''?>><?=e($vendor['name'].' · '.$vendor['vendor_code'])?></option><?php endforeach;?><option value="others">Others — create vendor</option></select><?php else:?><b><?=e($requisition['vendor_name']??'—')?></b><?php endif;?></div><div><small>INVOICE NUMBER</small><?php if($canReceive):?><input class="receive-date" type="text" name="vendor_invoice_number" form="requisition-receive-form" maxlength="100" value="<?=e($requisition['vendor_invoice_number']??'')?>" placeholder="Enter invoice number" required><?php else:?><b><?=e($requisition['vendor_invoice_number']?:'—')?></b><?php endif;?></div><?php if($requisition['approved_by_name']):?><div><small><?=e($requisition['status']==='approved'?'APPROVED BY':'RETURNED BY')?></small><b><?=e($requisition['approved_by_name'])?></b></div><?php endif;?></div><?php if($canReceive):?><form id="requisition-receive-form" method="post" action="<?=e(url('requisitions/receive?id='.$id))?>" class="requisition-receive-form"><input type="hidden" name="_csrf" value="<?=e(csrf())?>"><input type="hidden" name="id" value="<?=$id?>"><input type="hidden" name="return_page" value="<?=$returnPage?>"><input type="hidden" name="return_q" value="<?=e($returnSearch)?>"><?php endif;?><div class="scroll"><table class="requisition-detail-table"><thead><tr><th>SL. NO.</th><th>PRODUCT</th><th>ORDER QUANTITY</th><th>RECEIVE QUANTITY</th><th>ORDER RATE (INR)</th><th>RECEIVE RATE (INR)</th><th>LINE TOTAL (INR)</th><th>REMARKS</th></tr></thead><tbody><?php foreach($requisitionItems as $item):$receivedQty=$item['received_quantity']===null?null:(float)$item['received_quantity'];$receivedRate=$item['received_rate']===null?null:(float)$item['received_rate'];$lineTotal=round(($receivedQty??0)*($receivedRate??0),2);?><tr><td><?=number_format($item['line_number'])?></td><td><b><?=e($item['product_name'])?></b><small><?=e($item['sku'])?></small></td><td><?=number_format((float)$item['quantity'],0).' '.e($item['unit'])?></td><td><?php if($canReceive):?><input class="receive-quantity" name="received_quantity[]" type="number" min="0" step="1" value="<?=e($item['received_quantity']??'')?>" aria-label="Receive quantity for <?=e($item['product_name'])?>"><label>Supplier batch<input name="receipt_batch[<?=(int)$item['id']?>]" maxlength="80"></label>
<?php if($receiveBins):?><label>Destination bin<select name="receipt_bin[<?=(int)$item['id']?>]"><option value="">Select bin</option>
<?php foreach($receiveBins as $bin):?><option value="<?=(int)$bin['id']?>"><?=e($bin['warehouse_code'].' / '.$bin['code'].' '.$bin['name'])?></option><?php endforeach;?>
</select></label><?php endif;?><?php else:?><?=e($item['received_quantity']===null?'—':number_format($receivedQty,0).' '.(string)$item['unit'])?><?php endif;?></td><td>₹ <?=number_format((float)($item['unit_rate']??0),2)?></td><td><?php if($canReceive):?><input class="receive-rate" name="received_rate[]" type="number" min="0" step="0.01" value="<?=e($item['received_rate']??'')?>" aria-label="Receive rate for <?=e($item['product_name'])?>"><?php else:?><?=e($item['received_rate']===null?'—':'₹ '.number_format($receivedRate,2))?><?php endif;?></td><td class="receive-line-total" data-total="<?=number_format($lineTotal,2,'.','')?>">₹ <?=number_format($lineTotal,2)?></td><td><?=e($item['remarks']?:'—')?><input type="hidden" name="line_id[]" value="<?=$item['id']?>"></td></tr><?php endforeach;if(!$requisitionItems):?><tr><td colspan="8" class="empty">No product lines recorded.</td></tr><?php endif;?></tbody><tfoot><tr><th colspan="6">Total receive amount</th><th colspan="2" id="receive-total" data-total="<?=number_format($receiveTotal,2,'.','')?>">₹ <?=number_format($receiveTotal,2)?></th></tr></tfoot></table></div><?php if($canReceive):?><div class="receive-save-actions"><button class="btn" type="submit">Save receive details</button></div></form><script>
const receiveRows=[...document.querySelectorAll('.requisition-detail-table tbody tr')];function refreshReceiveTotals(){let total=0;receiveRows.forEach(row=>{const qty=Number(row.querySelector('.receive-quantity')?.value)||0,rate=Number(row.querySelector('.receive-rate')?.value)||0,lineTotal=Math.round(qty*rate*100)/100,cell=row.querySelector('.receive-line-total');if(!cell)return;cell.dataset.total=lineTotal.toFixed(2);cell.textContent='₹ '+lineTotal.toLocaleString('en-IN',{minimumFractionDigits:2,maximumFractionDigits:2});total+=lineTotal;});const totalCell=document.getElementById('receive-total');totalCell.dataset.total=total.toFixed(2);totalCell.textContent='₹ '+total.toLocaleString('en-IN',{minimumFractionDigits:2,maximumFractionDigits:2});}document.querySelectorAll('.receive-quantity,.receive-rate').forEach(input=>input.addEventListener('input',refreshReceiveTotals));const receiveVendor=document.querySelector('[name=vendor_id]');if(receiveVendor)receiveVendor.addEventListener('change',()=>{if(receiveVendor.value==='others')window.location.href=<?=json_encode(url('vendors?return_to='.rawurlencode('requisitions/receive?'.http_build_query(['id'=>$id,'page'=>$returnPage,'q'=>$returnSearch]))))?>;});
</script><?php endif;?>
<?php if ($showDecision): ?>
    <section class="requisition-justification-view" aria-labelledby="requisition-review-heading">
        <h4 id="requisition-review-heading">Requisition approval</h4>
        <?php if ($decision): ?>
            <?php render_requisition_decision($id,true); ?>
        <?php elseif ((int)$requisition['created_by']===(int)user()['id']): ?>
            <p>Another eligible user must approve a requisition you submitted.</p>
        <?php elseif ((int)$requisition['approver_id']===(int)user()['id']): ?>
            <p>This assignment requires the configured office, designation and Procurement approval permission. Ask Head Office or an administrator to review the route.</p>
        <?php elseif ($requisition['assigned_approver_name']): ?>
            <p>The assigned approver can record the decision while this requisition is pending.</p>
        <?php else: ?>
            <p>Head Office or an administrator can assign an eligible approver from the Procurement list.</p>
        <?php endif; ?>
    </section>
<?php endif; ?>
</div><?php }, $inventoryView ? ['inventory', 'Inventory'] : [$returnUrl, 'Procurement']);exit;}if($path==='requisitions'){require_access('procurement','view');[$of,$rg]=scope();$search=trim((string)($_GET['q']??''));$args=[];$filters=' WHERE 1=1'.requisition_read_scope($of,$rg,$args);if($search!==''){$filters.=" AND (CONCAT('JDP-',DATE_FORMAT(r.created_at,'%d%m%y'),'-',LPAD(r.id,5,'0')) LIKE ? OR r.title LIKE ? OR o.name LIKE ? OR u.name LIKE ? OR COALESCE(v.name,'') LIKE ? OR r.status LIKE ? OR COALESCE(ap.name,'') LIKE ? OR EXISTS(SELECT 1 FROM requisition_items sri JOIN products sp ON sp.id=sri.product_id WHERE sri.requisition_id=r.id AND (sp.name LIKE ? OR sp.sku LIKE ? OR COALESCE(sri.remarks,'') LIKE ?)))";$searchLike='%'.$search.'%';array_push($args,$searchLike,$searchLike,$searchLike,$searchLike,$searchLike,$searchLike,$searchLike,$searchLike,$searchLike,$searchLike);}$countSql='SELECT COUNT(*) FROM requisitions r JOIN offices o ON o.id=r.office_id JOIN users u ON u.id=r.created_by LEFT JOIN users ap ON ap.id=r.approver_id LEFT JOIN vendors v ON v.id=r.vendor_id'.$filters;$countQuery=$pdo->prepare($countSql);$countQuery->execute($args);$totalRequisitions=(int)$countQuery->fetchColumn();$perPage=5;$pageCount=max(1,(int)ceil($totalRequisitions/$perPage));$page=max(1,min($pageCount,(int)($_GET['page']??1)));$offset=($page-1)*$perPage;$sql='SELECT r.*,o.name office_name,u.name requester,u.office_id AS requester_office_id,p.sku product_sku,p.name product_name,v.name vendor_name,(SELECT GROUP_CONCAT(CONCAT(rp.sku,CHAR(32),CHAR(45),CHAR(32),rp.name) ORDER BY ri.line_number) FROM requisition_items ri JOIN products rp ON rp.id=ri.product_id WHERE ri.requisition_id=r.id) product_summary,au.name approved_by_name,ap.name assigned_approver_name FROM requisitions r JOIN offices o ON o.id=r.office_id JOIN users u ON u.id=r.created_by LEFT JOIN products p ON p.id=r.product_id LEFT JOIN users au ON au.id=r.approved_by LEFT JOIN users ap ON ap.id=r.approver_id LEFT JOIN vendors v ON v.id=r.vendor_id'.$filters.' ORDER BY r.created_at DESC,r.id DESC LIMIT '.$perPage.' OFFSET '.$offset;$q=$pdo->prepare($sql);$q->execute($args);$rows=$q->fetchAll();$pageUrl=fn(int $target)=>url('requisitions?'.http_build_query(['page'=>$target,'q'=>$search]));layout('Procurement',function()use($rows,$totalRequisitions,$page,$pageCount,$pageUrl,$search){?><div class="card"><div class="section requisition-list-heading"><div><h3>Purchase requisitions</h3><p><?=number_format($totalRequisitions)?> <?=$search!==''?'matching':'records in your organization scope'?> · page <?=$page?> of <?=$pageCount?></p></div><form method="get" class="requisition-search"><input type="search" name="q" value="<?=e($search)?>" placeholder="Search by anything" aria-label="Search requisitions by any detail"><button class="btn">Search</button><?php if($search!==''):?><a href="<?=e(url('requisitions'))?>">Clear</a><?php endif;?></form></div><?php req_table($rows,true);?><nav class="requisition-pagination" aria-label="Requisition pages"><span>Showing <?=number_format($totalRequisitions?($page-1)*5+1:0)?>–<?=number_format(min($page*5,$totalRequisitions))?> of <?=number_format($totalRequisitions)?></span><div><a class="btn btn-light <?=$page<=1?'disabled':''?>" href="<?=e($pageUrl(max(1,$page-1)))?>" aria-disabled="<?=$page<=1?'true':'false'?>">Previous</a><?php for($n=1;$n<=$pageCount;$n++):?><a class="btn <?=$n===$page?'active':''?>" href="<?=e($pageUrl($n))?>" <?=$n===$page?'aria-current="page"':''?>><?=$n?></a><?php endfor;?><a class="btn btn-light <?=$page>=$pageCount?'disabled':''?>" href="<?=e($pageUrl(min($pageCount,$page+1)))?>" aria-disabled="<?=$page>=$pageCount?'true':'false'?>">Next</a></div></nav></div><?php });exit;}if($path==='vendors'||$path==='inventory'){[$of,$rg]=scope();if($path==='vendors'){$sql='SELECT v.*,o.name office_name FROM vendors v LEFT JOIN offices o ON o.id=v.office_id WHERE 1=1';$a=[];if($of){$sql.=' AND (v.office_id=? OR v.office_id IS NULL)';$a[]=$of;}elseif($rg){$sql.=' AND (o.region_id=? OR v.office_id IS NULL)';$a[]=$rg;}$sql.=' ORDER BY v.name';$q=$pdo->prepare($sql);$q->execute($a);$rows=$q->fetchAll();layout('Vendors',function()use($rows){?><div class="card"><div class="section"><div><h3>Vendor register</h3><p>Supplier records visible in your scope</p></div></div><div class="scroll"><table><tr><th>VENDOR</th><th>GSTIN</th><th>EMAIL</th><th>OFFICE</th><th>STATUS</th></tr><?php foreach($rows as $r):?><tr><td><b><?=e($r['name'])?></b><small><?=e($r['vendor_code'])?></small></td><td><?=e($r['gstin']?:'—')?></td><td><?=e($r['email']?:'—')?></td><td><?=e($r['office_name']?:'All offices')?></td><td><em class="approved">ACTIVE</em></td></tr><?php endforeach;?></table></div></div><?php });}else{$sql='SELECT i.*,o.name office_name FROM inventory_items i JOIN offices o ON o.id=i.office_id WHERE 1=1';$a=[];if($of){$sql.=' AND i.office_id=?';$a[]=$of;}elseif($rg){$sql.=' AND o.region_id=?';$a[]=$rg;}$sql.=' ORDER BY i.item_name';$q=$pdo->prepare($sql);$q->execute($a);$rows=$q->fetchAll();layout('Inventory',function()use($rows){?><div class="card"><div class="section"><div><h3>Stock on hand</h3><p>Quantities by office item record</p></div></div><div class="scroll"><table><tr><th>ITEM</th><th>CODE</th><th>OFFICE</th><th>QUANTITY</th><th>UNIT</th><th>REORDER LEVEL</th></tr><?php foreach($rows as $r):?><tr><td><b><?=e($r['item_name'])?></b></td><td><?=e($r['item_code'])?></td><td><?=e($r['office_name'])?></td><td><?=number_format($r['quantity'],2)?></td><td><?=e($r['unit'])?></td><td><?=number_format($r['reorder_level'],2)?></td></tr><?php endforeach;?></table></div></div><?php });}exit;}
if($path==='users'){role('ADMIN','AUDITOR');$rows=$pdo->query('SELECT u.*,r.name role_name,o.name office_name FROM users u JOIN roles r ON r.id=u.role_id JOIN offices o ON o.id=u.office_id ORDER BY u.name')->fetchAll();layout('Access management',function()use($rows){?><div class="card"><div class="section"><div><h3>User directory</h3><p>Account roles and organization assignment</p></div></div><div class="scroll"><table><tr><th>USER</th><th>ROLE</th><th>OFFICE</th><th>LAST SIGN IN</th><th>STATE</th></tr><?php foreach($rows as $r):?><tr><td><b><?=e($r['name'])?></b><small><?=e($r['email'])?></small></td><td><?=e($r['role_name'])?></td><td><?=e($r['office_name'])?></td><td><?=e($r['last_login_at']?:'Never')?></td><td><?=e($r['is_active']?'ACTIVE':'DISABLED')?></td></tr><?php endforeach;?></table></div></div><?php });exit;}
if($path==='audit'){role('ADMIN','AUDITOR');$rows=$pdo->query('SELECT a.*,u.name user_name,o.name office_name FROM audit_logs a LEFT JOIN users u ON u.id=a.user_id LEFT JOIN offices o ON o.id=a.office_id ORDER BY a.created_at DESC LIMIT 200')->fetchAll();layout('Audit trail',function()use($rows){?><div class="card"><div class="section"><div><h3>Recent activity</h3><p>Latest 200 recorded actions</p></div></div><div class="scroll"><table><tr><th>TIME</th><th>USER</th><th>ACTION</th><th>RECORD</th><th>OFFICE</th></tr><?php foreach($rows as $r):?><tr><td><?=e($r['created_at'])?></td><td><?=e($r['user_name']?:'System')?></td><td><?=e(strtoupper($r['action']))?></td><td><?=e($r['entity_type'])?> #<?=e($r['entity_id'])?></td><td><?=e($r['office_name']?:'—')?></td></tr><?php endforeach;?></table></div></div><?php });exit;}
http_response_code(404);layout('Page not found',function(){?><div class="card"><h3>This page is not available</h3><a class="btn" href="<?=e(url())?>">Return to overview</a></div><?php });
