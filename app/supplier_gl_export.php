<?php
declare(strict_types=1);
require_once __DIR__.'/supplier_gl_results.php';

function supplier_gl_account_labels(): array
{
    return [
        'PURCHASE_CLEARING'=>'Purchase clearing',
        'PURCHASE_TAX_CLEARING'=>'Purchase tax clearing',
        'SUPPLIER_PAYABLE'=>'Supplier payable',
        'PAYMENT_CLEARING'=>'Payment clearing',
    ];
}

function supplier_gl_office(PDO $pdo,int $id,bool $lock=false): array
{
    $args=[$id];
    $scope=workflow_scope_filter('o.id','o.region_id',$args);
    $query=$pdo->prepare('SELECT o.id,o.code,o.name FROM offices o WHERE o.id=? AND o.is_active=1'.$scope.($lock ? ' FOR UPDATE' : ''));
    $query->execute($args);
    $office=$query->fetch();
    if (!$office) { throw new DomainException('Choose an active office in your scope.'); }
    return $office;
}

function supplier_gl_mappings(PDO $pdo,int $office): array
{
    $query=$pdo->prepare('SELECT local_account,gl_account FROM supplier_gl_account_map WHERE office_id=?');
    $query->execute([$office]);
    return $query->fetchAll(PDO::FETCH_KEY_PAIR);
}

