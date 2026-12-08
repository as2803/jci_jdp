<?php
declare(strict_types=1);

function render_procurement_rfq_form(array $eligible, array $vendors, array $draft): void
{
    $canPublish = can_publish_procurement_rfq(true);
    $canIssueStandard = can_publish_procurement_rfq(false);
    $open = ($draft['supplier_access'] ?? 'open')==='open';
    ?>
    <div class="card formcard">
        <div class="section"><div>
            <h3>Issue an RFQ or tender</h3>
            <p>Select an approved requisition, a quotation deadline and suppliers to invite.</p>
        </div></div>
        <?php if (!$canPublish): ?>
            <p class="notice">Your role has view-only access to RFQs and tenders.</p>
        <?php elseif (!$eligible): ?>
            <p class="notice">No approved requisition in your office scope is available for bidding. Existing RFQs and tenders appear under Issued requests.</p>
        <?php else: ?>
            <form method="post" class="user-form" id="issue-rfq-form">
                <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                <input type="hidden" name="action" value="create_rfq">
                <label>Request type
                    <select name="rfq_type">
                        <?php if ($canIssueStandard): ?><option value="rfq">Standard RFQ</option><?php endif; ?>
                        <option value="tender" <?=($draft['rfq_type'] ?? '')==='tender'?'selected':''?>>Sealed tender</option>
                    </select>
                </label>
                <label>Supplier participation
                    <select name="supplier_access">
                        <option value="open" <?=$open?'selected':''?>>Open to all suppliers</option>
                        <option value="invited" <?=$open?'':'selected'?>>Invited suppliers only</option>
                    </select>
                </label>
                <label>Approved requisition
                    <select name="requisition_id" required>
                        <option value="">Select a requisition</option>
                        <?php foreach ($eligible as $request):
                            $id = (int)$request['id'];
                            $number='JDP-'.date('dmy',strtotime($request['created_at'])).'-'.str_pad((string)$id,5,'0',STR_PAD_LEFT);
                            ?>
                            <option value="<?=$id?>" <?=$id===($draft['requisition_id'] ?? 0)?'selected':''?>>
                                <?=e($number.' · '.$request['title'].' · '.$request['office_name'])?> · ₹<?=number_format((float)$request['estimated_amount'],2)?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>Quotation due date
                    <input type="date" name="response_due_date" min="<?=e(date('Y-m-d'))?>"
                           value="<?=e($draft['response_due_date'] ?? '')?>" required>
                </label>
                <label class="wide">Terms and delivery requirements
                    <textarea name="terms" maxlength="5000" rows="3"><?=e($draft['terms'] ?? '')?></textarea>
                </label>
                <fieldset class="procurement-vendor-picks" aria-describedby="rfq-vendor-status">
                    <legend>Direct invitations to registered suppliers</legend>
                    <?php foreach ($vendors as $vendor): ?>
                        <label>
                            <input type="checkbox" name="vendor_ids[]" value="<?=(int)$vendor['id']?>"
                                <?=in_array((int)$vendor['id'],$draft['vendor_ids'] ?? [],true)?'checked':''?>>
                            <?=e($vendor['name'])?> <small><?=e($vendor['vendor_code'])?></small>
                        </label>
                    <?php endforeach; ?>
                </fieldset>
                <div class="wide">
                    <p id="rfq-vendor-status" class="notice" aria-live="polite">
                        <?=$open?'Registered suppliers are optional. Share the response link after issuing the request.':'Select 1 to 25 registered suppliers to invite.'?>
                    </p>
                </div>
                <div class="actions wide"><button class="btn" type="submit" <?=!$open && !$vendors?'disabled':''?>>Issue request</button></div>
            </form>
            <script>
            (() => {
                const form = document.getElementById('issue-rfq-form');
                const access = form.elements.supplier_access;
                const status = document.getElementById('rfq-vendor-status');
                const submit = form.querySelector('button[type="submit"]');
                const vendors = [...form.querySelectorAll('input[name="vendor_ids[]"]')];

                function updateInvitations() {
                    const open = access.value === 'open';
                    const count = vendors.filter((vendor) => vendor.checked).length;
                    submit.disabled = !open && !vendors.length;
                    status.classList.toggle('error', count > 25 || (!open && !vendors.length));
                    status.textContent = open
                        ? count + ' selected. Direct invitations are optional. Share the open response link after issuing.'
                        : (vendors.length ? count + ' selected. Choose 1 to 25 registered suppliers.' : 'There are no active registered suppliers. Choose Open to all suppliers.');
                }

                access.addEventListener('change', updateInvitations);
                vendors.forEach((vendor) => vendor.addEventListener('change', updateInvitations));
                form.addEventListener('submit', (event) => {
                    const count = vendors.filter((vendor) => vendor.checked).length;
                    if (count > 25 || (access.value !== 'open' && count === 0)) {
                        event.preventDefault();
                        status.classList.add('error');
                        status.textContent = count > 25 ? 'Select up to 25 registered suppliers.' : 'Select a registered supplier or choose Open to all suppliers.';
                        vendors[0]?.focus();
                    }
                });
                updateInvitations();
            })();
            </script>
        <?php endif; ?>
    </div>
    <?php
}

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

    layout($tender ? 'Tender details' : 'RFQ comparison',function () use ($pdo,$rfq,$id,$tender,$sealed,$vendors,$items,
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
        <?php if ($canSend && $rfq['is_open']): ?>
            <div class="card formcard">
                <div class="section"><div><h3>Open supplier response</h3>
                    <p>Any supplier with this link can submit a quotation before the deadline.</p>
                </div></div>
                <?php $shareUrl=public_rfq_url($id); $shareHost=parse_url($shareUrl,PHP_URL_HOST); ?>
                <label>Shareable link<input type="url" readonly value="<?=e($shareUrl)?>" onclick="this.select()"></label>
                <p><a href="<?=e($shareUrl)?>" target="_blank" rel="noopener noreferrer">Open supplier response page</a></p>
                <?php if (in_array($shareHost,['localhost','127.0.0.1','[::1]'],true) || !$shareHost): ?>
                    <p class="notice">This link works on the local server. Configure a supplier-accessible URL before sharing it externally.</p>
                <?php endif; ?>
            </div>
        <?php elseif ($canSend): ?>
            <form method="post" class="procurement-footer-form">
                <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                <input type="hidden" name="rfq_id" value="<?=$id?>">
                <button class="btn btn-light" name="action" value="open_supplier_access">Open to all suppliers</button>
            </form>
        <?php endif; ?>
        <?php if ($canSend && $vendors): ?><form method="post" class="procurement-footer-form">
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
        <?php if ($rfq['is_open'] && !$sealed) { render_public_rfq_responses($pdo,$rfq,$canAward); } ?>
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

function render_public_rfq_responses(PDO $pdo,array $rfq,bool $canReview): void
{
    $query=$pdo->prepare('SELECT id,supplier_name,contact_email,gstin,vendor_reference,quotation_id,received_at
        FROM rfq_public_responses WHERE rfq_id=? ORDER BY received_at DESC,id DESC');
    $query->execute([$rfq['id']]);
    $responses=$query->fetchAll();
    ?>
    <div class="card rfq-document">
        <div class="section"><div><h3>Open supplier responses</h3>
            <p>Link each response to a matching approved vendor before adding it to the comparative statement.</p>
        </div></div>
        <div class="scroll"><table>
            <thead><tr><th>SUPPLIER</th><th>REFERENCE</th><th>RECEIVED</th><th>REVIEW</th></tr></thead>
            <tbody>
                <?php foreach ($responses as $response): ?>
                    <tr>
                        <td><b><?=e($response['supplier_name'])?></b><small><?=e($response['contact_email'])?></small>
                            <?php if ($response['gstin']): ?><small>GSTIN <?=e($response['gstin'])?></small><?php endif; ?>
                        </td>
                        <td><?=e($response['vendor_reference'])?></td>
                        <td><?=e($response['received_at'])?></td>
                        <td><?php if ($response['quotation_id']): ?>Added to comparison
                            <?php elseif (!$canReview): ?>Awaiting Procurement review
                            <?php else: $matches=match_public_rfq_vendors($pdo,$response); ?>
                                <?php if ($matches): ?>
                                    <form method="post" class="compact-form">
                                        <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                                        <input type="hidden" name="rfq_id" value="<?=(int)$rfq['id']?>">
                                        <input type="hidden" name="response_id" value="<?=(int)$response['id']?>">
                                        <label>Matching approved supplier<select name="vendor_id" required>
                                            <option value="">Select vendor</option>
                                            <?php foreach ($matches as $match): ?>
                                                <option value="<?=(int)$match['id']?>"><?=e($match['vendor_code'].' · '.$match['name'])?></option>
                                            <?php endforeach; ?>
                                        </select></label>
                                        <button class="btn" name="action" value="review_public_response">Add to comparison</button>
                                    </form>
                                <?php else: ?>
                                    No matching approved vendor.
                                    <?php if (can_access('vendors')): ?><a href="<?=e(url('vendors'))?>">Open Vendor Master</a><?php endif; ?>
                                <?php endif; ?>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$responses): ?><tr><td colspan="4">No open supplier responses received.</td></tr><?php endif; ?>
            </tbody>
        </table></div>
    </div>
    <?php
}
