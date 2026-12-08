<?php
declare(strict_types=1);

function inventory_age_links(): void
{
    ?><div class="procurement-shortcuts">
        <a href="<?=e(url('inventory-aging'))?>">Batch aging</a>
        <a href="<?=e(url('inventory-putaway'))?>">Stock put-away</a>
    </div><?php
}

function show_inventory_age_list(array $batches,array $requests): void
{
    layout('Inventory receipt date recovery',function () use ($batches,$requests) {
        inventory_age_links(); ?>
        <div class="card">
            <div class="section"><div><h3>Undated stock</h3>
                <p>Use receipt records to identify dated portions of stock on hand. Each portion stays in its current location.</p>
            </div></div>
            <div class="scroll"><table>
                <thead><tr><th>Office</th><th>Product</th><th>Batch</th><th>On hand</th></tr></thead>
                <tbody><?php foreach ($batches as $batch): ?><tr>
                    <td><?=e($batch['office_name'])?></td><td><?=e($batch['sku'].' '.$batch['product_name'])?></td>
                    <td><a href="<?=e(url('inventory-age-recovery?batch_id='.$batch['id']))?>"><?=e($batch['batch_number'])?></a></td>
                    <td><?=e($batch['quantity_on_hand'].' '.$batch['unit'])?></td>
                </tr><?php endforeach; ?>
                <?php if (!$batches): ?><tr><td colspan="4">No undated stock on hand in your office scope.</td></tr><?php endif; ?>
                </tbody>
            </table></div>
        </div>
        <div class="card">
            <div class="section"><h3>Recovery requests</h3></div>
            <div class="scroll"><table>
                <thead><tr><th>Request</th><th>Office</th><th>Product and batch</th><th>Quantity</th><th>Status</th></tr></thead>
                <tbody><?php foreach ($requests as $request): ?><tr>
                    <td><a href="<?=e(url('inventory-age-recovery?id='.$request['id']))?>">#<?=e($request['id'])?></a></td>
                    <td><?=e($request['office_name'])?></td><td><?=e($request['sku'].' / '.$request['batch_number'])?></td>
                    <td><?=e($request['allocated'].' '.$request['unit'])?></td><td><?=e(ucfirst($request['status']))?></td>
                </tr><?php endforeach; ?>
                <?php if (!$requests): ?><tr><td colspan="5">No recovery requests in your office scope.</td></tr><?php endif; ?>
                </tbody>
            </table></div>
        </div>
    <?php });
}

function inventory_age_form_row(array $bins,int $unassigned): void
{
    ?><tr>
        <td><label>Current location<select data-field="bin_id" name="lines[0][bin_id]" required>
            <?php if ($unassigned>0): ?>
                <option value="0">Unassigned · <?=e(inventory_age_decimal($unassigned))?></option>
            <?php endif; ?>
            <?php foreach ($bins as $bin): ?>
                <option value="<?=e($bin['bin_id'])?>"><?=e($bin['warehouse_code'].' / '.$bin['code'].' · '.$bin['quantity_on_hand'])?></option>
            <?php endforeach; ?>
        </select></label></td>
        <td><label>Quantity<input data-field="quantity" name="lines[0][quantity]" type="number" min="0.001" step="0.001" required></label></td>
        <td><label>Receipt date<input data-field="received_on" name="lines[0][received_on]" type="date" max="<?=e(date('Y-m-d'))?>" required></label></td>
        <td><label>Source document reference<input data-field="reference" name="lines[0][reference]" maxlength="200" required></label></td>
        <td><button class="btn btn-light" type="button" data-remove-age-line hidden>Remove</button></td>
    </tr><?php
}