function save_supplier_gl_mappings(PDO $pdo,int $office,array $input): void
{
    supplier_gl_office($pdo,$office,true);
    $codes=[];
    foreach (supplier_gl_account_labels() as $code=>$label) {
        $value=is_string($input[$code] ?? null) ? trim($input[$code]) : '';
        if (!preg_match('~\A[A-Za-z0-9][A-Za-z0-9 ._/-]{0,59}\z~',$value)) {
            throw new DomainException('Enter a valid GL account code for '.$label.'.');
        }
        $codes[$code]=$value;
    }

    $before=supplier_gl_mappings($pdo,$office);
    $upsert=$pdo->prepare('INSERT INTO supplier_gl_account_map(office_id,local_account,gl_account,updated_by) VALUES(?,?,?,?)
        ON DUPLICATE KEY UPDATE gl_account=VALUES(gl_account),updated_by=VALUES(updated_by),updated_at=NOW(6)');
    $changes=[];
    foreach ($codes as $code=>$value) {
        $old=$before[$code] ?? null;
        if ($value===$old) { continue; }
        $upsert->execute([$office,$code,$value,(int)user()['id']]);
        $changes[$code]=['from'=>$old,'to'=>$value];
    }
    if ($changes) { audit($pdo,'update','supplier_gl_mapping',$office,['changes'=>$changes]); }
}

function supplier_gl_unexported(PDO $pdo,int $office,string $cutoff,bool $countOnly=false): array
{
    $columns=$countOnly ? 'COUNT(DISTINCT j.id) journals,COUNT(l.id) line_count' :
        'j.id journal_id,l.id journal_line_id,j.entry_type,j.posted_at,s.vendor_code,v.invoice_number,
         payment.external_reference,l.account_code,l.debit,l.credit';
    $query=$pdo->prepare('SELECT '.$columns.' FROM supplier_journals j
        JOIN supplier_payables p ON p.id=j.payable_id
        JOIN supplier_invoices i ON i.id=p.supplier_invoice_id
        JOIN supplier_invoice_versions v ON v.id=p.invoice_version_id
        JOIN vendors s ON s.id=i.vendor_id
        LEFT JOIN supplier_payments payment ON payment.id=j.payment_id
        LEFT JOIN supplier_journal_lines l ON l.journal_id=j.id
        WHERE i.office_id=? AND j.posted_at<DATE_ADD(CAST(? AS DATE),INTERVAL 1 DAY)
          AND NOT EXISTS (SELECT 1 FROM supplier_gl_export_lines x WHERE x.journal_id=j.id)'
        .($countOnly ? '' : ' ORDER BY j.posted_at,j.id,l.id'));
    $query->execute([$office,$cutoff]);
    return $countOnly ? $query->fetch() : $query->fetchAll();
}

function create_supplier_gl_export(PDO $pdo,int $office,string $cutoff,string $key): int
{
    $location=supplier_gl_office($pdo,$office,true);
    if (str_contains($cutoff,"\0") || !valid_iso_date($cutoff) || $cutoff>date('Y-m-d')
        || !preg_match('/\A[a-f0-9]{64}\z/',$key)) {
        throw new DomainException('Enter a valid export cutoff on or before today.');
    }
    $actor=(int)user()['id'];
    $query=$pdo->prepare('SELECT id,office_id,cutoff_on,created_by FROM supplier_gl_exports WHERE request_key=?');
    $query->execute([$key]);
    if ($previous=$query->fetch()) {
        if ((int)$previous['office_id']!==$office || (int)$previous['created_by']!==$actor || $previous['cutoff_on']!==$cutoff) {
            throw new DomainException('This export form has already been used.');
        }
        return (int)$previous['id'];
    }

    $rows=supplier_gl_unexported($pdo,$office,$cutoff);
    if (!$rows) { throw new DomainException('There are no unexported supplier journals through this cutoff.'); }
    $mapping=supplier_gl_mappings($pdo,$office);
    $balances=[];
    foreach ($rows as $row) {
        if (!$row['journal_line_id']) { throw new DomainException('Journal #'.$row['journal_id'].' has no posting lines.'); }
        $code=$row['account_code'];
        if (!isset($mapping[$code])) {
            throw new DomainException('Enter the GL mapping for '.(supplier_gl_account_labels()[$code] ?? $code).' before exporting.');
        }
        $journal=(int)$row['journal_id'];
        $balances[$journal] ??= [0,0];
        $balances[$journal][0]+=supplier_invoice_minor($row['debit'],2,'journal debit');
        $balances[$journal][1]+=supplier_invoice_minor($row['credit'],2,'journal credit');
    }
    foreach ($balances as $journal=>[$debit,$credit]) {
        if ($debit<=0 || $debit!==$credit) { throw new DomainException('Journal #'.$journal.' is unbalanced and cannot be exported.'); }
    }

    $pdo->prepare('INSERT INTO supplier_gl_exports(office_id,office_code,cutoff_on,journal_count,line_count,created_by,request_key)
        VALUES(?,?,?,?,?,?,?)')->execute([$office,$location['code'],$cutoff,count($balances),count($rows),$actor,$key]);
    $id=(int)$pdo->lastInsertId();
    $insert=$pdo->prepare('INSERT INTO supplier_gl_export_lines
        (export_id,journal_id,journal_line_id,entry_type,posted_at,vendor_code,invoice_number,payment_reference,local_account,gl_account,debit,credit)
        VALUES(?,?,?,?,?,?,?,?,?,?,?,?)');
    foreach ($rows as $row) {
        $insert->execute([$id,$row['journal_id'],$row['journal_line_id'],$row['entry_type'],$row['posted_at'],$row['vendor_code'],
            $row['invoice_number'],$row['external_reference'],$row['account_code'],$mapping[$row['account_code']],$row['debit'],$row['credit']]);
    }
    audit($pdo,'export','supplier_gl_export',$id,['office_id'=>$office,'cutoff'=>$cutoff,'journals'=>count($balances),'mapping'=>$mapping]);
    return $id;
}

function supplier_gl_export_record(PDO $pdo,int $id): ?array
{
    $args=[$id];
    $scope=workflow_scope_filter('x.office_id','o.region_id',$args);
    $query=$pdo->prepare('SELECT x.*,o.name office_name,u.name creator FROM supplier_gl_exports x
        JOIN offices o ON o.id=x.office_id JOIN users u ON u.id=x.created_by WHERE x.id=?'.$scope);
    $query->execute($args);
    return $query->fetch() ?: null;
}

function supplier_gl_export_rows(PDO $pdo,int $id): array
{
    $query=$pdo->prepare('SELECT journal_id,journal_line_id,entry_type,posted_at,vendor_code,invoice_number,payment_reference,
        local_account,gl_account,debit,credit FROM supplier_gl_export_lines WHERE export_id=? ORDER BY posted_at,journal_id,journal_line_id');
    $query->execute([$id]);
    return $query->fetchAll();
}

function download_supplier_gl_export(array $export,array $rows): never
{
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="supplier-gl-export-'.(int)$export['id'].'.csv"');
    header('Cache-Control: private, no-store');
    $output=fopen('php://output','wb');
    fputcsv($output,['export_id','office_code','journal_id','journal_line_id','entry_type','posted_at','supplier_code',
        'invoice_number','payment_reference','local_account','gl_account','debit_inr','credit_inr'],',','"','');
    foreach ($rows as $row) {
        $referenceFields=[$export['office_code'],$row['vendor_code'],$row['invoice_number'],$row['payment_reference'] ?? ''];
        [$office,$vendor,$invoice,$payment]=array_map(
            static fn($value)=>preg_match('/\A[\x00-\x20]*[=+\-@]/',$value) ? "'".$value : $value,$referenceFields
        );
        fputcsv($output,[$export['id'],$office,$row['journal_id'],$row['journal_line_id'],$row['entry_type'],$row['posted_at'],
            $vendor,$invoice,$payment,$row['local_account'],$row['gl_account'],$row['debit'],$row['credit']],',','"','');
    }
    fclose($output);
    exit;
}

function supplier_gl_page(PDO $pdo,string $method): never
{
    require_access('finance','view');
    $id=filter_var($_GET['id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 0;
    $office=filter_var($_GET['office_id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 0;
    $today=date('Y-m-d');
    $cutoff=$_GET['cutoff'] ?? $today;
    if (!is_string($cutoff) || str_contains($cutoff,"\0") || !valid_iso_date($cutoff) || $cutoff>$today) { $cutoff=$today; }

    if ($method==='POST') {
        verify_csrf();
        $action=$_POST['action'] ?? null;
        $office=filter_var($_POST['office_id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 0;
        if ($action==='record_result') {
            require_access('finance','edit');
            $id=filter_var($_POST['id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 0;
            $reference=is_string($_POST['result_reference'] ?? null) ? $_POST['result_reference'] : '';
            $key=is_string($_POST['request_key'] ?? null) ? $_POST['request_key'] : '';
            try {
                $rows=read_supplier_gl_result_upload($_FILES['result_csv'] ?? []);
                $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
                $pdo->beginTransaction();
                record_supplier_gl_result($pdo,$id,$reference,$key,$rows);
                $pdo->commit();
                flash('GL import results compared and recorded.');
            } catch (Throwable $error) {
                if ($pdo->inTransaction()) { $pdo->rollBack(); }
                if ($error instanceof DomainException) {
                    flash($error->getMessage(),'error');
                } else {
                    error_log($error->getMessage());
                    flash('The GL import results could not be saved.','error');
                }
            }
            go('supplier-gl-export'.($id ? '?id='.$id : ''));
        }
        if (!in_array($action,['save_map','export'],true)) { http_response_code(405); exit; }
        require_access('finance',$action==='save_map' ? 'approve' : 'create');
        try {
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            $pdo->beginTransaction();
            if ($action==='save_map') {
                save_supplier_gl_mappings($pdo,$office,is_array($_POST['mapping'] ?? null) ? $_POST['mapping'] : []);
            } else {
                $cutoff=is_string($_POST['cutoff'] ?? null) ? $_POST['cutoff'] : '';
                $key=is_string($_POST['request_key'] ?? null) ? $_POST['request_key'] : '';
                $id=create_supplier_gl_export($pdo,$office,$cutoff,$key);
            }
            $pdo->commit();
            flash($action==='save_map' ? 'Office GL mappings saved.' : 'Supplier journal export created.');
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            if ($error instanceof DomainException) {
                flash($error->getMessage(),'error');
            } else {
                error_log($error->getMessage());
                flash('The supplier GL action could not be saved.','error');
            }
        }
        go('supplier-gl-export?'.http_build_query($id ? ['id'=>$id] : ['office_id'=>$office,'cutoff'=>$cutoff]));
    }

    if ($id) {
        $export=supplier_gl_export_record($pdo,$id);
        if (!$export) { http_response_code(404); exit('Supplier GL export not found in your scope.'); }
        $rows=supplier_gl_export_rows($pdo,$id);
        if (($_GET['download'] ?? null)==='csv') { download_supplier_gl_export($export,$rows); }
        $journals=supplier_gl_result_journals($pdo,$id);
        if (($_GET['download'] ?? null)==='result-template') { download_supplier_gl_result_template($id,$journals); }
        $query=$pdo->prepare("SELECT a.id,a.result_reference,a.recorded_at,u.name creator,
                SUM(l.outcome='matched') matched,SUM(l.outcome='amount_mismatch') differences,SUM(l.outcome='rejected') rejected
            FROM supplier_gl_results a JOIN users u ON u.id=a.recorded_by JOIN supplier_gl_result_lines l ON l.result_id=a.id
            WHERE a.export_id=? GROUP BY a.id,a.result_reference,a.recorded_at,u.name ORDER BY a.id DESC LIMIT 100");
        $query->execute([$id]);
        $history=$query->fetchAll();
        layout('Supplier GL export',function () use ($export,$rows,$id,$journals,$history) { ?>
            <div class="procurement-shortcuts">
                <a class="btn" href="<?=e(url('supplier-gl-export?id='.$id.'&download=csv'))?>">Download export CSV</a>
            </div>
            <div class="card"><div class="section"><div><h3>Export #<?=$id?> / <?=e($export['office_name'])?></h3>
                <p>Through <?=e($export['cutoff_on'])?> · Created <?=e($export['created_at'])?> by <?=e($export['creator'])?></p>
                <p><?=e($export['journal_count'])?> journals · <?=e($export['line_count'])?> posting lines</p>
            </div></div>
                <div class="scroll"><table>
                    <thead><tr><th>Journal</th><th>Invoice</th><th>Posting type</th><th>Local account</th><th>GL account</th><th>Debit (INR)</th><th>Credit (INR)</th></tr></thead>
                    <tbody>
                    <?php foreach (array_slice($rows,0,200) as $row): ?>
                        <tr><td>#<?=(int)$row['journal_id']?></td><td><?=e($row['invoice_number'])?></td>
                            <td><?=e(ucfirst(str_replace('_',' ',$row['entry_type'])))?></td>
                            <td><?=e($row['local_account'])?></td><td><?=e($row['gl_account'])?></td>
                            <td><?=e($row['debit'])?></td><td><?=e($row['credit'])?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table></div>
                <?php if (count($rows)>200): ?><p>Showing the first 200 lines. The CSV contains the full export.</p><?php endif; ?>
            </div>
            <?php show_supplier_gl_result_section($export,$journals,$history); ?>
        <?php }, ['supplier-gl-export?office_id='.(int)$export['office_id'], 'Supplier GL register']);
        exit;
    }

    $args=[];
    $scope=workflow_scope_filter('o.id','o.region_id',$args);
    $query=$pdo->prepare('SELECT o.id,o.name,o.code FROM offices o WHERE o.is_active=1'.$scope.' ORDER BY o.name');
    $query->execute($args);
    $offices=array_column($query->fetchAll(),null,'id');
    $selected=$offices[$office] ?? null;
    $mapping=$selected ? supplier_gl_mappings($pdo,$office) : [];
    $pending=$selected ? supplier_gl_unexported($pdo,$office,$cutoff,true) : null;

    $args=[];
    $scope=workflow_scope_filter('x.office_id','o.region_id',$args);
    if ($selected) { $scope.=' AND x.office_id=?'; $args[]=$office; }
    $query=$pdo->prepare('SELECT x.*,o.name office_name,u.name creator FROM supplier_gl_exports x
        JOIN offices o ON o.id=x.office_id JOIN users u ON u.id=x.created_by WHERE 1=1'.$scope.' ORDER BY x.id DESC LIMIT 100');
    $query->execute($args);
    $exports=$query->fetchAll();

    layout('Supplier GL mapping and export',function () use ($offices,$selected,$office,$mapping,$pending,$exports,$cutoff,$today) { ?>
        <div class="procurement-shortcuts"><a href="<?=e(url('supplier-payables'))?>">Supplier payables</a></div>
        <div class="card formcard"><div class="section"><div><h3>Office and journal cutoff</h3>
            <p>Review local supplier postings through the selected date before exporting them for the GL.</p></div></div>
            <form method="get" class="compact-form">
                <label>Office<select name="office_id" required>
                    <option value="">Select office</option>
                    <?php foreach ($offices as $item): ?>
                        <option value="<?=(int)$item['id']?>" <?=$office===(int)$item['id']?'selected':''?>><?=e($item['code'].' '.$item['name'])?></option>
                    <?php endforeach; ?>
                </select></label>
                <label>Cutoff date<input type="date" name="cutoff" value="<?=e($cutoff)?>" max="<?=e($today)?>" required></label>
                <button class="btn">View office</button>
            </form>
        </div>
        <?php if ($selected): ?>
            <div class="card formcard"><div class="section"><div><h3>GL account mapping</h3>
                <p><?=e($selected['name'])?> · Enter the approved chart-of-accounts codes for this office.</p></div></div>
                <form method="post" class="compact-form">
                    <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                    <input type="hidden" name="office_id" value="<?=$office?>">
                    <?php foreach (supplier_gl_account_labels() as $code=>$label): ?>
                        <label><?=e($label)?><input name="mapping[<?=e($code)?>]" maxlength="60" value="<?=e($mapping[$code] ?? '')?>"
                            <?=can_access('finance','approve') ? 'required' : 'readonly'?>></label>
                    <?php endforeach; ?>
                    <?php if (can_access('finance','approve')): ?><button class="btn" name="action" value="save_map">Save mappings</button><?php endif; ?>
                </form>
            </div>
            <div class="card formcard"><div class="section"><div><h3>Unexported supplier journals</h3>
                <p><?=e($pending['journals'])?> journals · <?=e($pending['line_count'])?> posting lines through <?=e($cutoff)?></p>
                <?php if (count($mapping)!==count(supplier_gl_account_labels())): ?><p>Enter the office GL mappings before creating an export.</p><?php endif; ?>
            </div></div>
                <?php if ((int)$pending['journals']>0 && count($mapping)===count(supplier_gl_account_labels()) && can_access('finance','create')): ?>
                    <form method="post" class="compact-form">
                        <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                        <input type="hidden" name="office_id" value="<?=$office?>">
                        <input type="hidden" name="cutoff" value="<?=e($cutoff)?>">
                        <input type="hidden" name="request_key" value="<?=e(bin2hex(random_bytes(32)))?>">
                        <button class="btn" name="action" value="export">Create GL export</button>
                    </form>
                <?php endif; ?>
            </div>
        <?php endif; ?>
        <div class="card"><div class="section"><h3>Export history</h3></div>
            <div class="scroll"><table>
                <thead><tr><th>Export</th><th>Office</th><th>Cutoff</th><th>Journals</th><th>Posting lines</th><th>Created</th></tr></thead>
                <tbody>
                <?php foreach ($exports as $export): ?>
                    <tr><td><a href="<?=e(url('supplier-gl-export?id='.$export['id']))?>">#<?=(int)$export['id']?></a></td>
                        <td><?=e($export['office_name'])?></td><td><?=e($export['cutoff_on'])?></td><td><?=e($export['journal_count'])?></td>
                        <td><?=e($export['line_count'])?></td><td><?=e($export['created_at'].' / '.$export['creator'])?></td></tr>
                <?php endforeach; ?>
                <?php if (!$exports): ?><tr><td colspan="6">No supplier journal exports in this view.</td></tr><?php endif; ?>
                </tbody>
            </table></div>
        </div>
    <?php });
    exit;
}
