<?php
declare(strict_types=1);

/** SRS procurement stages beyond the initial purchase requisition workflow. */
function procurement_visible_rfq(PDO $pdo, int $id): ?array
{
    [$office,$region]=scope();
    $sql='SELECT f.*,r.title requisition_title,r.estimated_amount,r.created_by requester_id,o.name office_name,u.name creator,opener.name AS opened_by_name FROM rfqs f JOIN requisitions r ON r.id=f.requisition_id JOIN offices o ON o.id=f.office_id JOIN users u ON u.id=f.created_by LEFT JOIN users opener ON opener.id=f.opened_by WHERE f.id=?';
    $args=[$id];
    if($office!==null){$sql.=' AND f.office_id=?';$args[]=$office;}
    elseif($region!==null){$sql.=' AND (f.office_id=? OR o.region_id=?)';$args[]=$region;$args[]=$region;}
    $q=$pdo->prepare($sql);$q->execute($args);$row=$q->fetch();return $row?:null;
}

function procurement_visible_po(PDO $pdo, int $id): ?array
{
    [$office,$region]=scope();
    $sql='SELECT p.*,v.name vendor_name,v.vendor_code,v.email vendor_email,o.name office_name,u.name creator,a.name approver FROM purchase_orders p JOIN vendors v ON v.id=p.vendor_id JOIN offices o ON o.id=p.office_id JOIN users u ON u.id=p.created_by LEFT JOIN users a ON a.id=p.approver_id WHERE p.id=?';
    $args=[$id];
    if($office!==null){$sql.=' AND p.office_id=?';$args[]=$office;}
    elseif($region!==null){$sql.=' AND (p.office_id=? OR o.region_id=?)';$args[]=$region;$args[]=$region;}
    $q=$pdo->prepare($sql);$q->execute($args);$row=$q->fetch();return $row?:null;
}

function procurement_quote_total(PDO $pdo, int $quotationId): array
{
    $q=$pdo->prepare('SELECT COALESCE(SUM(qi.unit_price*ri.quantity),0) subtotal,COALESCE(SUM(ROUND(qi.unit_price*ri.quantity*qi.gst_rate/100,2)),0) tax FROM supplier_quotation_items qi JOIN requisition_items ri ON ri.id=qi.requisition_item_id WHERE qi.quotation_id=?');
    $q->execute([$quotationId]);$row=$q->fetch()?:['subtotal'=>0,'tax'=>0];$row['total']=(float)$row['subtotal']+(float)$row['tax'];return $row;
}

function lock_purchase_order_without_receipts(PDO $pdo, int $poId, string $expectedStatus): void
{
    $lock = $pdo->prepare('SELECT status FROM purchase_orders WHERE id = ? FOR UPDATE');
    $lock->execute([$poId]);
    if ($lock->fetchColumn() !== $expectedStatus) {
        throw new RuntimeException('The purchase order changed. Reload it and try again.');
    }
    $receipt = $pdo->prepare('SELECT id FROM goods_receipts WHERE purchase_order_id = ? LIMIT 1');
    $receipt->execute([$poId]);
    if ($receipt->fetchColumn()) {
        throw new RuntimeException('A purchase order with a recorded receipt cannot be amended or cancelled.');
    }
}

function reject_procurement_rfq_form(string $message): never
{
    $vendorIds = is_array($_POST['vendor_ids'] ?? null) ? array_slice($_POST['vendor_ids'],0,100) : [];
    $_SESSION['procurement_rfq_draft'] = [
        'supplier_access'=>($_POST['supplier_access'] ?? '')==='open' ? 'open' : 'invited',
        'rfq_type'=>is_string($_POST['rfq_type'] ?? null) ? substr($_POST['rfq_type'],0,10) : '',
        'requisition_id'=>(int)filter_var($_POST['requisition_id'] ?? null,FILTER_VALIDATE_INT),
        'response_due_date'=>is_string($_POST['response_due_date'] ?? null) ? substr($_POST['response_due_date'],0,10) : '',
        'terms'=>is_string($_POST['terms'] ?? null) ? mb_substr($_POST['terms'],0,5000) : '',
        'vendor_ids'=>array_filter(array_map(static fn($value): int => (int)filter_var($value,FILTER_VALIDATE_INT),$vendorIds)),
    ];
    flash($message,'error');
    go('rfqs');
}

