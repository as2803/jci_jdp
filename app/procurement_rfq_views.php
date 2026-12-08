<?php
declare(strict_types=1);

function show_procurement_rfq(PDO $pdo, array $rfq): void
{
    $today=date('Y-m-d');
    $id=(int)$rfq['id'];
    $tender=(bool)$rfq['is_tender'];
    $sealed=rfq_bids_are_sealed($rfq);
    $canApprove=can_access('procurement','approve');
    $canAward=$canApprove && rfq_can_award($rfq);
    $canOpen=$canApprove && rfq_can_open_tender($rfq,$today);
    $canSend=rfq_accepts_responses($rfq,$today) && can_publish_procurement_rfq($tender);
    $canRecord=!$tender && $canSend;

    $query=$pdo->prepare("SELECT v.id,v.name,v.vendor_code,v.active,v.blacklisted,i.invitation_status,
                            m.status,m.attempts,m.next_attempt_at,m.sent_at,m.last_error
                          FROM rfq_vendors i JOIN vendors v ON v.id=i.vendor_id
                          LEFT JOIN procurement_emails m ON m.kind='rfq_invitation' AND m.source_id=i.rfq_id
                            AND m.vendor_id=i.vendor_id AND m.revision=0
                          WHERE i.rfq_id=? ORDER BY v.name");
    $query->execute([$id]);
    $vendors=$query->fetchAll();
    $items=[];
    if ($canRecord) {
        $query=$pdo->prepare('SELECT ri.id,ri.quantity,p.sku,p.name FROM requisition_items ri
                              JOIN products p ON p.id=ri.product_id WHERE ri.requisition_id=? ORDER BY ri.line_number');
        $query->execute([$rfq['requisition_id']]);
        $items=$query->fetchAll();
    }

    $quotes=$sealed ? [] : procurement_comparison($pdo,$id,$today);
    $lowestId=null;
    $selected=null;
    foreach ($quotes as $quote) {
        if ($lowestId===null && $quote['status']==='submitted' && $quote['ineligible_reason']===null) {
            $lowestId=$quote['id'];
        }
        if ($quote['status']==='selected') { $selected=$quote; }
    }
    $showPerformance=$tender && $quotes && can_access('vendors');
    $performance=[];
    if ($showPerformance) {
        $issue=new DateTimeImmutable($rfq['issue_date']);
        $from=$issue->sub(new DateInterval('P1Y'))->format('Y-m-d');
        $to=$issue->modify('-1 day')->format('Y-m-d');
        $observations=vendor_performance_metrics($pdo,array_column($quotes,'vendor_id'),$from,$to);
        $weights=vendor_performance_weights($pdo);
        foreach ($observations as $vendorId=>$metrics) {
            $performance[$vendorId]=vendor_performance_score($metrics,$weights)['overall'];
        }
    }
    $query=$pdo->prepare('SELECT id FROM purchase_orders WHERE requisition_id=?');
    $query->execute([$rfq['requisition_id']]);
    $poId=$query->fetchColumn();

    layout($tender ? 'Tender details' : 'RFQ comparison',function () use ($rfq,$id,$tender,$sealed,$vendors,$items,
        $quotes,$canOpen,$canSend,$canRecord,$canAward,$lowestId,$selected,$poId,$showPerformance,$performance) {
        ?><div class="procurement-shortcuts">
            <a href="<?=e(url('purchase-orders'))?>">Purchase orders</a>
            <button class="btn btn-light" type="button" onclick="window.print()">Print</button>
        </div>
        <div class="hero rfq-document">
            <small><?=e($rfq['rfq_number'])?> · <?=e($rfq['office_name'])?></small>
            <h2><?=e($rfq['requisition_title'])?></h2>
            <p>Response deadline <?=e(date('d M Y',strtotime($rfq['response_due_date'])))?> · <?=e(ucfirst($rfq['status']))?></p>
            <?php if ($rfq['opened_at']): ?><p>Bids opened by <?=e($rfq['opened_by_name'] ?? 'Procurement approver')?> on <?=e($rfq['opened_at'])?>.</p><?php endif; ?>
            <?php if ($rfq['terms']): ?><p><?=nl2br(e($rfq['terms']))?></p><?php endif; ?>
        </div>
        <?php if ($canSend): ?><form method="post" class="procurement-footer-form">
            <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
            <input type="hidden" name="action" value="send_rfq_invites">
            <input type="hidden" name="rfq_id" value="<?=$id?>">
            <label><input type="checkbox" name="resend_sent" value="1"> Include invitations already sent</label>
            <button class="btn">Queue supplier invitations</button>
        </form><?php endif; ?>
        <?php if ($sealed): ?><div class="card">
            <div class="section"><div><h3>Bids are sealed</h3><p>A Procurement approver other than the issuer can open the bids after the response deadline.</p></div></div>
            <?php if ($canOpen): ?><form method="post" class="procurement-footer-form">
                <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                <input type="hidden" name="rfq_id" value="<?=$id?>">
                <button class="btn" name="action" value="open_tender">Open bids</button>
            </form><?php endif; ?>
        </div><?php endif; ?>
        <div class="card rfq-document">
            <div class="section"><h3>Invited suppliers</h3></div>
            <div class="scroll"><table>
                <thead><tr><th>SUPPLIER</th><th>RESPONSE</th><th>INVITATION EMAIL</th><th>ELIGIBILITY</th><?php if ($canRecord): ?><th>ACTION</th><?php endif; ?></tr></thead>
                <tbody><?php foreach ($vendors as $vendor): ?>
                    <?php $eligible=$vendor['active'] && !$vendor['blacklisted']; ?>
                    <tr><td><b><?=e($vendor['name'])?></b><small><?=e($vendor['vendor_code'])?></small></td>
                        <td><?=e(ucfirst($vendor['invitation_status']))?></td>
                        <td><?php render_procurement_email_status($vendor); ?></td>
                        <td><?=e($eligible ? 'Eligible' : ($vendor['blacklisted'] ? 'Blacklisted' : 'Inactive'))?></td>
                        <?php if ($canRecord): ?><td><?php if ($eligible && $items && $vendor['invitation_status']==='invited'):
                            render_procurement_staff_quote($id,(int)$vendor['id'],$items);
                        else: ?>—<?php endif; ?></td><?php endif; ?>
                    </tr>
                <?php endforeach; ?></tbody>
            </table></div>
        </div>
        <?php if (!$sealed): ?><div class="card rfq-document">
            <div class="section"><div><h3>Comparative statement</h3>
                <p>Offers are ordered by total including GST.</p>
                <?php if ($showPerformance): ?><p>Vendor ratings use the 12 months before issue within your office scope.</p><?php endif; ?>
            </div></div>
            <div class="scroll"><table>
                <thead><tr><th>SUPPLIER / REFERENCE</th><th>SUBTOTAL</th><th>GST</th><th>TOTAL</th><th>VALID UNTIL</th>
                    <th>DELIVERY DAYS</th><th>PAYMENT TERMS</th>
                    <?php if (!$tender || $showPerformance): ?><th><?=$tender ? 'VENDOR RATING' : 'EVALUATION SCORE'?></th><?php endif; ?>
                    <th>STATUS</th><th>AWARD</th></tr></thead>
                <tbody><?php foreach ($quotes as $quote): ?><tr>
                    <td><?=e($quote['vendor_name'])?><small><?=e($quote['vendor_reference'])?></small></td>
                    <td>₹<?=number_format((float)$quote['subtotal'],2)?></td>
                    <td>₹<?=number_format((float)$quote['tax'],2)?></td>
                    <td><b>₹<?=number_format((float)$quote['total'],2)?></b></td>
                    <td><?=e($quote['valid_until'] ?? '—')?></td>
                    <td><?=e($quote['delivery_days'] ?? '—')?></td>
                    <td><?=e($quote['payment_terms'] ?? '—')?></td>
                    <?php if (!$tender || $showPerformance): ?>
                        <td><?=e(($tender ? ($performance[$quote['vendor_id']] ?? null) : $quote['evaluation_score']) ?? '—')?></td>
                    <?php endif; ?>
                    <td><?=e($quote['ineligible_reason'] ?? ($quote['id']===$lowestId ? 'Lowest eligible total' : ucfirst(str_replace('_',' ',$quote['status']))))?></td>
                    <td><?php if ($quote['status']==='submitted' && $quote['ineligible_reason']===null && $canAward): ?>
                        <form method="post" class="compact-form">
                            <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                            <input type="hidden" name="rfq_id" value="<?=$id?>">
                            <input type="hidden" name="quotation_id" value="<?=$quote['id']?>">
                            <?php if ($quote['id']!==$lowestId): ?><label>Award justification<input name="award_justification" maxlength="1000" required></label><?php endif; ?>
                            <button class="btn btn-light" name="action" value="award_quote">Select</button>
                        </form>
                    <?php else: ?>—<?php endif; ?></td>
                </tr><?php endforeach; ?>
                <?php if (!$quotes): ?><tr><td colspan="<?=(!$tender || $showPerformance) ? 10 : 9?>">No quotations received.</td></tr><?php endif; ?></tbody>
            </table></div>
            <?php if ($poId): ?><p class="notice"><a href="<?=e(url('purchase-order?id='.$poId))?>">Open purchase order</a></p>
            <?php elseif ($rfq['status']==='awarded' && $selected && ($selected['ineligible_reason']===null || (!$tender && $selected['ineligible_reason']==='Expired quotation')) && can_access('procurement','create')): ?>
                <form method="post" class="procurement-footer-form">
                    <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                    <input type="hidden" name="rfq_id" value="<?=$id?>">
                    <input type="hidden" name="quotation_id" value="<?=$selected['id']?>">
                    <button class="btn" name="action" value="create_po">Create draft purchase order</button>
                </form>
            <?php endif; ?>
        </div><?php endif;
    }, ['rfqs', 'RFQs and tenders']);
}

function render_procurement_staff_quote(int $rfqId, int $vendorId, array $items): void
{
    ?><details><summary>Record offer</summary><form method="post" class="compact-form">
        <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
        <input type="hidden" name="rfq_id" value="<?=$rfqId?>">
        <input type="hidden" name="vendor_id" value="<?=$vendorId?>">
        <label>Supplier quote reference<input name="vendor_reference" required maxlength="100"></label>
        <label>Quote date<input name="quote_date" type="date" max="<?=e(date('Y-m-d'))?>" value="<?=e(date('Y-m-d'))?>" required></label>
        <label>Valid until<input name="valid_until" type="date"></label>
        <label>Delivery days<input name="delivery_days" type="number" min="0" max="3650"></label>
        <label>Evaluation score<input name="evaluation_score" type="number" min="0" max="100" step="0.01"></label>
        <label>Payment terms<input name="payment_terms" maxlength="500"></label>
        <div class="scroll"><table><thead><tr><th>ITEM</th><th>QUANTITY</th><th>UNIT PRICE</th><th>GST %</th></tr></thead>
        <tbody><?php foreach ($items as $item): ?><tr>
            <td><?=e($item['sku'].' · '.$item['name'])?></td><td><?=e($item['quantity'])?></td>
            <td><input aria-label="Unit price for <?=e($item['sku'])?>" name="unit_price[<?=$item['id']?>]" type="number" min="0" step="0.01" required></td>
            <td><input aria-label="GST for <?=e($item['sku'])?>" name="gst_rate[<?=$item['id']?>]" type="number" min="0" max="<?=GST_RATE_MAX?>" step="0.01" value="0" required></td>
        </tr><?php endforeach; ?></tbody></table></div>
        <button class="btn" name="action" value="submit_quote">Save supplier quotation</button>
    </form></details><?php
}
