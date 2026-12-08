<?php
declare(strict_types=1);

function sales_order_statuses(): array
{
    return ['pending'=>'Awaiting approval','confirmed'=>'Confirmed','dispatched'=>'Dispatched','invoiced'=>'Invoiced','cancelled'=>'Cancelled'];
}

function sales_order_approver_label(array $order): string
{
    return match (sales_order_approval_role((string)$order['total_amount'])) {
        'SALES_MANAGER'=>'Sales Manager', 'SALES_HEAD'=>'Sales Head', 'DIRECTOR'=>'Director',
    };
}

function handle_sales_orders(PDO $pdo, string $path, string $method): void
{
    if (!in_array($path,['sales-orders','sales-order'],true)) { return; }
    auth();
    if (!can_access('sales') && !can_access('sales_orders')) { http_response_code(403); exit('Permission denied.'); }
    header('Cache-Control: private, no-store');
    $id=filter_var($_GET['id'] ?? '',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 0;
    if ($method==='POST') {
        verify_csrf();
        $action=$_POST['action'] ?? '';
        $quotationId=0;
        try {
            if ($path==='sales-orders' && $action==='prepare') {
                require_access('sales','create');
                $quotationId=filter_var($_POST['quotation_id'] ?? '',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 0;
                $delivery=$_POST['delivery_on'] ?? '';
                if (!is_string($delivery)) { throw new DomainException('Choose a valid delivery date.'); }
                $orderId=prepare_sales_order($pdo,$quotationId,$delivery);
                go('sales-order?id='.$orderId);
            }
            if ($path!=='sales-order' || !is_string($action)) { http_response_code(405); exit; }
            $order=find_sales_order($pdo,$id);
            if (!$order) { http_response_code(404); exit('Order not found in your scope.'); }
            if ($action==='record_delivery') {
                require_access('sales','create');
                $upload=$_FILES['delivery_proof'] ?? null;
                $proof=($upload['error'] ?? UPLOAD_ERR_NO_FILE)===UPLOAD_ERR_NO_FILE ? null : read_vendor_compliance_upload($upload);
                record_sales_delivery($pdo,$id,$_POST,$proof);
                flash('Delivery confirmation recorded.');
                go('sales-order?id='.$id);
            }
            $invoice=change_sales_order($pdo,$order,$action,$_POST);
            flash(match ($action) {'confirm'=>'Order confirmed.','cancel'=>'Order cancelled.','request_qc'=>'Outgoing quality request saved.','dispatch'=>'Dispatch recorded.','invoice'=>'Invoice posted.'});
            if ($invoice) { go('invoice?id='.$invoice); }
        } catch (SaleCreditBlocked $error) {
            try { audit($pdo,'sales_order_credit_blocked','sales_order',$id,['action'=>$action,'reason'=>$error->getMessage()]); }
            catch (Throwable $auditError) { error_log($auditError->getMessage()); }
            flash($error->getMessage(),'error');
        } catch (DomainException $error) { flash($error->getMessage(),'error'); }
        catch (Throwable $error) {
            error_log($error->getMessage());
            flash('The order action could not be saved. Try again.','error');
        }
        if ($path==='sales-orders') { go($quotationId ? 'sales-quotation?id='.$quotationId : $path); }
        go('sales-order?id='.$id);
    }
    if ($method!=='GET') { http_response_code(405); exit; }
    if ($path==='sales-order') {
        $order=find_sales_order($pdo,$id);
        if (!$order) { http_response_code(404); exit('Order not found in your scope.'); }
        if (($_GET['download'] ?? '')==='delivery-proof') { download_sales_delivery_proof($pdo,$id); }
        $items=sales_quotation_items($pdo,(int)$order['quotation_id']);
        render_sales_order($order,$items,sales_dispatch_quality_status($pdo,$id,$items),sales_delivery_record($pdo,$id));
        exit;
    }

    $statuses=sales_order_statuses();
    $status=$_GET['status'] ?? '';
    if (!is_string($status) || ($status!=='' && !isset($statuses[$status]))) { go('sales-orders'); }
    $args=[];
    $from='FROM sales_order_headers s JOIN sales_quotations q ON q.id=s.quotation_id
           JOIN offices o ON o.id=s.office_id WHERE 1=1'.sales_order_scope_sql($args);
    if ($status!=='') { $from.=' AND s.status=?'; $args[]=$status; }
    $count=$pdo->prepare('SELECT COUNT(*) '.$from);
    $count->execute($args);
    $last=max(1,(int)ceil((int)$count->fetchColumn()/50));
    $page=min($last,max(1,filter_var($_GET['page'] ?? 1,FILTER_VALIDATE_INT) ?: 1));
    $query=$pdo->prepare('SELECT s.*,q.quotation_number,q.customer_name,q.total_amount,o.name AS office_name,
                         (SELECT delivered_on FROM sales_order_deliveries d WHERE d.order_id=s.id) AS delivered_on '.$from.
                         ' ORDER BY s.id DESC LIMIT 50 OFFSET '.(($page-1)*50));
    $query->execute($args);
    render_sales_orders($query->fetchAll(),$status,$page,$last);
    exit;
}

function render_sales_orders(array $orders, string $status, int $page, int $last): void
{
    $statuses=sales_order_statuses();
    layout('Sales orders',function () use ($orders,$statuses,$status,$page,$last) {
        if (can_access('sales')) { ?><div class="procurement-shortcuts"><a href="<?=e(url('sales-quotations'))?>">Sales quotations</a></div><?php } ?>
        <div class="card formcard reportform"><form method="get">
            <label>Status<select name="status"><option value="">All orders</option>
            <?php foreach ($statuses as $code=>$label): ?><option value="<?=e($code)?>" <?=$status===$code?'selected':''?>><?=e($label)?></option><?php endforeach; ?>
            </select></label><div><button class="btn">Filter</button></div>
        </form></div>
        <div class="card"><div class="scroll"><table>
            <thead><tr><th>ORDER</th><th>CUSTOMER</th><th>OFFICE</th><th>DELIVERY DATE</th><th>PAYABLE</th><th>STATUS</th></tr></thead>
            <tbody><?php foreach ($orders as $order): ?><tr>
                <td><a href="<?=e(url('sales-order?id='.$order['id']))?>"><?=e($order['order_number'])?></a><small><?=e($order['quotation_number'])?></small></td>
                <td><?=e($order['customer_name'])?></td><td><?=e($order['office_name'])?></td><td><?=e($order['delivery_on'])?></td>
                <td>₹<?=number_format((float)$order['net_payable'],2)?></td>
                <td><?=e($statuses[$order['status']])?>
                    <?php if ($order['status']==='pending'): ?><small><?=e(sales_order_approver_label($order))?></small>
                    <?php elseif ($order['delivered_on']): ?><small>Delivered <?=e($order['delivered_on'])?></small>
                    <?php elseif ($order['dispatched_on']): ?><small>Awaiting delivery confirmation</small><?php endif; ?>
                </td>
            </tr><?php endforeach; ?>
            <?php if (!$orders): ?><tr><td colspan="6">No orders match your scope and filter.</td></tr><?php endif; ?></tbody>
        </table></div>
        <?php if ($last>1): ?><nav class="report-pagination" aria-label="Sales order pages">
            <?php if ($page>1): ?><a class="btn btn-light" href="<?=e(url('sales-orders?'.http_build_query(['status'=>$status,'page'=>$page-1])))?>">Previous</a><?php endif; ?>
            <span>Page <?=$page?> of <?=$last?></span>
            <?php if ($page<$last): ?><a class="btn btn-light" href="<?=e(url('sales-orders?'.http_build_query(['status'=>$status,'page'=>$page+1])))?>">Next</a><?php endif; ?>
        </nav><?php endif; ?></div><?php
    });
}

function render_sales_order(array $order, array $items, array $quality, ?array $delivery): void
{
    $status=$order['status'];
    $label=sales_order_statuses()[$status];
    $create=can_access('sales','create');
    layout('Sales order',function () use ($order,$items,$status,$label,$create,$quality,$delivery) {
        ?><div class="procurement-shortcuts invoice-actions">
            <?php if (can_access('sales')): ?><a href="<?=e(url('sales-quotation?id='.$order['quotation_id']))?>">View quotation</a>
                <?php if ($order['invoice_id']): ?><a href="<?=e(url('invoice?id='.$order['invoice_id']))?>">View invoice</a><?php endif; ?>
            <?php endif; ?>
            <?php if ($quality['requested']): ?><a href="<?=e(url('inventory-quality?order_id='.$order['id']))?>">Outgoing inspection history</a><?php endif; ?>
            <?php if ($order['dispatched_on']): ?><button class="btn btn-light" type="button" onclick="window.print()">Print dispatch details</button><?php endif; ?>
        </div>
        <article class="invoice-paper">
            <div class="invoice-head">
                <div><h2><?=e($order['customer_name'])?></h2><p><?=e($order['customer_code'])?> · <?=e($order['office_name'])?></p></div>
                <div class="invoice-meta"><h1>Sales order</h1><b><?=e($order['order_number'])?></b><p><?=e($label)?></p></div>
            </div>
            <p>Quotation <?=e($order['quotation_number'])?> · Delivery <?=e($order['delivery_on'])?> · Submitted by <?=e($order['issuer'])?></p>
            <?php if ($status==='pending'): ?><p>Required approver <?=e(sales_order_approver_label($order))?> · Quotation valid through <?=e($order['valid_until'])?></p><?php endif; ?>
            <?php if ($order['confirmed_on']): ?><p>Confirmed on <?=e($order['confirmed_on'])?>.</p><?php endif; ?>
            <?php if ($order['dispatched_on']): ?><p>Dispatched on <?=e($order['dispatched_on'])?> · Vehicle or carrier <?=e($order['dispatch_vehicle'])?></p><?php endif; ?>
            <?php if ($order['cancel_reason']): ?><p>Cancellation reason <?=e($order['cancel_reason'])?></p><?php endif; ?>
            <div class="scroll"><table><thead><tr><th>PRODUCT</th><th>QUANTITY</th><th>UNIT PRICE</th><th>GST</th><th>TOTAL</th></tr></thead>
            <tbody><?php foreach ($items as $item): ?><tr>
                <td><?=e($item['sku'].' · '.$item['product_name'])?></td><td><?=e($item['quantity'].' '.$item['unit'])?></td>
                <td>₹<?=number_format((float)$item['unit_price'],2)?></td><td>₹<?=number_format((float)$item['tax_amount'],2)?></td>
                <td>₹<?=number_format((float)$item['total_amount'],2)?></td>
            </tr><?php endforeach; ?></tbody></table></div>
            <p>Subtotal ₹<?=number_format((float)$order['subtotal'],2)?> · GST ₹<?=number_format((float)$order['tax_amount'],2)?></p>
            <p><strong>Payable ₹<?=number_format((float)$order['net_payable'],2)?></strong></p>
        </article>
        <?php render_sales_delivery($order,$delivery,$create); ?>
        <?php if (($status==='pending' && can_confirm_sales_order($order)) || ($create && in_array($status,['confirmed','dispatched'],true))): ?>
        <div class="card formcard"><form method="post">
            <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
            <?php if ($status==='pending'): ?>
                <div><button class="btn" name="action" value="confirm">Confirm order</button></div>
            <?php elseif ($status==='confirmed' && !$quality['cleared']): ?>
                <?php if ($quality['cleared']): ?>
                    <p class="wide">All order lines passed outgoing inspection.</p>
                <?php elseif ($quality['rejected']): ?>
                    <label class="wide">Corrective action<textarea name="qc_correction" maxlength="500" required></textarea></label>
                    <button class="btn" name="action" value="request_qc">Request reinspection</button>
                <?php elseif (!$quality['requested']): ?>
                    <button class="btn" name="action" value="request_qc">Request outgoing inspection</button>
                <?php else: ?>
                    <p class="wide">Awaiting outgoing quality clearance (<?=e($quality['accepted'])?> of <?=count($items)?> lines accepted).</p>
                <?php endif; ?>
            <?php elseif ($status==='confirmed'): ?>
                <label>Dispatch date<input type="date" name="dispatch_on" min="<?=e($order['confirmed_on'])?>" max="<?=e(date('Y-m-d'))?>" value="<?=e(date('Y-m-d'))?>" required></label>
                <label>Vehicle or carrier reference<input name="dispatch_vehicle" maxlength="100" required></label>
                <div><button class="btn" name="action" value="dispatch">Record dispatch</button></div>
            <?php else: ?>
                <div><button class="btn" name="action" value="invoice">Post invoice</button></div>
            <?php endif; ?>
        </form></div><?php endif; ?>
        <?php if (in_array($status,['pending','confirmed'],true) && can_cancel_sales_order($order)): ?>
        <div class="card formcard"><form method="post">
            <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
            <label class="wide">Cancellation reason<textarea name="reason" maxlength="500" required></textarea></label>
            <div><button class="btn btn-light" name="action" value="cancel">Cancel order</button></div>
        </form></div><?php endif;
    }, ['sales-orders', 'Sales orders']);
}