function show_inventory_age_form(array $batch,array $bins): void
{
    $unassigned=inventory_age_milli($batch['quantity_on_hand'])-array_sum(array_map(
        'inventory_age_milli',array_column($bins,'quantity_on_hand')));
    layout('Recover batch receipt dates',function () use ($batch,$bins,$unassigned) {
        inventory_age_links(); ?>
        <div class="card">
            <div class="section"><div>
                <h3><?=e($batch['sku'].' '.$batch['product_name'])?></h3>
                <p><?=e($batch['office_name'].' · '.$batch['batch_number'].' · '.$batch['quantity_on_hand'].' '.$batch['unit'])?> on hand</p>
            </div></div>
            <?php if ($batch['received_on']!==null || (float)$batch['quantity_on_hand']<=0): ?>
                <p>This batch has a receipt date or no stock available for recovery.</p>
            <?php elseif (can_access('inventory','edit')): ?>
                <p>Enter only quantities supported by a receipt or stock record. An inventory approver reviews the request before dates are applied.</p>
                <form method="post" action="<?=e(url('inventory-age-recovery'))?>" id="inventory-age-form">
                    <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                    <input type="hidden" name="action" value="submit">
                    <input type="hidden" name="batch_id" value="<?=e($batch['id'])?>">
                    <input type="hidden" name="request_key" value="<?=e(bin2hex(random_bytes(32)))?>">
                    <div class="scroll"><table aria-label="Documented receipt lines">
                        <tbody id="inventory-age-lines"><?php inventory_age_form_row($bins,$unassigned); ?></tbody>
                    </table></div>
                    <div class="actions">
                        <button class="btn btn-light" type="button" id="inventory-age-add" hidden>Add receipt line</button>
                        <button class="btn">Submit for review</button>
                    </div>
                </form>
                <template id="inventory-age-line"><?php inventory_age_form_row($bins,$unassigned); ?></template>
                <script>
                    (() => {
                        const rows = document.querySelector('#inventory-age-lines');
                        const template = document.querySelector('#inventory-age-line');
                        const add = document.querySelector('#inventory-age-add');
                        const refresh = () => {
                            for (const [index, row] of Array.from(rows.rows).entries()) {
                                for (const input of row.querySelectorAll('[data-field]')) {
                                    input.name = 'lines[' + index + '][' + input.dataset.field + ']';
                                }
                                row.querySelector('[data-remove-age-line]').hidden = rows.rows.length === 1;
                            }
                            add.disabled = rows.rows.length >= 20;
                        };
                        add.hidden = false;
                        add.addEventListener('click', () => {
                            rows.append(template.content.cloneNode(true));
                            refresh();
                        });
                        rows.addEventListener('click', (event) => {
                            const remove = event.target.closest('[data-remove-age-line]');
                            if (remove && rows.rows.length > 1) {
                                remove.closest('tr').remove();
                                refresh();
                            }
                        });
                    })();
                </script>
            <?php endif; ?>
        </div>
    <?php }, ['inventory-age-recovery', 'Receipt date recovery']);
}

function show_inventory_age_review(array $request,array $lines): void
{
    layout('Review inventory receipt dates',function () use ($request,$lines) {
        inventory_age_links();
        $canReview=$request['status']==='pending' && can_access('inventory','approve')
            && (int)$request['requested_by']!==(int)user()['id'];
        ?>
        <div class="card">
            <div class="section"><div><h3>Recovery request #<?=e($request['id'])?></h3>
                <p><?=e($request['office_name'].' · '.$request['sku'].' · '.$request['batch_number'])?></p>
                <p><?=e(ucfirst($request['status']))?> · Submitted by <?=e($request['maker_name'])?> on <?=e($request['created_at'])?></p>
                <?php if ($request['reviewed_at']): ?>
                    <p>Reviewed by <?=e($request['reviewer_name'])?> on <?=e($request['reviewed_at'])?> · <?=e($request['review_comment'])?></p>
                <?php endif; ?>
            </div></div>
            <div class="scroll"><table>
                <thead><tr><th>Location</th><th>Quantity</th><th>Receipt date</th><th>Source document</th><th>Dated batch</th></tr></thead>
                <tbody><?php foreach ($lines as $line): ?><tr>
                    <td><?=e($line['bin_id'] ? $line['warehouse_code'].' / '.$line['bin_code'] : 'Unassigned')?></td>
                    <td><?=e($line['quantity'].' '.$request['unit'])?></td>
                    <td><?=e($line['received_on'])?></td><td><?=e($line['source_reference'])?></td>
                    <td><?php if ($line['dated_batch_id']): ?>
                        <a href="<?=e(url('inventory-putaway?batch_id='.$line['dated_batch_id']))?>"><?=e($line['dated_batch_number'])?></a>
                    <?php else: ?>&mdash;<?php endif; ?></td>
                </tr><?php endforeach; ?></tbody>
            </table></div>
            <?php if ($canReview): ?>
                <form method="post" class="compact-form" action="<?=e(url('inventory-age-recovery'))?>">
                    <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                    <input type="hidden" name="id" value="<?=e($request['id'])?>">
                    <label>Review comment<textarea name="comment" rows="2" required maxlength="500"></textarea></label>
                    <button class="btn" name="action" value="approve">Approve dates</button>
                    <button class="btn btn-light" name="action" value="reject">Reject request</button>
                </form>
            <?php endif; ?>
        </div>
    <?php }, ['inventory-age-recovery', 'Receipt date recovery']);
}
