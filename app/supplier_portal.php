<?php
declare(strict_types=1);

function supplier_notice(string $title, string $message, int $status = 200): never
{
    http_response_code($status);
    page_head($title);
    ?>
    <body class="supplier-page">
        <main class="supplier-content">
            <div class="card supplier-result">
                <h1><?=e($title)?></h1>
                <p><?=e($message)?></p>
            </div>
        </main>
    </body>
    </html>
    <?php
    exit;
}



function handle_supplier_quote_portal(PDO $pdo,string $path,string $method): void
{
    header('Cache-Control: private, no-store');
    header('Referrer-Policy: no-referrer');
    if (!in_array($method,['GET','POST'],true)) { http_response_code(405); exit; }
    $supplied=$method==='POST' ? ($_POST['token'] ?? '') : ($_GET['token'] ?? '');
    $token=is_string($supplied) ? trim($supplied) : '';
    $fail = static function (string $message): never { supplier_notice('Supplier quotation', $message, 400); };
    if(!preg_match('/^[a-f0-9]{64}$/',$token))$fail('This invitation link is invalid. Ask the JCI procurement contact to resend the RFQ.');
    $q=$pdo->prepare("SELECT t.id token_id,t.expires_at,t.used_at,f.id rfq_id,f.rfq_number,f.status,f.response_due_date,f.terms,f.is_tender,v.id vendor_id,v.name vendor_name,v.active,v.blacklisted,r.id requisition_id FROM rfq_vendor_portal_tokens t JOIN rfqs f ON f.id=t.rfq_id JOIN vendors v ON v.id=t.vendor_id JOIN requisitions r ON r.id=f.requisition_id WHERE t.token_hash=?");$q->execute([hash('sha256',$token)]);$ctx=$q->fetch();
    if(!$ctx||$ctx['used_at']||strtotime($ctx['expires_at'])<time()||!rfq_accepts_responses($ctx,date('Y-m-d'))||!$ctx['active']||$ctx['blacklisted'])$fail('This supplier invitation has expired, was already used, or is no longer open. Contact the JCI procurement office.');
    $itemsQ=$pdo->prepare('SELECT ri.id,ri.quantity,ri.remarks,p.sku,p.name,p.unit FROM requisition_items ri JOIN products p ON p.id=ri.product_id WHERE ri.requisition_id=? ORDER BY ri.line_number');$itemsQ->execute([(int)$ctx['requisition_id']]);$items=$itemsQ->fetchAll();if(!$items)$fail('The RFQ has no quoteable line items. Contact the JCI procurement office.');
    if ($method==='POST') {
        try {
            save_procurement_quote($pdo,(int)$ctx['rfq_id'],(int)$ctx['vendor_id'],$_POST,hash('sha256',$token));
        } catch (DomainException $error) { $fail($error->getMessage()); }
        catch (Throwable $error) {
            error_log('Supplier quotation could not be saved for request '.(int)$ctx['rfq_id']);
            $fail('The quotation could not be recorded. Contact JCI procurement.');
        }
        supplier_notice('Quotation received', 'Your response for ' . $ctx['rfq_number'] . ' has been recorded. You may close this page.');
    }
    render_supplier_quote_response($ctx,$items,$token);
}