function handle_procurement_routes(PDO $pdo, string $path, string $method): void
{
    $known=['rfqs','rfq-view','purchase-orders','purchase-order','procurement-reports','procurement-dashboard','procurement-settings'];
    if(!in_array($path,$known,true))return;
    auth();require_access('procurement','view');
    if($path==='procurement-reports')require_access('reports','view');
    if($path==='procurement-settings'&&!can('ADMIN')){http_response_code(403);exit('Only an administrator can configure procurement approval limits.');}

    if($method==='POST'){
        verify_csrf();$action=(string)($_POST['action']??'');
        if ($action==='create_rfq' && $path==='rfqs') {
            $type=$_POST['rfq_type'] ?? 'rfq';
            if (!in_array($type,['rfq','tender'],true)) { reject_procurement_rfq_form('Select a valid request type.'); }
            $tender=$type==='tender';
            $supplierAccess=$_POST['supplier_access'] ?? 'invited';
            if (!in_array($supplierAccess,['open','invited'],true)) {
                reject_procurement_rfq_form('Choose open participation or invited suppliers only.');
            }
            $open=$supplierAccess==='open';
            if (!can_publish_procurement_rfq($tender)) { http_response_code(403); exit('You cannot issue this request type.'); }
            $reqId=filter_var($_POST['requisition_id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            $due=$_POST['response_due_date'] ?? '';
            $terms=$_POST['terms'] ?? '';
            $vendorIds=$_POST['vendor_ids'] ?? [];
            $today=date('Y-m-d');
            if (!$reqId) {
                reject_procurement_rfq_form('Select an approved requisition.');
            }
            if (!is_string($due) || strlen($due)!==10 || str_contains($due,"\0") || !valid_iso_date($due) || $due<$today) {
                reject_procurement_rfq_form('Choose a quotation due date of today or later.');
            }
            if (!is_string($terms) || mb_strlen($terms)>5000) {
                reject_procurement_rfq_form('Keep the terms and delivery requirements to 5,000 characters.');
            }
            if (!is_array($vendorIds) || (!$open && count($vendorIds)<1) || count($vendorIds)>25) {
                reject_procurement_rfq_form($open ? 'Select up to 25 registered suppliers for direct invitations.' : 'Select between 1 and 25 eligible vendors or choose open participation.');
            }

            $vendors=[];
            foreach ($vendorIds as $value) {
                $id=filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                if (!$id || isset($vendors[$id])) { reject_procurement_rfq_form('Select each eligible vendor only once.'); }
                $vendors[$id]=$id;
            }
            sort($vendors,SORT_NUMERIC);
            try {
                $pdo->beginTransaction();
                $args=[$reqId];
                $sql="SELECT r.id,r.office_id,r.status,r.receive_date,o.region_id
                      FROM requisitions r JOIN offices o ON o.id=r.office_id WHERE r.id=?";
                $sql.=workflow_scope_filter('r.office_id','o.region_id',$args);
                $query=$pdo->prepare($sql.' FOR UPDATE');
                $query->execute($args);
                $request=$query->fetch();
                if (!$request || $request['status']!=='approved') {
                    throw new DomainException('Select an approved requisition in your office scope.');
                }
                if ($request['receive_date']!==null) {
                    throw new DomainException('This requisition has already been received and cannot be used for bidding.');
                }
                $query=$pdo->prepare('SELECT rfq_number FROM rfqs WHERE requisition_id=? FOR UPDATE');
                $query->execute([$reqId]);
                if ($existing=$query->fetchColumn()) {
                    throw new DomainException('This requisition already has a bidding request: '.$existing.'. Open it under Issued requests.');
                }
                foreach ($vendors as $vendorId) {
                    lock_eligible_procurement_vendor($pdo,$vendorId);
                }
                $pdo->prepare("INSERT INTO rfqs(rfq_number,requisition_id,office_id,issue_date,response_due_date,terms,status,created_by,is_tender,is_open)
                    VALUES(?,?,?,?,?,?,'issued',?,?,?)")->execute(['TMP-'.bin2hex(random_bytes(8)),$reqId,$request['office_id'],
                        $today,$due,trim($terms) ?: null,(int)user()['id'],(int)$tender,(int)$open]);
                $rfqId=(int)$pdo->lastInsertId();
                $number=($tender ? 'JDP-TND-' : 'JDP-RFQ-').str_replace('-','',$today).'-'.str_pad((string)$rfqId,5,'0',STR_PAD_LEFT);
                $pdo->prepare('UPDATE rfqs SET rfq_number=? WHERE id=?')->execute([$number,$rfqId]);
                $invite=$pdo->prepare('INSERT INTO rfq_vendors(rfq_id,vendor_id) VALUES(?,?)');
                $token=$pdo->prepare('INSERT INTO rfq_vendor_portal_tokens(rfq_id,vendor_id,token_hash,expires_at) VALUES(?,?,?,?)');
                foreach ($vendors as $vendorId) {
                    $invite->execute([$rfqId,$vendorId]);
                    $token->execute([$rfqId,$vendorId,hash('sha256',bin2hex(random_bytes(32))),$due.' 23:59:59']);
                }
                audit($pdo,$tender ? 'issue_tender' : 'issue','rfq',$rfqId,['number'=>$number,'requisition_id'=>$reqId,
                    'vendor_count'=>count($vendors),'deadline'=>$due,'is_open'=>$open]);
                $pdo->commit();
                unset($_SESSION['procurement_rfq_draft']);
                flash(($tender ? 'Tender' : 'RFQ').' issued. '.($open ? 'Share the open response link from the details page.' : 'Email supplier invitations from the details page.'));
                go('rfq-view?id='.$rfqId);
            } catch (DomainException $error) {
                if ($pdo->inTransaction()) { $pdo->rollBack(); }
                reject_procurement_rfq_form($error->getMessage());
            } catch (Throwable $error) {
                if ($pdo->inTransaction()) { $pdo->rollBack(); }
                error_log($error->getMessage());
                reject_procurement_rfq_form('The request could not be issued. Try again.');
            }
        }

        if ($path==='rfq-view' && in_array($action,['send_rfq_invites','submit_quote','open_tender','award_quote','open_supplier_access','review_public_response'],true)) {
            $rfqId=(int)($_POST['rfq_id'] ?? 0);
            $rfq=procurement_visible_rfq($pdo,$rfqId);
            if (!$rfq) { http_response_code(404); exit('Request not found in your scope.'); }

            try {
                if ($action==='open_supplier_access') {
                    if (!can_publish_procurement_rfq((bool)$rfq['is_tender'])) { http_response_code(403); exit('Permission denied.'); }
                    $pdo->beginTransaction();
                    $locked=lock_procurement_rfq($pdo,$rfqId);
                    if (!rfq_accepts_responses($locked,date('Y-m-d'))) {
                        throw new DomainException('Only a request currently accepting responses can be opened to all suppliers.');
                    }
                    if (!$locked['is_open']) {
                        $pdo->prepare('UPDATE rfqs SET is_open=1 WHERE id=?')->execute([$rfqId]);
                        audit($pdo,'open_supplier_access','rfq',$rfqId);
                    }
                    $pdo->commit();
                    flash('Supplier participation is open. Share the response link from this page.');
                } elseif ($action==='review_public_response') {
                    require_access('procurement','approve');
                    review_public_rfq_response($pdo,$rfqId,(int)($_POST['response_id']??0),(int)($_POST['vendor_id']??0));
                    flash('Supplier response added to the comparative statement.');
                } elseif ($action==='send_rfq_invites') {
                    if (!can_publish_procurement_rfq((bool)$rfq['is_tender'])) { http_response_code(403); exit('Permission denied.'); }
                    $queued=queue_procurement_invitations($pdo,$rfqId,($_POST['resend_sent'] ?? '')==='1');
                    flash($queued ? "Supplier invitations queued: $queued." : 'No additional supplier invitations to queue.');
                } elseif ($action==='submit_quote') {
                    require_access('procurement','create');
                    save_procurement_quote($pdo,$rfqId,(int)($_POST['vendor_id'] ?? 0),$_POST);
                    flash('Supplier quotation recorded.');
                } else {
                    require_access('procurement','approve');
                    if ($action==='open_tender') {
                        open_procurement_tender($pdo,$rfqId);
                        flash('Tender bids opened for comparison.');
                    } else {
                        $reason=$_POST['award_justification'] ?? '';
                        if (!is_string($reason) || mb_strlen($reason)>1000) {
                            throw new DomainException('Enter an award justification of up to 1,000 characters.');
                        }
                        select_procurement_quotation($pdo,$rfqId,(int)($_POST['quotation_id'] ?? 0),trim($reason));
                        flash('Quotation selected. A draft purchase order can now be created.');
                    }
                }
            } catch (DomainException $error) {
                if ($pdo->inTransaction()) { $pdo->rollBack(); } flash($error->getMessage(),'error'); }
            catch (Throwable $error) {
                error_log($error->getMessage());
                flash('The procurement action could not be completed. Reload and try again.','error');
            }
            go('rfq-view?id='.$rfqId);
        }
        if($action==='create_po'&&$path==='rfq-view'){
            require_access('procurement','create');$rfqId=(int)($_POST['rfq_id']??0);$quoteId=(int)($_POST['quotation_id']??0);$rfq=procurement_visible_rfq($pdo,$rfqId);$q=$pdo->prepare("SELECT q.*,r.office_id,f.requisition_id,v.active,v.blacklisted FROM supplier_quotations q JOIN rfqs f ON f.id=q.rfq_id JOIN requisitions r ON r.id=f.requisition_id JOIN vendors v ON v.id=q.vendor_id WHERE q.id=? AND q.rfq_id=? AND q.status='selected'");$q->execute([$quoteId,$rfqId]);$quote=$q->fetch();$exists=$pdo->prepare('SELECT id FROM purchase_orders WHERE quotation_id=?');$exists->execute([$quoteId]);if(!$rfq||$rfq['status']!=='awarded'||!$quote||!$quote['active']||$quote['blacklisted']||$exists->fetchColumn()
                ||($rfq['is_tender']&&$quote['valid_until']!==null&&$quote['valid_until']<date('Y-m-d'))){flash('Only the selected eligible quotation can become a single purchase order.','error');go('rfq-view?id='.$rfqId);}
            $totals=procurement_quote_total($pdo,$quoteId);$itemsQ=$pdo->prepare('SELECT ri.product_id,ri.quantity,ri.line_number,qi.unit_price,qi.gst_rate FROM supplier_quotation_items qi JOIN requisition_items ri ON ri.id=qi.requisition_item_id WHERE qi.quotation_id=? ORDER BY ri.line_number');$itemsQ->execute([$quoteId]);$items=$itemsQ->fetchAll();$pdo->beginTransaction();try{
                $lock=$pdo->prepare('SELECT receive_date FROM requisitions WHERE id=? FOR UPDATE');
                $lock->execute([(int)$quote['requisition_id']]);
                if($lock->fetchColumn()!==null){
                    $pdo->rollBack();
                    flash('This requisition already has a direct receipt. A purchase order would duplicate receiving.','error');
                    go('rfq-view?id='.$rfqId);
                }
                foreach ($items as $item) {
                    if (!gst_rate_within_limit($item['gst_rate'])) {
                        throw new DomainException('The selected quote has a GST rate outside 0% to '.GST_RATE_MAX.'%.');
                    }
                }
                lock_eligible_procurement_vendor($pdo,(int)$quote['vendor_id']);
                $pdo->prepare("INSERT INTO purchase_orders(po_number,requisition_id,quotation_id,vendor_id,office_id,order_date,payment_terms,subtotal,tax_amount,total_amount,status,created_by) VALUES(?,?,?,?,?,?,?,?,?,?,'draft',?)")->execute(['TMP-'.bin2hex(random_bytes(8)),(int)$quote['requisition_id'],$quoteId,(int)$quote['vendor_id'],(int)$quote['office_id'],date('Y-m-d'),$quote['payment_terms'],round((float)$totals['subtotal'],2),round((float)$totals['tax'],2),round((float)$totals['total'],2),(int)user()['id']]);$poId=(int)$pdo->lastInsertId();$number='JDP-PO-'.date('Ymd').'-'.str_pad((string)$poId,5,'0',STR_PAD_LEFT);$pdo->prepare('UPDATE purchase_orders SET po_number=? WHERE id=?')->execute([$number,$poId]);$insert=$pdo->prepare('INSERT INTO purchase_order_items(purchase_order_id,product_id,line_number,quantity,unit_price,gst_rate,taxable_amount,gst_amount,total_amount) VALUES(?,?,?,?,?,?,?,?,?)');foreach($items as $it){$taxable=round((float)$it['unit_price']*(float)$it['quantity'],2);$tax=round($taxable*(float)$it['gst_rate']/100,2);$insert->execute([$poId,$it['product_id'],$it['line_number'],$it['quantity'],$it['unit_price'],$it['gst_rate'],$taxable,$tax,$taxable+$tax]);}$pdo->prepare("INSERT INTO purchase_order_events(purchase_order_id,user_id,event,comment) VALUES(?,?,'draft','Generated from selected quotation')")->execute([$poId,(int)user()['id']]);audit($pdo,'create','purchase_order',$poId,['number'=>$number,'quotation_id'=>$quoteId,'total_amount'=>$totals['total']]);$pdo->commit();flash('Draft purchase order created from the selected quotation.');go('purchase-order?id='.$poId);}catch(DomainException $error){if($pdo->inTransaction())$pdo->rollBack();flash($error->getMessage(),'error');go('rfq-view?id='.$rfqId);}catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();error_log($e->getMessage());flash('Purchase order could not be created.','error');go('rfq-view?id='.$rfqId);}
        }
        if($action==='submit_po'&&$path==='purchase-order'){
            require_access('procurement','create');$poId=(int)($_POST['po_id']??0);$approverId=(int)($_POST['approver_id']??0);$delivery=(string)($_POST['delivery_date']??'');$po=procurement_visible_po($pdo,$poId);if(!$po||!in_array($po['status'],['draft','rejected'],true)||($delivery!==''&&!valid_iso_date($delivery))||($delivery!==''&&$delivery<date('Y-m-d'))){flash('Purchase order or delivery date is invalid.','error');go('purchase-order?id='.$poId);}
            $budgetQ=$pdo->prepare('SELECT approved_amount FROM procurement_budgets WHERE office_id=? AND budget_year=?');$budgetQ->execute([(int)$po['office_id'],(int)date('Y')]);$budget=$budgetQ->fetchColumn();if($budget===false){flash('No approved procurement budget is configured for this office and year.','error');go('purchase-order?id='.$poId);}$commitQ=$pdo->prepare("SELECT COALESCE(SUM(total_amount),0) FROM purchase_orders WHERE office_id=? AND YEAR(order_date)=? AND status IN ('submitted','approved','released') AND id<>?");$commitQ->execute([(int)$po['office_id'],(int)date('Y'),$poId]);if((float)$commitQ->fetchColumn()+(float)$po['total_amount']>(float)$budget){flash('Budget exceeded. The PO would exceed the approved office budget.','error');go('purchase-order?id='.$poId);}            $q=$pdo->prepare("SELECT u.id FROM users u JOIN roles r ON r.id=u.role_id JOIN procurement_approval_limits l ON l.role_id=r.id JOIN offices ao ON ao.id=u.office_id JOIN offices po ON po.id=? WHERE u.id=? AND u.is_active=1 AND u.id<>? AND l.max_amount>=? AND u.role_id=COALESCE((SELECT required_role_id FROM workflow_rules WHERE kind='purchase_order'),u.role_id) AND (r.code IN ('ADMIN','HO_MANAGER','PROCUREMENT_HEAD','DIRECTOR') OR ao.id=po.id OR ao.id=po.region_id OR ao.region_id=po.region_id)");$q->execute([(int)$po['office_id'],$approverId,(int)$po['created_by'],(float)$po['total_amount']]);if(!$q->fetchColumn()){flash('Choose an active, in-scope approver (not the creator) whose configured authority covers the full PO value.','error');go('purchase-order?id='.$poId);}
            $pdo->prepare("UPDATE purchase_orders SET status='submitted',approver_id=?,delivery_date=? WHERE id=?")->execute([$approverId,$delivery?:null,$poId]);$pdo->prepare("INSERT INTO purchase_order_events(purchase_order_id,user_id,event,comment) VALUES(?,?,'submitted','Submitted for delegated authority approval')")->execute([$poId,(int)user()['id']]);audit($pdo,'submit','purchase_order',$poId,['approver_id'=>$approverId,'total_amount'=>$po['total_amount']]);flash('Purchase order submitted for approval.');go('purchase-order?id='.$poId);
        }
        if($action==='approve_po'&&$path==='purchase-order'){
            require_access('procurement','approve');$poId=(int)($_POST['po_id']??0);$po=procurement_visible_po($pdo,$poId);$q=$pdo->prepare('SELECT l.max_amount FROM users u JOIN roles r ON r.id=u.role_id JOIN procurement_approval_limits l ON l.role_id=r.id WHERE u.id=? AND u.is_active=1');$q->execute([(int)user()['id']]);$limit=$q->fetchColumn();$assigned=$po&&(int)$po['approver_id']===(int)user()['id'];$delegationId=null;if($po&&!$assigned){$dq=$pdo->prepare("SELECT d.id FROM procurement_delegations d WHERE d.delegator_id=? AND d.delegatee_id=? AND d.status='approved' AND d.start_date<=CURDATE() AND d.end_date>=CURDATE() ORDER BY d.id DESC LIMIT 1");$dq->execute([(int)$po['approver_id'],(int)user()['id']]);$delegationId=$dq->fetchColumn()?:null;}if(!$po||$po['status']!=='submitted'||(!$assigned&&!$delegationId)||(int)$po['created_by']===(int)user()['id']||$limit===false||(float)$limit<(float)$po['total_amount']){flash('You are not the assigned approver with sufficient delegated authority for this order.','error');go('purchase-orders');}
            try{workflow_check_approval_role($pdo,'purchase_order');}catch(DomainException $error){flash($error->getMessage(),'error');go('purchase-order?id='.$poId);}
            $pdo->prepare("UPDATE purchase_orders SET status='approved',approved_by=?,approved_at=NOW() WHERE id=? AND status='submitted'")->execute([(int)user()['id'],$poId]);$pdo->prepare("INSERT INTO purchase_order_events(purchase_order_id,user_id,event,comment) VALUES(?,?,'approved',?)")->execute([$poId,(int)user()['id'],trim((string)($_POST['comment']??''))?:null]);audit($pdo,'approve','purchase_order',$poId,['amount'=>$po['total_amount'],'delegation_id'=>$delegationId]);flash('Purchase order approved. Release it when ready to send to the supplier.');go('purchase-order?id='.$poId);
        }
        if($action==='reject_po'&&$path==='purchase-order'){
            require_access('procurement','approve');$poId=(int)($_POST['po_id']??0);try{workflow_check_approval_role($pdo,'purchase_order');}catch(DomainException $error){flash($error->getMessage(),'error');go('purchase-order?id='.$poId);}$po=procurement_visible_po($pdo,$poId);if(!$po||$po['status']!=='submitted'||(int)$po['approver_id']!==(int)user()['id']||(int)$po['created_by']===(int)user()['id']){flash('You are not the assigned approver for this order.','error');go('purchase-orders');}$comment=mb_substr(trim((string)($_POST['comment']??'')),0,500);$pdo->prepare("UPDATE purchase_orders SET status='rejected' WHERE id=?")->execute([$poId]);$pdo->prepare("INSERT INTO purchase_order_events(purchase_order_id,user_id,event,comment) VALUES(?,?,'rejected',?)")->execute([$poId,(int)user()['id'],$comment?:null]);audit($pdo,'reject','purchase_order',$poId);flash('Purchase order returned to the creator with your comment.');go('purchase-order?id='.$poId);
        }
        if($action==='release_po'&&$path==='purchase-order'){
            require_access('procurement','approve');$poId=(int)($_POST['po_id']??0);$po=procurement_visible_po($pdo,$poId);if(!$po||$po['status']!=='approved'||!can('ADMIN','HO_MANAGER','RO_MANAGER','PROCUREMENT_HEAD','DIRECTOR')){flash('Only an authorized procurement manager can release an approved order.','error');go('purchase-orders');}try {
                $pdo->beginTransaction();
                $locked=procurement_email_source($pdo,'po_release',$poId);
                if (!$locked || $locked['status']!=='approved' || $locked['revision']!==$po['revision']) {
                    throw new DomainException('The purchase order changed. Reload it before releasing.');
                }
                $vendor=lock_eligible_procurement_vendor($pdo,(int)$locked['vendor_id']);
                $pdo->prepare("UPDATE purchase_orders SET status='released',released_by=?,released_at=NOW() WHERE id=?")
                    ->execute([user()['id'],$poId]);
                $pdo->prepare("INSERT INTO purchase_order_events(purchase_order_id,user_id,event,comment)
                               VALUES(?,?,'released','Released; supplier email queued')")->execute([$poId,(int)user()['id']]);
                $ackToken=procurement_email_po_token($poId,(int)$locked['revision'],$GLOBALS['config']['app_key']);
                $pdo->prepare("INSERT INTO purchase_order_supplier_acknowledgements(purchase_order_id,token_hash,expires_at,status)
                               VALUES(?,?,DATE_ADD(NOW(),INTERVAL 30 DAY),'pending') ON DUPLICATE KEY UPDATE
                               token_hash=VALUES(token_hash),expires_at=VALUES(expires_at),status='pending',
                               response_comment=NULL,responded_at=NULL,sent_at=NULL")->execute([$poId,hash('sha256',$ackToken)]);
                queue_procurement_email($pdo,'po_release',$poId,(int)$vendor['id'],(int)$locked['revision']);
                audit($pdo,'release','purchase_order',$poId,['number'=>$po['po_number'],'email'=>'queued']);
                $pdo->commit();
            } catch (Throwable $error) {
                if ($pdo->inTransaction()) { $pdo->rollBack(); }
                if (!$error instanceof DomainException) { error_log($error->getMessage()); }
                flash($error instanceof DomainException ? $error->getMessage() : 'The purchase order could not be released.','error');
                go('purchase-order?id='.$poId);
            }
            flash('Purchase order released. Supplier acknowledgement email queued.');
            go('purchase-order?id='.$poId);
        }
        if ($action==='cancel_po' && $path==='purchase-order') {
            require_access('procurement','create');
            $poId=(int)($_POST['po_id'] ?? 0);
            $po=procurement_visible_po($pdo,$poId);
            $reason=mb_substr(trim((string)($_POST['reason'] ?? '')),0,500);
            $manager=can('ADMIN','HO_MANAGER','RO_MANAGER','PROCUREMENT_HEAD','DIRECTOR');
            $creator=$po && (int)$po['created_by']===(int)user()['id'];
            $allowed=$po && match ($po['status']) {
                'draft','rejected'=>$creator || can('ADMIN','HO_MANAGER','RO_MANAGER'),
                'submitted'=>$creator,
                'approved','released'=>$manager,
                default=>false,
            };
            if (!$allowed || $reason==='') {
                flash('Choose an order you can cancel and enter a cancellation reason.','error');
                go('purchase-order?id='.$poId);
            }

            $pdo->beginTransaction();
            try {
                lock_purchase_order_without_receipts($pdo,$poId,$po['status']);
                $locked=procurement_email_source($pdo,'po_cancellation',$poId);
                if ($locked['revision']!==$po['revision']) {
                    throw new DomainException('The purchase order changed. Reload it before cancelling.');
                }
                $pdo->prepare("UPDATE purchase_orders SET status='cancelled' WHERE id=?")->execute([$poId]);
                $pdo->prepare("INSERT INTO purchase_order_events(purchase_order_id,user_id,event,comment)
                    VALUES(?,?,'cancelled',?)")->execute([$poId,(int)user()['id'],$reason]);
                $pdo->prepare("UPDATE purchase_order_supplier_acknowledgements SET status='declined',response_comment=?,responded_at=NOW()
                    WHERE purchase_order_id=? AND status='pending'")->execute(['Cancelled by JCI: '.$reason,$poId]);
                $pdo->prepare("UPDATE procurement_emails SET status='skipped',next_attempt_at=NULL,last_error='The purchase order was cancelled.'
                    WHERE kind='po_release' AND source_id=? AND status='pending'")->execute([$poId]);

                $notify=$po['status']==='released';
                if ($notify) {
                    queue_procurement_email($pdo,'po_cancellation',$poId,(int)$locked['vendor_id'],(int)$locked['revision'],$reason);
                }
                audit($pdo,'cancel','purchase_order',$poId,['reason'=>$reason,'previous_status'=>$po['status'],'email_queued'=>$notify]);
                $pdo->commit();
                flash($notify ? 'Purchase order cancelled. Supplier cancellation email queued.' : 'Purchase order cancelled with a recorded reason.');
            } catch (Throwable $error) {
                if ($pdo->inTransaction()) { $pdo->rollBack(); }
                if (!$error instanceof DomainException && get_class($error)!==RuntimeException::class) {
                    error_log('Purchase order cancellation failed for #'.$poId);
                }
                $message=get_class($error)===RuntimeException::class || $error instanceof DomainException
                    ? $error->getMessage() : 'Purchase order cancellation failed.';
                flash($message,'error');
            }
            go('purchase-order?id='.$poId);
        }
        if ($action==='retry_po_email' && $path==='purchase-order') {
            $poId=(int)($_POST['po_id'] ?? 0);
            $po=procurement_visible_po($pdo,$poId);
            $kind=$_POST['kind'] ?? '';
            if (!$po || !in_array($kind,['po_release','po_cancellation'],true)
                || !can_retry_procurement_po_email($kind)) {
                http_response_code(403);
                exit('Permission denied.');
            }
            try {
                retry_procurement_po_email($pdo,$poId,$kind);
                flash('Supplier email queued for another attempt.');
            } catch (DomainException $error) {
                flash($error->getMessage(),'error');
            } catch (Throwable $error) {
                error_log('Unable to retry supplier email for PO #'.$poId);
                flash('The email could not be queued.','error');
            }
            go('purchase-order?id='.$poId);
        }
        if($action==='amend_po'&&$path==='purchase-order'){
            require_access('procurement','edit');$poId=(int)($_POST['po_id']??0);$po=procurement_visible_po($pdo,$poId);$reason=mb_substr(trim((string)($_POST['reason']??'')),0,500);$delivery=(string)($_POST['delivery_date']??'');$payment=trim((string)($_POST['payment_terms']??''));$prices=$_POST['amend_unit_price']??[];$rates=$_POST['amend_gst_rate']??[];
            if(!$po||$po['status']!=='released'||$reason===''||strlen($payment)>500||($delivery!==''&&(!valid_iso_date($delivery)||$delivery<date('Y-m-d')))){flash('Only released orders can be amended. Enter a reason and valid revised terms.','error');go('purchase-order?id='.$poId);}
            $receivedQ=$pdo->prepare('SELECT COUNT(*) FROM goods_receipt_items i JOIN purchase_order_items oi ON oi.id=i.purchase_order_item_id WHERE oi.purchase_order_id=?');$receivedQ->execute([$poId]);if((int)$receivedQ->fetchColumn()>0){flash('A purchase order with recorded goods receipts cannot be amended.','error');go('purchase-order?id='.$poId);}$itemsQ=$pdo->prepare('SELECT * FROM purchase_order_items WHERE purchase_order_id=? ORDER BY line_number');$itemsQ->execute([$poId]);$oldItems=$itemsQ->fetchAll();$newItems=[];$subtotal=0.0;$tax=0.0;$valid=is_array($prices)&&is_array($rates)&&count($prices)===count($oldItems)&&count($rates)===count($oldItems);
            foreach($oldItems as $item){$price=$prices[$item['id']]??null;$rate=$rates[$item['id']]??null;if(!is_numeric($price)||(float)$price<0||(float)$price>999999999999.99||!gst_rate_within_limit($rate)){$valid=false;break;}$lineBase=round((float)$item['quantity']*(float)$price,2);$lineTax=round($lineBase*(float)$rate/100,2);$subtotal+=$lineBase;$tax+=$lineTax;$newItems[]=['old'=>$item,'price'=>round((float)$price,2),'rate'=>round((float)$rate,2),'base'=>$lineBase,'tax'=>$lineTax];}
            if(!$valid){flash('Enter a valid unit price and GST rate from 0% to '.GST_RATE_MAX.'% for each existing PO line.','error');go('purchase-order?id='.$poId);}
            $pdo->beginTransaction();try{lock_purchase_order_without_receipts($pdo,$poId,'released');$pdo->prepare('INSERT INTO purchase_order_revisions(purchase_order_id,revision_no,header_snapshot,items_snapshot,reason,updated_by) VALUES(?,?,?,?,?,?)')->execute([$poId,(int)$po['revision'],json_encode($po,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),json_encode($oldItems,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),$reason,(int)user()['id']]);$pdo->prepare("UPDATE purchase_orders SET revision=revision+1,status='draft',delivery_date=?,payment_terms=?,subtotal=?,tax_amount=?,total_amount=?,approver_id=NULL,approved_by=NULL,approved_at=NULL,released_by=NULL,released_at=NULL WHERE id=? AND status='released'")->execute([$delivery?:null,$payment?:null,round($subtotal,2),round($tax,2),round($subtotal+$tax,2),$poId]);$pdo->prepare('DELETE FROM purchase_order_items WHERE purchase_order_id=?')->execute([$poId]);$insert=$pdo->prepare('INSERT INTO purchase_order_items(purchase_order_id,product_id,line_number,quantity,unit_price,gst_rate,taxable_amount,gst_amount,total_amount) VALUES(?,?,?,?,?,?,?,?,?)');foreach($newItems as $line){$item=$line['old'];$insert->execute([$poId,$item['product_id'],$item['line_number'],$item['quantity'],$line['price'],$line['rate'],$line['base'],$line['tax'],$line['base']+$line['tax']]);}$pdo->prepare("INSERT INTO purchase_order_events(purchase_order_id,user_id,event,comment) VALUES(?,?,'amended',?)")->execute([$poId,(int)user()['id'],$reason]);audit($pdo,'amend','purchase_order',$poId,['revision'=>(int)$po['revision']+1,'reason'=>$reason]);$pdo->commit();flash('Amendment saved as revision '.((int)$po['revision']+1).'. Submit the revised order for approval before release.');}catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();error_log($e->getMessage());flash('Purchase order amendment could not be saved.','error');}go('purchase-order?id='.$poId);
        }
        if($action==='save_rules'&&$path==='procurement-settings'){
            $threshold=$_POST['competitive_threshold']??null;$minimum=$_POST['minimum_quotes']??null;if(!is_numeric($threshold)||(float)$threshold<0||(float)$threshold>999999999999.99||filter_var($minimum,FILTER_VALIDATE_INT)===false||(int)$minimum<2||(int)$minimum>25){flash('Enter a non-negative threshold and a minimum of 2–25 supplier quotations.','error');go('procurement-settings');}$pdo->prepare('UPDATE procurement_rules SET competitive_threshold=?,minimum_quotes=?,updated_by=? WHERE id=1')->execute([round((float)$threshold,2),(int)$minimum,(int)user()['id']]);audit($pdo,'update','procurement_rules',1,['competitive_threshold'=>$threshold,'minimum_quotes'=>$minimum]);flash('Competitive procurement rules saved.');go('procurement-settings');
        }        if($action==='save_budgets'&&$path==='procurement-settings'){
            $year=(int)date('Y');foreach(($_POST['budget']??[]) as $officeId=>$amount){$officeId=(int)$officeId;if(!is_numeric($amount)||(float)$amount<0||(float)$amount>999999999999.99)continue;$pdo->prepare('INSERT INTO procurement_budgets(office_id,budget_year,approved_amount,updated_by) SELECT id,?,?,? FROM offices WHERE id=? AND type IN ("DPC","RO","HO") ON DUPLICATE KEY UPDATE approved_amount=VALUES(approved_amount),updated_by=VALUES(updated_by)')->execute([$year,round((float)$amount,2),(int)user()['id'],$officeId]);}audit($pdo,'update','procurement_budgets',null,['budget_year'=>$year]);flash('Office procurement budgets saved for '.$year.'.');go('procurement-settings');
        }        if($action==='save_limits'&&$path==='procurement-settings'){
            foreach(($_POST['limit']??[]) as $roleId=>$amount){$roleId=(int)$roleId;if(!is_numeric($amount)||(float)$amount<0||(float)$amount>999999999999.99)continue;$pdo->prepare('UPDATE procurement_approval_limits l JOIN roles r ON r.id=l.role_id SET l.max_amount=?,l.updated_by=? WHERE l.role_id=?')->execute([round((float)$amount,2),(int)user()['id'],$roleId]);}
            audit($pdo,'update','procurement_approval_limits',null);flash('Delegated purchase approval limits saved.');go('procurement-settings');
        }
        http_response_code(400);exit('Unknown procurement action.');
    }

    if($path==='procurement-dashboard'){
        [$office,$region]=scope();$officeClause=$office?' AND office_id=?':($region?' AND (office_id=? OR office_id IN (SELECT id FROM offices WHERE region_id=?))':'');$scopeArgs=$office?[$office]:($region?[$region,$region]:[]);$q=$pdo->prepare("SELECT COUNT(*) FROM requisitions WHERE status='pending'$officeClause");$q->execute($scopeArgs);$pendingPr=(int)$q->fetchColumn();$q=$pdo->prepare("SELECT COUNT(*) FROM purchase_orders WHERE status IN ('submitted','approved')$officeClause");$q->execute($scopeArgs);$pendingPo=(int)$q->fetchColumn();$q=$pdo->prepare("SELECT COALESCE(SUM(total_amount),0) FROM purchase_orders WHERE status='released' AND YEAR(order_date)=YEAR(CURDATE())$officeClause");$q->execute($scopeArgs);$releasedSpend=(float)$q->fetchColumn();$q=$pdo->prepare('SELECT COUNT(*) invited,SUM(iv.invitation_status="responded") responded FROM rfq_vendors iv JOIN rfqs f ON f.id=iv.rfq_id WHERE f.issue_date>=DATE_FORMAT(CURDATE(),"%Y-01-01")'.($office?' AND f.office_id=?':($region?' AND (f.office_id=? OR f.office_id IN (SELECT id FROM offices WHERE region_id=?))':'')));$q->execute($scopeArgs);$response=$q->fetch()?:['invited'=>0,'responded'=>0];$responseRate=(int)$response['invited']?100*(int)$response['responded']/(int)$response['invited']:0;$q=$pdo->prepare("SELECT AVG(DATEDIFF(p.released_at,r.created_at)) FROM purchase_orders p JOIN requisitions r ON r.id=p.requisition_id WHERE p.status='released' AND p.released_at>=DATE_FORMAT(CURDATE(),'%Y-01-01')$officeClause");$q->execute($scopeArgs);$cycle=(float)$q->fetchColumn();layout('Procurement KPI dashboard',function()use($pendingPr,$pendingPo,$releasedSpend,$responseRate,$cycle){?><div class="procurement-shortcuts"><a href="<?=e(url('requisitions'))?>">Requisitions</a><a href="<?=e(url('rfqs'))?>">RFQs & quotations</a><a href="<?=e(url('purchase-orders'))?>">Purchase orders</a><a href="<?=e(url('procurement-reports'))?>">Reports</a></div><div class="metrics"><article><small>PENDING REQUISITIONS</small><b><?=number_format($pendingPr)?></b><span>Awaiting approval</span></article><article><small>PENDING PURCHASE ORDERS</small><b><?=number_format($pendingPo)?></b><span>Submitted or approved</span></article><article><small>RELEASED SPEND, YTD</small><b>₹<?=number_format($releasedSpend,2)?></b><span>Released purchase orders</span></article><article><small>RFQ RESPONSE RATE, YTD</small><b><?=number_format($responseRate,1)?>%</b><span>Invitations with quotations</span></article><article><small>AVERAGE PROCUREMENT CYCLE</small><b><?=number_format($cycle,1)?> days</b><span>PR submission to PO release</span></article></div><p class="notice">KPIs use current year and your organization scope. Final KPI targets and fiscal-year rules require JCI approval.</p><?php });exit;
    }    if($path==='rfqs'){
        [$office,$region]=scope();$where='';$args=[];if($office!==null){$where=' AND f.office_id=?';$args[]=$office;}elseif($region!==null){$where=' AND (f.office_id=? OR o.region_id=?)';array_push($args,$region,$region);}
        $q=$pdo->prepare('SELECT f.*,r.title requisition_title,o.name office_name,(SELECT COUNT(*) FROM rfq_vendors iv WHERE iv.rfq_id=f.id) vendor_count,(SELECT COUNT(*) FROM supplier_quotations sq WHERE sq.rfq_id=f.id) quote_count FROM rfqs f JOIN requisitions r ON r.id=f.requisition_id JOIN offices o ON o.id=f.office_id WHERE 1=1'.$where.' ORDER BY f.created_at DESC');$q->execute($args);$rows=$q->fetchAll();
        $sql="SELECT r.id,r.title,r.office_id,o.name AS office_name,o.region_id,r.created_at,r.estimated_amount FROM requisitions r JOIN offices o ON o.id=r.office_id WHERE r.status='approved' AND r.receive_date IS NULL AND NOT EXISTS(SELECT 1 FROM rfqs f WHERE f.requisition_id=r.id)";$a=[];if($office!==null){$sql.=' AND r.office_id=?';$a[]=$office;}elseif($region!==null){$sql.=' AND (r.office_id=? OR o.region_id=?)';array_push($a,$region,$region);}$sql.=' ORDER BY r.created_at DESC';$q=$pdo->prepare($sql);$q->execute($a);$eligible=$q->fetchAll();
        $vendors=$eligible ? $pdo->query('SELECT id,name,vendor_code FROM vendors
            WHERE active=1 AND blacklisted=0 ORDER BY name')->fetchAll() : [];
        $draft=$_SESSION['procurement_rfq_draft'] ?? [];
        unset($_SESSION['procurement_rfq_draft']);
        layout('RFQs and tenders',function()use($rows,$eligible,$vendors,$draft){?><div class="procurement-shortcuts"><a href="<?=e(url('requisitions'))?>">← Requisitions</a><a href="<?=e(url('purchase-orders'))?>">Purchase orders →</a></div><div class="master-layout"><?php render_procurement_rfq_form($eligible,$vendors,$draft); ?><div class="card"><div class="section"><div><h3>Issued requests</h3><p><?=count($rows)?> RFQs and tenders in your office scope</p></div></div><div class="scroll"><table><thead><tr><th>REQUEST</th><th>REQUISITION</th><th>OFFICE</th><th>DUE</th><th>VENDORS</th><th>QUOTES</th><th>STATUS</th><th>OPEN</th></tr></thead><tbody><?php foreach($rows as $r):?><tr><td><?=e($r['rfq_number'])?></td><td><?=e($r['requisition_title'])?></td><td><?=e($r['office_name'])?></td><td><?=e(date('d M Y',strtotime($r['response_due_date'])))?></td><td><?=$r['vendor_count']?></td><td><?=$r['quote_count']?></td><td><em class="<?=e($r['status'])?>"><?=e(strtoupper($r['status']))?></em></td><td><a href="<?=e(url('rfq-view?id='.$r['id']))?>">Details</a></td></tr><?php endforeach;if(!$rows):?><tr><td colspan="8" class="empty">No RFQs or tenders have been issued.</td></tr><?php endif;?></tbody></table></div></div></div><?php });exit;
    }
    if ($path==='rfq-view') {
        $rfq=procurement_visible_rfq($pdo,(int)($_GET['id'] ?? 0));
        if (!$rfq) { http_response_code(404); exit('Request not found in your scope.'); }
        header('Cache-Control: private, no-store');
        show_procurement_rfq($pdo,$rfq);
        exit;
    }
    if($path==='purchase-orders'){
        [$office,$region]=scope();$sql='SELECT p.*,v.name vendor_name,o.name office_name FROM purchase_orders p JOIN vendors v ON v.id=p.vendor_id JOIN offices o ON o.id=p.office_id WHERE 1=1';$args=[];if($office!==null){$sql.=' AND p.office_id=?';$args[]=$office;}elseif($region!==null){$sql.=' AND (p.office_id=? OR o.region_id=?)';array_push($args,$region,$region);}$sql.=' ORDER BY p.created_at DESC';$q=$pdo->prepare($sql);$q->execute($args);$rows=$q->fetchAll();layout('Purchase orders',function()use($rows){?><div class="procurement-shortcuts"><a href="<?=e(url('rfqs'))?>">← RFQs & quotations</a><a href="<?=e(url('procurement-settings'))?>">Delegated limits →</a></div><div class="card"><div class="section"><div><h3>Purchase order register</h3><p><?=count($rows)?> orders in your office scope</p></div></div><div class="scroll"><table><thead><tr><th>PO NUMBER</th><th>SUPPLIER</th><th>OFFICE</th><th>ORDER DATE</th><th>DELIVERY</th><th>TOTAL</th><th>STATUS</th><th>OPEN</th></tr></thead><tbody><?php foreach($rows as $r):?><tr><td><?=e($r['po_number'])?></td><td><?=e($r['vendor_name'])?></td><td><?=e($r['office_name'])?></td><td><?=e(date('d M Y',strtotime($r['order_date'])))?></td><td><?=e($r['delivery_date']?date('d M Y',strtotime($r['delivery_date'])):'—')?></td><td>₹<?=number_format((float)$r['total_amount'],2)?></td><td><em class="<?=e($r['status'])?>"><?=e(strtoupper($r['status']))?></em></td><td><a href="<?=e(url('purchase-order?id='.$r['id']))?>">Details</a></td></tr><?php endforeach;if(!$rows):?><tr><td colspan="8" class="empty">No purchase orders have been created.</td></tr><?php endif;?></tbody></table></div></div><?php });exit;
    }
    if($path==='procurement-reports'){
        $report=(string)($_GET['report']??'po-register');$validReports=['po-register','vendor-spend','rfq-response','pr-aging','po-aging','procurement-savings','budget-consumption'];if(!in_array($report,$validReports,true))$report='po-register';$from=(string)($_GET['from']??date('Y-m-01'));$to=(string)($_GET['to']??date('Y-m-d'));if(!valid_iso_date($from)||!valid_iso_date($to)||$from>$to){$from=date('Y-m-01');$to=date('Y-m-d');flash('Invalid report dates. Showing the current month.','error');}[$office,$region]=scope();$scopeSql='';$scopeArgs=[];$officeField=match($report){'po-register','vendor-spend','po-aging','procurement-savings'=>'p.office_id','rfq-response'=>'f.office_id','budget-consumption'=>'o.id',default=>'r.office_id'};if($office!==null){$scopeSql=" AND $officeField=?";$scopeArgs[]=$office;}elseif($region!==null){$alias=match($report){'po-register','vendor-spend'=>'o','rfq-response'=>'o',default=>'o'};$scopeSql=" AND ($officeField=? OR $alias.region_id=?)";array_push($scopeArgs,$region,$region);}
        if($report==='po-register'){$sql='SELECT p.po_number,v.name vendor,o.name office_name,p.order_date,p.delivery_date,p.subtotal,p.tax_amount,p.total_amount,p.status FROM purchase_orders p JOIN vendors v ON v.id=p.vendor_id JOIN offices o ON o.id=p.office_id WHERE p.order_date BETWEEN ? AND ?'.$scopeSql.' ORDER BY p.order_date DESC LIMIT 10000';$args=array_merge([$from,$to],$scopeArgs);}
        elseif($report==='vendor-spend'){$sql="SELECT v.vendor_code,v.name vendor,COUNT(p.id) released_orders,COALESCE(SUM(p.subtotal),0) taxable_spend,COALESCE(SUM(p.tax_amount),0) tax,COALESCE(SUM(p.total_amount),0) total_spend FROM purchase_orders p JOIN vendors v ON v.id=p.vendor_id JOIN offices o ON o.id=p.office_id WHERE p.status='released' AND p.order_date BETWEEN ? AND ?$scopeSql GROUP BY v.id,v.vendor_code,v.name ORDER BY total_spend DESC LIMIT 10000";$args=array_merge([$from,$to],$scopeArgs);}
        elseif($report==='rfq-response'){$sql='SELECT f.rfq_number,COUNT(DISTINCT iv.vendor_id) invited_vendors,COUNT(DISTINCT q.id) quotes_received,f.issue_date,f.response_due_date,f.status,o.name office_name FROM rfqs f JOIN offices o ON o.id=f.office_id LEFT JOIN rfq_vendors iv ON iv.rfq_id=f.id LEFT JOIN supplier_quotations q ON q.rfq_id=f.id AND q.vendor_id=iv.vendor_id WHERE f.issue_date BETWEEN ? AND ?'.$scopeSql.' GROUP BY f.id,f.rfq_number,f.issue_date,f.response_due_date,f.status,o.name ORDER BY f.issue_date DESC LIMIT 10000';$args=array_merge([$from,$to],$scopeArgs);}
        elseif($report==='po-aging'){$sql="SELECT p.po_number,v.name vendor,o.name office_name,p.status,p.total_amount,p.created_at,DATEDIFF(CURDATE(),DATE(p.created_at)) age_days FROM purchase_orders p JOIN vendors v ON v.id=p.vendor_id JOIN offices o ON o.id=p.office_id WHERE DATE(p.created_at) BETWEEN ? AND ? AND p.status IN ('submitted','approved')$scopeSql ORDER BY age_days DESC LIMIT 10000";$args=array_merge([$from,$to],$scopeArgs);}
        elseif($report==='procurement-savings'){$sql="SELECT p.po_number,r.title requisition,v.name vendor,o.name office_name,r.estimated_amount request_estimate,p.total_amount awarded_total,CASE WHEN r.estimated_amount IS NULL THEN NULL ELSE ROUND(r.estimated_amount-p.total_amount,2) END variance_vs_estimate,p.order_date FROM purchase_orders p JOIN requisitions r ON r.id=p.requisition_id JOIN vendors v ON v.id=p.vendor_id JOIN offices o ON o.id=p.office_id WHERE p.status='released' AND p.order_date BETWEEN ? AND ?$scopeSql ORDER BY variance_vs_estimate DESC LIMIT 10000";$args=array_merge([$from,$to],$scopeArgs);}
        elseif($report==='budget-consumption'){$sql="SELECT o.name office_name,b.budget_year,b.approved_amount approved_budget,COALESCE(SUM(CASE WHEN p.status IN ('submitted','approved','released') THEN p.total_amount ELSE 0 END),0) committed_amount,COALESCE(SUM(CASE WHEN p.status='released' THEN p.total_amount ELSE 0 END),0) released_spend,ROUND(b.approved_amount-COALESCE(SUM(CASE WHEN p.status IN ('submitted','approved','released') THEN p.total_amount ELSE 0 END),0),2) available_budget,ROUND(100*COALESCE(SUM(CASE WHEN p.status IN ('submitted','approved','released') THEN p.total_amount ELSE 0 END)/NULLIF(b.approved_amount,0),0),2) committed_percent FROM procurement_budgets b JOIN offices o ON o.id=b.office_id LEFT JOIN purchase_orders p ON p.office_id=b.office_id AND YEAR(p.order_date)=b.budget_year WHERE b.budget_year BETWEEN YEAR(?) AND YEAR(?)$scopeSql GROUP BY b.id,o.name,b.budget_year,b.approved_amount ORDER BY b.budget_year DESC,o.name LIMIT 10000";$args=array_merge([$from,$to],$scopeArgs);}
        else{$sql="SELECT CONCAT('JDP-PR-',LPAD(r.id,5,'0')) requisition,r.title,r.status,o.name office_name,u.name requester,r.created_at,DATEDIFF(CURDATE(),DATE(r.created_at)) age_days,r.estimated_amount FROM requisitions r JOIN offices o ON o.id=r.office_id JOIN users u ON u.id=r.created_by WHERE DATE(r.created_at) BETWEEN ? AND ? AND r.status IN ('pending','approved')$scopeSql ORDER BY age_days DESC LIMIT 10000";$args=array_merge([$from,$to],$scopeArgs);}
        $q=$pdo->prepare($sql);$q->execute($args);$rows=$q->fetchAll();if(($_GET['format']??'')==='csv'){header('Content-Type: text/csv; charset=utf-8');header('Content-Disposition: attachment; filename="jci-procurement-'.$report.'-'.date('Ymd').'.csv"');$out=fopen('php://output','w');if($rows){fputcsv($out,array_keys($rows[0]));foreach($rows as $row)fputcsv($out,array_values($row));}fclose($out);exit;}$labels=['po-register'=>'Purchase order register','vendor-spend'=>'Vendor spend analysis','rfq-response'=>'RFQ response summary','pr-aging'=>'Requisition aging','po-aging'=>'Pending PO aging','procurement-savings'=>'Estimate variance report','budget-consumption'=>'Budget consumption'];layout('Procurement reports',function()use($rows,$report,$from,$to,$labels){?><div class="procurement-shortcuts"><a href="<?=e(url('rfqs'))?>">← RFQs & quotations</a><a href="<?=e(url('purchase-orders'))?>">Purchase orders →</a></div><div class="card formcard reportform"><form method="get"><label>Report<select name="report"><?php foreach($labels as $key=>$label):?><option value="<?=e($key)?>" <?=$report===$key?'selected':''?>><?=e($label)?></option><?php endforeach;?></select></label><label>From<input type="date" name="from" value="<?=e($from)?>"></label><label>To<input type="date" name="to" value="<?=e($to)?>"></label><div class="actions"><button class="btn">Apply filters</button><a class="btn" href="<?=e(url('procurement-reports?'.http_build_query(['report'=>$report,'from'=>$from,'to'=>$to,'format'=>'csv'])))?>">Export CSV</a></div></form></div><div class="card"><div class="section"><div><h3><?=e($labels[$report])?></h3><p><?=count($rows)?> records · restricted to your office scope</p></div></div><div class="scroll"><table><thead><tr><?php if($rows)foreach(array_keys($rows[0]) as $col):?><th><?=e(strtoupper(str_replace('_',' ',$col)))?></th><?php endforeach;?></tr></thead><tbody><?php foreach($rows as $row):?><tr><?php foreach($row as $value):?><td><?=e($value)?></td><?php endforeach;?></tr><?php endforeach;if(!$rows):?><tr><td class="empty">No records match these dates.</td></tr><?php endif;?></tbody></table></div></div><?php });exit;
    }
    if($path==='purchase-order'){
        $po=procurement_visible_po($pdo,(int)($_GET['id']??0));if(!$po){http_response_code(404);exit('Purchase order not found in your scope.');}$q=$pdo->prepare('SELECT i.*,p.sku,p.name,p.unit FROM purchase_order_items i JOIN products p ON p.id=i.product_id WHERE i.purchase_order_id=? ORDER BY i.line_number');$q->execute([$po['id']]);$items=$q->fetchAll();$events=$pdo->prepare('SELECT e.*,u.name user_name FROM purchase_order_events e JOIN users u ON u.id=e.user_id WHERE e.purchase_order_id=? ORDER BY e.created_at');$events->execute([$po['id']]);$history=$events->fetchAll();$revQ=$pdo->prepare('SELECT r.revision_no,r.reason,r.created_at,u.name updated_by FROM purchase_order_revisions r JOIN users u ON u.id=r.updated_by WHERE r.purchase_order_id=? ORDER BY r.revision_no DESC');$revQ->execute([$po['id']]);$revisions=$revQ->fetchAll();$ackQ=$pdo->prepare('SELECT status,sent_at,responded_at,response_comment,expires_at FROM purchase_order_supplier_acknowledgements WHERE purchase_order_id=?');$ackQ->execute([$po['id']]);$supplierAck=$ackQ->fetch()?:null;$approversQ=$pdo->prepare("SELECT u.id,u.name,r.code role_code,l.max_amount FROM users u JOIN roles r ON r.id=u.role_id JOIN procurement_approval_limits l ON l.role_id=r.id JOIN offices a ON a.id=u.office_id JOIN offices p ON p.id=? WHERE u.is_active=1 AND u.id<>? AND l.max_amount>=? AND u.role_id=COALESCE((SELECT required_role_id FROM workflow_rules WHERE kind='purchase_order'),u.role_id) AND (r.code IN ('ADMIN','HO_MANAGER','PROCUREMENT_HEAD','DIRECTOR') OR a.id=p.id OR a.id=p.region_id OR a.region_id=p.region_id) ORDER BY l.max_amount,u.name");$approversQ->execute([(int)$po['office_id'],(int)$po['created_by'],(float)$po['total_amount']]);$approvers=$approversQ->fetchAll();$canApprove=$po['status']==='submitted'&&(int)$po['approver_id']===(int)user()['id'];if($po['status']==='submitted'&&!$canApprove){$delegateCheck=$pdo->prepare("SELECT d.id FROM procurement_delegations d JOIN users u ON u.id=d.delegatee_id JOIN roles r ON r.id=u.role_id JOIN procurement_approval_limits l ON l.role_id=r.id WHERE d.delegator_id=? AND d.delegatee_id=? AND d.status='approved' AND d.start_date<=CURDATE() AND d.end_date>=CURDATE() AND u.is_active=1 AND l.max_amount>=? LIMIT 1");$delegateCheck->execute([(int)$po['approver_id'],(int)user()['id'],(float)$po['total_amount']]);$canApprove=(bool)$delegateCheck->fetchColumn();}
        $supplierEmailQuery=$pdo->prepare("SELECT kind,revision,status,attempts,next_attempt_at,sent_at,last_error
            FROM procurement_emails WHERE source_id=? AND kind IN ('po_release','po_cancellation') ORDER BY id DESC");
        $supplierEmailQuery->execute([$po['id']]);
        $supplierEmails=$supplierEmailQuery->fetchAll();
        layout('Purchase order detail',function()use($po,$items,$history,$approvers,$revisions,$supplierAck,$canApprove,$supplierEmails){?><div class="procurement-shortcuts"><a href="<?=e(url('rfqs'))?>">RFQs & quotations →</a><button class="btn btn-light" type="button" onclick="window.print()">Print purchase order</button></div><div class="hero po-document"><small>JCI ENTERPRISE JDP · <?=e($po['office_name'])?></small><h2><?=e($po['po_number'])?></h2><p><?=e($po['vendor_name'])?> · <?=e(date('d M Y',strtotime($po['order_date'])))?> · Revision <?=e($po['revision'])?></p><p>Status: <b><?=e(strtoupper($po['status']))?></b><?php if($po['delivery_date']):?> · Delivery by <?=e(date('d M Y',strtotime($po['delivery_date'])))?><?php endif;?></p></div><div class="card po-document"><div class="scroll"><table><thead><tr><th>ITEM</th><th>QUANTITY</th><th>UNIT PRICE</th><th>GST</th><th>TAXABLE</th><th>TAX</th><th>TOTAL</th></tr></thead><tbody><?php foreach($items as $i):?><tr><td><?=e($i['sku'].' · '.$i['name'])?></td><td><?=e($i['quantity'].' '.$i['unit'])?></td><td>₹<?=number_format((float)$i['unit_price'],2)?></td><td><?=number_format((float)$i['gst_rate'],2)?>%</td><td>₹<?=number_format((float)$i['taxable_amount'],2)?></td><td>₹<?=number_format((float)$i['gst_amount'],2)?></td><td>₹<?=number_format((float)$i['total_amount'],2)?></td></tr><?php endforeach;?></tbody><tfoot><tr><th colspan="4">TOTAL</th><th>₹<?=number_format((float)$po['subtotal'],2)?></th><th>₹<?=number_format((float)$po['tax_amount'],2)?></th><th>₹<?=number_format((float)$po['total_amount'],2)?></th></tr></tfoot></table></div><?php if(in_array($po['status'],['draft','rejected'],true)&&((int)$po['created_by']===(int)user()['id']||can('ADMIN','HO_MANAGER','RO_MANAGER'))||($po['status']==='submitted'&&(int)$po['created_by']===(int)user()['id'])||(in_array($po['status'],['approved','released'],true)&&can('ADMIN','HO_MANAGER','RO_MANAGER','PROCUREMENT_HEAD','DIRECTOR'))):?><form method="post" class="compact-form"><input type="hidden" name="_csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="cancel_po"><input type="hidden" name="po_id" value="<?=$po['id']?>"><label>Cancellation / withdrawal reason<input name="reason" maxlength="500" required></label><button class="btn btn-light">Cancel or withdraw order</button></form><?php endif;?><?php if($supplierAck):?><p class="notice">Supplier acknowledgement: <b><?=e(strtoupper($supplierAck['status']))?></b><?php if($supplierAck['responded_at']):?> · <?=e(date('d M Y H:i',strtotime($supplierAck['responded_at'])))?><?php endif;?><?=!empty($supplierAck['response_comment'])?' · '.e($supplierAck['response_comment']):''?></p><?php endif; render_procurement_po_emails($po,$supplierEmails,$supplierAck); ?><div class="section"><div><h3>Supplier terms</h3><p><?=e($po['payment_terms']?:'No payment terms provided')?></p></div><span>Authority approver: <?=e($po['approver']?:'Not assigned')?></span></div><?php if(in_array($po['status'],['draft','rejected'],true)&&can_access('procurement','create')):?><?php if(!$approvers):?><p class="notice error">No in-scope approver has a configured limit covering this PO. An administrator must configure delegated approval limits.</p><?php else:?><form method="post" class="compact-form"><input type="hidden" name="_csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="submit_po"><input type="hidden" name="po_id" value="<?=$po['id']?>"><label>Delivery date<input type="date" name="delivery_date" min="<?=e(date('Y-m-d'))?>"></label><label>Approver<select name="approver_id" required><option value="">Select authority</option><?php foreach($approvers as $a):?><option value="<?=$a['id']?>"><?=e($a['name'].' · '.$a['role_code'].' · Limit ₹'.number_format((float)$a['max_amount'],2))?></option><?php endforeach;?></select></label><button class="btn">Submit for approval</button></form><?php endif;?><?php endif;?><?php if($po['status']==='submitted'&&$canApprove&&(int)$po['created_by']!==(int)user()['id']):?><form method="post" class="compact-form"><input type="hidden" name="_csrf" value="<?=e(csrf())?>"><input type="hidden" name="po_id" value="<?=$po['id']?>"><label>Decision comment<input name="comment" maxlength="500"></label><button class="btn" name="action" value="approve_po">Approve</button><button class="btn btn-light" name="action" value="reject_po">Return</button></form><?php endif;?><?php if($po['status']==='approved'&&can('ADMIN','HO_MANAGER','RO_MANAGER')):?><form method="post" class="procurement-footer-form"><input type="hidden" name="_csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="release_po"><input type="hidden" name="po_id" value="<?=$po['id']?>"><button class="btn">Release order to supplier</button></form><?php endif;?></div><?php if($po['status']==='released'&&can_access('procurement','edit')):?><div class="card formcard"><div class="section"><div><h3>Amend released order</h3><p>Existing lines stay in place. Saving an amendment archives this revision and sends the changed order back for approval.</p></div></div><form method="post" class="compact-form"><input type="hidden" name="_csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="amend_po"><input type="hidden" name="po_id" value="<?=$po['id']?>"><label>Amendment reason<input name="reason" maxlength="500" required></label><label>Delivery date<input name="delivery_date" type="date" min="<?=e(date('Y-m-d'))?>" value="<?=e($po['delivery_date']??'')?>"></label><label>Payment terms<input name="payment_terms" maxlength="500" value="<?=e($po['payment_terms']??'')?>"></label><div class="scroll"><table><thead><tr><th>ITEM</th><th>QTY</th><th>UNIT PRICE</th><th>GST %</th></tr></thead><tbody><?php foreach($items as $i):?><tr><td><?=e($i['sku'].' · '.$i['name'])?></td><td><?=e($i['quantity'].' '.$i['unit'])?></td><td><input name="amend_unit_price[<?=$i['id']?>]" type="number" min="0" step="0.01" value="<?=e($i['unit_price'])?>" required></td><td><input name="amend_gst_rate[<?=$i['id']?>]" type="number" min="0" max="<?=GST_RATE_MAX?>" step="0.01" value="<?=e($i['gst_rate'])?>" required></td></tr><?php endforeach;?></tbody></table></div><button class="btn">Save amendment and require approval</button></form></div><?php endif;?>
<div class="card"><div class="section"><div><h3>Status history</h3><p>Recorded status changes and decision comments</p></div></div><div class="scroll"><table><tr><th>TIME</th><th>USER</th><th>EVENT</th><th>COMMENT</th></tr><?php foreach($history as $event):?><tr><td><?=e(date('d M Y H:i',strtotime($event['created_at'])))?></td><td><?=e($event['user_name'])?></td><td><?=e(strtoupper($event['event']))?></td><td><?=e($event['comment']?:'—')?></td></tr><?php endforeach;?></table></div></div><?php if($revisions):?><div class="card"><div class="section"><div><h3>Archived PO revisions</h3><p>Previous header and line details are retained with each amendment.</p></div></div><div class="scroll"><table><tr><th>REVISION</th><th>AMENDMENT REASON</th><th>UPDATED BY</th><th>TIME</th></tr><?php foreach($revisions as $rev):?><tr><td><?=e($rev['revision_no'])?></td><td><?=e($rev['reason'])?></td><td><?=e($rev['updated_by'])?></td><td><?=e(date('d M Y H:i',strtotime($rev['created_at'])))?></td></tr><?php endforeach;?></table></div></div><?php endif;?><?php }, ['purchase-orders', 'Purchase orders']);exit;
    }
    if($path==='procurement-settings'){
        $roles=$pdo->query("SELECT r.id,r.code,r.name,l.max_amount,l.updated_at,u.name updated_by FROM procurement_approval_limits l JOIN roles r ON r.id=l.role_id LEFT JOIN users u ON u.id=l.updated_by ORDER BY r.id")->fetchAll();$rules=$pdo->query('SELECT * FROM procurement_rules WHERE id=1')->fetch();$offices=$pdo->query("SELECT o.id,o.code,o.name,COALESCE(b.approved_amount,0) approved_amount FROM offices o LEFT JOIN procurement_budgets b ON b.office_id=o.id AND b.budget_year=YEAR(CURDATE()) WHERE o.type IN ('DPC','RO','HO') AND o.is_active=1 ORDER BY FIELD(o.type,'HO','RO','DPC'),o.name")->fetchAll();layout('Procurement authority limits',function()use($roles,$rules,$offices){?><div class="procurement-shortcuts"><a href="<?=e(url('purchase-orders'))?>">← Purchase orders</a><a href="<?=e(url('rfqs'))?>">RFQs & quotations →</a></div><div class="card formcard"><div class="section"><div><h3>Delegated purchase approval limits</h3><p>Set the maximum total PO value each role may approve. Values start at zero until JCI's approved authority matrix is entered.</p></div></div><form method="post" class="user-form"><input type="hidden" name="_csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="save_limits"><div class="scroll wide"><table><thead><tr><th>ROLE</th><th>MAXIMUM PO VALUE (₹)</th><th>LAST UPDATED</th></tr></thead><tbody><?php foreach($roles as $r):?><tr><td><b><?=e($r['name'])?></b><small><?=e($r['code'])?></small></td><td><input type="number" min="0" max="999999999999.99" step="0.01" name="limit[<?=$r['id']?>]" value="<?=e($r['max_amount'])?>" ></td><td><?=e($r['updated_at']?date('d M Y H:i',strtotime($r['updated_at'])):'—')?><?=!empty($r['updated_by'])?' · '.e($r['updated_by']):''?></td></tr><?php endforeach;?></tbody></table></div><div class="actions wide"><button class="btn">Save authority limits</button></div></form><p class="notice">Enter only the authority amounts approved by JCI. The system does not assign financial authority by itself. PO approval also enforces office scope and maker-checker separation.</p><form method="post" class="user-form"><input type="hidden" name="_csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="save_rules"><label>Competitive procurement threshold (₹)<input type="number" min="0" max="999999999999.99" step="0.01" name="competitive_threshold" value="<?=e($rules['competitive_threshold'])?>" required></label><label>Minimum valid quotations above threshold<input type="number" min="2" max="25" step="1" name="minimum_quotes" value="<?=e($rules['minimum_quotes'])?>" required></label><div class="actions wide"><button class="btn">Save competition rules</button></div></form><form method="post" class="user-form"><input type="hidden" name="_csrf" value="<?=e(csrf())?>"><input type="hidden" name="action" value="save_budgets"><div class="scroll wide"><table><thead><tr><th>OFFICE BUDGET, <?=e(date('Y'))?></th><th>APPROVED PROCUREMENT BUDGET (₹)</th></tr></thead><tbody><?php foreach($offices as $office):?><tr><td><?=e($office['name'].' · '.$office['code'])?></td><td><input type="number" min="0" max="999999999999.99" step="0.01" name="budget[<?=$office['id']?>]" value="<?=e($office['approved_amount'])?>"></td></tr><?php endforeach;?></tbody></table></div><button class="btn">Save approved office budgets</button></form><p class="notice">The SRS requires competitive quotations above JCI's defined threshold. The initial threshold is ₹0, so at least three valid quotations are required for all awards until an administrator enters JCI's approved threshold.</p></div><?php });exit;
    }
}
