<?php
declare(strict_types=1);

function show_sales_gl_register(array $offices,int $office,array $mapping,array $exports): void
{
    layout('Sales GL exports',function () use ($offices,$office,$mapping,$exports) { ?>
        <div class="procurement-shortcuts">
            <a href="<?=e(url('receivables'))?>">Receivables</a>
            <a href="<?=e(url('supplier-gl-export'))?>">Supplier GL export</a>
        </div>
        <?php if (!$offices): ?><p class="notice">No active offices in your scope.</p><?php return; endif; ?>
        <div class="card formcard"><form method="get">
            <label>Office<select name="office_id"><?php foreach ($offices as $row): ?>
                <option value="<?=e($row['id'])?>" <?=(int)$row['id']===$office ? 'selected' : ''?>><?=e($row['name'].' · '.$row['code'])?></option>
            <?php endforeach; ?></select></label>
            <div><button class="btn">Select office</button></div>
        </form></div>
        <?php if (can_access('finance','approve')): ?>
        <div class="card formcard">
            <div class="section"><div><h3>GL account mapping</h3>
                <p>Enter JCI's approved accounts for the office. An export requires mappings for every account it uses.</p>
            </div></div>
            <form method="post">
                <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                <input type="hidden" name="office_id" value="<?=e($office)?>">
                <?php foreach (sales_gl_accounts() as $code=>$label): ?>
                    <label><?=e($label)?><input name="mapping[<?=e($code)?>]" maxlength="60" value="<?=e($mapping[$code] ?? '')?>"></label>
                <?php endforeach; ?>
                <div class="actions wide"><button class="btn" name="action" value="mapping">Save account mappings</button></div>
            </form>
        </div><?php endif; ?>
        <?php if (can_access('finance','create')): ?>
        <div class="card formcard">
            <div class="section"><div><h3>Create export</h3>
                <p>Choose dates authorized for posting in JCI's accounting system. Each transaction is included in one export.</p>
            </div></div>
            <form method="post">
                <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                <input type="hidden" name="office_id" value="<?=e($office)?>">
                <input type="hidden" name="request_key" value="<?=e(bin2hex(random_bytes(32)))?>">
                <label>Posting date from<input type="date" name="from_on" max="<?=e(date('Y-m-d'))?>" required></label>
                <label>Posting date through<input type="date" name="to_on" max="<?=e(date('Y-m-d'))?>" required></label>
                <div class="actions wide"><button class="btn" name="action" value="export">Create Sales GL export</button></div>
            </form>
        </div><?php endif; ?>
        <div class="card"><div class="section"><h3>Export history</h3></div>
            <div class="scroll"><table><thead><tr><th>Export</th><th>Period</th><th>Journals</th><th>Created</th></tr></thead>
            <tbody><?php foreach ($exports as $export): ?><tr>
                <td><a href="<?=e(url('sales-gl?id='.$export['id']))?>">#<?=e($export['id'])?></a></td>
                <td><?=e($export['from_on'].' to '.$export['to_on'])?></td><td><?=e($export['journal_count'])?></td>
                <td><?=e($export['created_at'])?></td>
            </tr><?php endforeach; ?>
            <?php if (!$exports): ?><tr><td colspan="4">No exports for this office.</td></tr><?php endif; ?>
            </tbody></table></div>
        </div>
    <?php });
}

function show_sales_gl_export(array $export,array $journals): void
{
    $id=(int)$export['id'];
    $matched=count(array_filter($journals,static fn(array $row)=>$row['outcome']==='matched'));
    layout('Sales GL export',function () use ($export,$journals,$id,$matched) { ?>
        <div class="procurement-shortcuts">
            <a class="btn" href="<?=e(url('sales-gl?id='.$id.'&download=csv'))?>">Download journal CSV</a>
        </div>
        <div class="card">
            <div class="section"><div><h3>Export #<?=e($id)?> · <?=e($export['office_name'])?></h3>
                <p><?=e($export['from_on'].' to '.$export['to_on'])?> · <?=e($matched)?> of <?=count($journals)?> journals reconciled</p>
            </div></div>
            <div class="scroll"><table><thead><tr>
                <th>Journal</th><th>Date</th><th>Transaction</th><th>Customer</th><th>Expected debit and credit (INR)</th><th>Posting result</th>
            </tr></thead><tbody><?php foreach ($journals as $journal): ?>
                <tr><td>#<?=e($journal['id'])?></td><td><?=e($journal['posted_on'])?></td>
                    <td><?=e(ucfirst(str_replace('_',' ',$journal['kind'])))?><small><?=e($journal['reference'])?></small></td>
                    <td><?=e($journal['customer_code'])?></td><td><?=e($journal['total'])?></td>
                    <td><?=e(match ($journal['outcome']) {
                        'matched'=>'Matched','rejected'=>'Rejected','amount_mismatch'=>'Amount mismatch',default=>'Awaiting posting result',
                    })?>
                    <?php if ($journal['gl_reference']): ?><small>GL reference <?=e($journal['gl_reference'])?></small><?php endif; ?>
                    <?php if ($journal['actual_debit']!==null && $journal['outcome']==='amount_mismatch'): ?>
                        <small>Debit <?=e($journal['actual_debit'])?> · Credit <?=e($journal['actual_credit'])?></small>
                    <?php endif; ?>
                    <?php if ($journal['message']): ?><small><?=e($journal['message'])?></small><?php endif; ?></td>
                </tr>
            <?php endforeach; ?></tbody></table></div>
        </div>
        <?php if ($matched<count($journals) && can_access('finance','edit')): ?>
        <div class="card formcard"><div class="section"><div><h3>Reconcile accounting results</h3>
            <p><a href="<?=e(url('sales-gl?id='.$id.'&download=result-template'))?>">Download result CSV template</a></p>
        </div></div>
            <form method="post" enctype="multipart/form-data">
                <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                <input type="hidden" name="id" value="<?=e($id)?>">
                <input type="hidden" name="request_key" value="<?=e(bin2hex(random_bytes(32)))?>">
                <label>Accounting import reference<input name="result_reference" required maxlength="200"></label>
                <label>Result CSV<input type="file" name="result_csv" accept=".csv,text/csv" required></label>
                <div class="actions wide"><button class="btn" name="action" value="result">Compare posting results</button></div>
            </form>
        </div><?php endif; ?>
    <?php }, ['sales-gl?office_id='.(int)$export['office_id'], 'Sales GL register']);
}