function render_supplier_quote_response(array $ctx, array $items, string $token, bool $open=false): void
{
    page_head('Respond to ' . $ctx['rfq_number']); ?><body class="supplier-page"><main class="supplier-content"><div class="hero"><small>JCI SUPPLIER RESPONSE</small><h1><?=e($ctx['rfq_number'])?></h1><p><?php if (!$open): ?><?=e($ctx['vendor_name'])?> · <?php endif; ?>Due <?=e(date('d M Y',strtotime($ctx['response_due_date'])))?></p><?php if($ctx['is_tender']):?><p>Your bid stays sealed until Procurement opens the tender after the deadline.</p><?php endif;?><?php if($ctx['terms']):?><p><?=nl2br(e($ctx['terms']))?></p><?php endif;?></div><form method="post" class="card formcard"><input type="hidden" name="token" value="<?=e($token)?>">
        <?php if ($open): ?>
            <input type="hidden" name="id" value="<?=(int)$ctx['id']?>">
            <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
            <label>Supplier name<input name="supplier_name" minlength="2" maxlength="150" required></label>
            <label>Work email<input name="contact_email" type="email" maxlength="190" required></label>
            <label>GSTIN (if registered)<input name="gstin" minlength="15" maxlength="15"></label>
        <?php endif; ?><label>Supplier quotation reference<input name="vendor_reference" maxlength="100" required></label><label>Quotation date<input name="quote_date" type="date" max="<?=e(date('Y-m-d'))?>" value="<?=e(date('Y-m-d'))?>" required></label><label>Valid until<input name="valid_until" type="date"></label><label>Delivery lead time (days)<input name="delivery_days" type="number" min="0" max="3650" required></label><label class="wide">Payment terms<input name="payment_terms" maxlength="500"></label><div class="scroll wide"><table><thead><tr><th>ITEM</th><th>REQUESTED QTY</th><th>UNIT PRICE</th><th>GST %</th><th>REMARKS</th></tr></thead><tbody><?php foreach($items as $it):?><tr><td><?=e($it['sku'].' · '.$it['name'])?></td><td><?=e($it['quantity'].' '.$it['unit'])?></td><td><input name="unit_price[<?=$it['id']?>]" type="number" min="0" max="999999999999.99" step="0.01" required></td><td><input name="gst_rate[<?=$it['id']?>]" type="number" min="0" max="<?=GST_RATE_MAX?>" step="0.01" required></td><td><input name="remarks[<?=$it['id']?>]" maxlength="500"></td></tr><?php endforeach;?></tbody></table></div><div class="actions wide"><button class="btn">Submit quotation</button></div></form></main></body></html><?php
}

function handle_supplier_po_ack(PDO $pdo): void
{
    $token=trim((string)($_POST['token']??$_GET['token']??''));if(!preg_match('/^[a-f0-9]{64}$/',$token)){supplier_notice('Purchase order acknowledgement', 'Invalid supplier acknowledgement link.', 400);}$q=$pdo->prepare("SELECT a.*,p.po_number,p.order_date,p.delivery_date,p.total_amount,v.name vendor_name FROM purchase_order_supplier_acknowledgements a JOIN purchase_orders p ON p.id=a.purchase_order_id JOIN vendors v ON v.id=p.vendor_id WHERE a.token_hash=?");$q->execute([hash('sha256',$token)]);$ack=$q->fetch();if(!$ack||$ack['status']!=='pending'||strtotime($ack['expires_at'])<time()){supplier_notice('Purchase order acknowledgement', 'This purchase order acknowledgement link is expired or already completed.', 410);}if($_SERVER['REQUEST_METHOD']==='POST'){$answer=(string)($_POST['response']??'');$comment=mb_substr(trim((string)($_POST['comment']??'')),0,500);if(!in_array($answer,['accepted','declined'],true)||($answer==='declined'&&$comment==='')){supplier_notice('Purchase order acknowledgement', 'Choose accept or decline. A reason is required to decline.', 422);}$update=$pdo->prepare("UPDATE purchase_order_supplier_acknowledgements SET status=?,response_comment=?,responded_at=NOW() WHERE id=? AND status='pending'");$update->execute([$answer,$comment?:null,(int)$ack['id']]);if($update->rowCount()!==1){supplier_notice('Purchase order acknowledgement', 'This acknowledgement was already submitted.', 409);}$pdo->prepare("INSERT INTO audit_logs(user_id,office_id,action,entity_type,entity_id,details_json,ip_address) SELECT NULL,p.office_id,'supplier_po_ack','purchase_order',p.id,JSON_OBJECT('status',?,'comment',?),NULL FROM purchase_orders p WHERE p.id=?")->execute([$answer,$comment?:null,(int)$ack['purchase_order_id']]);supplier_notice('Response recorded', 'Thank you. Your purchase order response has been sent to JCI.');}
    page_head('Purchase order acknowledgement'); ?><body class="supplier-page"><main class="supplier-content"><div class="hero"><small>SUPPLIER PURCHASE ORDER</small><h1><?=e($ack['po_number'])?></h1><p><?=e($ack['vendor_name'])?> · Order date <?=e(date('d M Y',strtotime($ack['order_date'])))?></p><p>Total: ₹<?=number_format((float)$ack['total_amount'],2)?><?php if($ack['delivery_date']):?> · Delivery by <?=e(date('d M Y',strtotime($ack['delivery_date'])))?><?php endif;?></p></div><form method="post" class="card formcard"><input type="hidden" name="token" value="<?=e($token)?>"><label class="wide">Comment / decline reason<textarea name="comment" maxlength="500" rows="3"></textarea></label><div class="actions wide"><button class="btn" name="response" value="accepted">Acknowledge and accept</button><button class="btn btn-light" name="response" value="declined">Decline PO</button></div></form></main></body></html><?php
}