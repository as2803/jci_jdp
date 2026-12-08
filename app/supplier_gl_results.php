<?php
declare(strict_types=1);

function supplier_gl_result_journals(PDO $pdo,int $export): array
{
    $totals=$pdo->prepare('SELECT journal_id,entry_type,SUM(debit) expected_debit,SUM(credit) expected_credit
        FROM supplier_gl_export_lines WHERE export_id=? GROUP BY journal_id,entry_type ORDER BY journal_id');
    $totals->execute([$export]);
    $journals=array_column($totals->fetchAll(),null,'journal_id');

    $query=$pdo->prepare('SELECT d.*,a.result_reference,a.recorded_at FROM supplier_gl_result_lines d
        JOIN supplier_gl_results a ON a.id=d.result_id
        JOIN (
            SELECT l.journal_id,MAX(l.result_id) result_id FROM supplier_gl_result_lines l
            JOIN supplier_gl_results head ON head.id=l.result_id WHERE head.export_id=? GROUP BY l.journal_id
        ) latest ON latest.journal_id=d.journal_id AND latest.result_id=d.result_id');
    $query->execute([$export]);
    foreach ($query as $row) {
        if (isset($journals[$row['journal_id']])) { $journals[$row['journal_id']]+=$row; }
    }
    return $journals;
}

function parse_supplier_gl_result_csv($stream): array
{
    $header=fgetcsv($stream,0,',','"','');
    if (!$header) { throw new DomainException('The GL result CSV is empty.'); }
    $header[0]=preg_replace('/^\xEF\xBB\xBF/','',(string)$header[0]);
    if (array_map(static fn($cell)=>strtolower(trim((string)$cell)),$header)
        !==['journal_id','result','gl_reference','debit_inr','credit_inr','message']) {
        throw new DomainException('Use the column headings from the GL result template.');
    }

    $rows=[];
    $number=1;
    while (($row=fgetcsv($stream,0,',','"',''))!==false) {
        $number++;
        if ($row===[null]) { continue; }
        if (count($row)!==6) { throw new DomainException('CSV row '.$number.' must have six fields.'); }
        [$rawId,$result,$reference,$debit,$credit,$message]=array_map(static fn($cell)=>trim((string)$cell),$row);
        $id=filter_var($rawId,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $result=strtolower($result);
        if (!$id || isset($rows[$id]) || !in_array($result,['posted','rejected'],true)
            || mb_strlen($reference)>120 || mb_strlen($message)>500 || !mb_check_encoding($reference,'UTF-8')
            || !mb_check_encoding($message,'UTF-8') || preg_match('/[\x00-\x1f\x7f]/',$reference)
            || str_contains($message,"\0")) {
            throw new DomainException('Check the journal identifier, result, reference, and message on CSV row '.$number.'.');
        }
        if ($result==='posted') {
            if ($reference==='') { throw new DomainException('A posted journal needs its GL reference on CSV row '.$number.'.'); }
            try {
                $debit=supplier_invoice_decimal(supplier_invoice_minor($debit,2,'GL debit'),2);
                $credit=supplier_invoice_decimal(supplier_invoice_minor($credit,2,'GL credit'),2);
            } catch (DomainException $error) {
                throw new DomainException('CSV row '.$number.': '.$error->getMessage());
            }
        } else {
            if ($message==='') { throw new DomainException('Enter the rejection message on CSV row '.$number.'.'); }
            if ($debit!=='' || $credit!=='') {
                throw new DomainException('Keep actual debit and credit blank for the rejected journal on CSV row '.$number.'.');
            }
            $debit=null;
            $credit=null;
        }
        $rows[$id]=[$result,$reference!=='' ? $reference : null,$debit,$credit,$message!=='' ? $message : null];
    }
    if (!$rows) { throw new DomainException('Enter at least one journal result.'); }
    ksort($rows,SORT_NUMERIC);
    return $rows;
}

function read_supplier_gl_result_upload(array $upload): array
{
    $file=$upload['tmp_name'] ?? null;
    $size=$upload['size'] ?? null;
    if (($upload['error'] ?? null)!==UPLOAD_ERR_OK || !is_string($file) || !is_uploaded_file($file)
        || !is_int($size) || $size<1 || $size>2*1024*1024) {
        throw new DomainException('Upload a GL result CSV up to 2 MB.');
    }
    $stream=fopen($file,'rb');
    if (!$stream) { throw new DomainException('The GL result CSV could not be opened.'); }
    try { return parse_supplier_gl_result_csv($stream); }
    finally { fclose($stream); }
}

function record_supplier_gl_result(PDO $pdo,int $export,string $reference,string $key,array $rows): int
{
    $reference=trim($reference);
    if (!$rows || $reference==='' || mb_strlen($reference)>200 || !preg_match('/\A[a-f0-9]{64}\z/',$key)) {
        throw new DomainException('Enter the GL import result reference and select a journal results CSV.');
    }
    $visible=supplier_gl_export_record($pdo,$export);
    if (!$visible) { throw new DomainException('The supplier export is unavailable in your office scope.'); }
    $query=$pdo->prepare('SELECT id FROM supplier_gl_exports WHERE id=? FOR UPDATE');
    $query->execute([$export]);
    if (!$query->fetchColumn()) { throw new DomainException('This export is no longer available.'); }

    $actor=(int)user()['id'];
    $hash=hash('sha256',serialize([$reference,$rows]));
    $query=$pdo->prepare('SELECT id,export_id,recorded_by,payload_hash FROM supplier_gl_results WHERE request_key=?');
    $query->execute([$key]);
    if ($prior=$query->fetch()) {
        if ((int)$prior['export_id']!==$export || (int)$prior['recorded_by']!==$actor || $prior['payload_hash']!==$hash) {
            throw new DomainException('This GL result form has already been used.');
        }
        return (int)$prior['id'];
    }

    $journals=supplier_gl_result_journals($pdo,$export);
    $updates=[];
    $counts=['matched'=>0,'amount_mismatch'=>0,'rejected'=>0];
    foreach ($rows as $journal=>$row) {
        if (!isset($journals[$journal])) { throw new DomainException('Journal #'.$journal.' does not belong to this export.'); }
        [$reported,$glReference,$debit,$credit,$message]=$row;
        $expected=$journals[$journal];
        if (($expected['outcome'] ?? '')==='matched') {
            if ($reported!=='posted' || $glReference!==$expected['gl_reference']
                || $debit!==$expected['actual_debit'] || $credit!==$expected['actual_credit']) {
                throw new DomainException('Journal #'.$journal.' already has a matched posting. Keep its confirmed GL reference and amounts.');
            }
            continue;
        }

        $outcome='rejected';
        if ($reported==='posted') {
            $outcome=$debit===$expected['expected_debit'] && $credit===$expected['expected_credit'] ? 'matched' : 'amount_mismatch';
        }
        $updates[]=[$journal,$reported,$outcome,$glReference,$debit,$credit,$message];
        $counts[$outcome]++;
    }
    if (!$updates) { throw new DomainException('The supplied journals already have the same confirmed GL posting results.'); }

    $pdo->prepare('INSERT INTO supplier_gl_results(export_id,result_reference,recorded_by,request_key,payload_hash) VALUES(?,?,?,?,?)')
        ->execute([$export,$reference,$actor,$key,$hash]);
    $id=(int)$pdo->lastInsertId();
    $insert=$pdo->prepare('INSERT INTO supplier_gl_result_lines
        (result_id,journal_id,reported_status,outcome,gl_reference,actual_debit,actual_credit,message)
        VALUES(?,?,?,?,?,?,?,?)');
    foreach ($updates as $update) { $insert->execute([$id,...$update]); }
    audit($pdo,'record','supplier_gl_result',$id,['export_id'=>$export,'reference'=>$reference,'results'=>$counts]);
    return $id;
}

function download_supplier_gl_result_template(int $export,array $journals): never
{
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="supplier-gl-result-template-'.$export.'.csv"');
    header('Cache-Control: private, no-store');
    $output=fopen('php://output','wb');
    fputcsv($output,['journal_id','result','gl_reference','debit_inr','credit_inr','message'],',','"','');
    foreach ($journals as $row) {
        if (($row['outcome'] ?? '')!=='matched') {
            fputcsv($output,[$row['journal_id'],'','','','',''],',','"','');
        }
    }
    fclose($output);
    exit;
}

function show_supplier_gl_result_section(array $export,array $journals,array $history): void
{
    $id=(int)$export['id'];
    $lastPage=max(1,(int)ceil(count($journals)/200));
    $page=min($lastPage,max(1,filter_var($_GET['result_page'] ?? null,FILTER_VALIDATE_INT) ?: 1));
    $counts=['pending'=>0,'matched'=>0,'amount_mismatch'=>0,'rejected'=>0];
    foreach ($journals as $row) { $counts[$row['outcome'] ?? 'pending']++; }
    $labels=['pending'=>'Awaiting result','matched'=>'Matched','amount_mismatch'=>'Amount difference','rejected'=>'Rejected'];
    ?>
    <div class="card">
        <div class="section"><div><h3>GL posting reconciliation</h3>
            <p><?=e($counts['matched'])?> matched · <?=e($counts['pending'])?> awaiting results ·
                <?=e($counts['amount_mismatch'])?> with amount differences · <?=e($counts['rejected'])?> rejected</p>
        </div></div>
        <div class="scroll"><table>
            <thead><tr><th>Journal</th><th>Expected debit / credit (INR)</th><th>GL debit / credit (INR)</th><th>GL reference</th><th>Result</th><th>Message</th></tr></thead>
            <tbody>
            <?php foreach (array_slice($journals,($page-1)*200,200,true) as $journal): ?>
                <tr>
                    <td>#<?=(int)$journal['journal_id']?><small><?=e(ucfirst(str_replace('_',' ',$journal['entry_type'])))?></small></td>
                    <td><?=e($journal['expected_debit'].' / '.$journal['expected_credit'])?></td>
                    <td><?=e(isset($journal['actual_debit'],$journal['actual_credit']) ? $journal['actual_debit'].' / '.$journal['actual_credit'] : '—')?></td>
                    <td><?=e($journal['gl_reference'] ?? '—')?>
                        <?php if (isset($journal['result_reference'])): ?><small><?=e($journal['result_reference'])?></small><?php endif; ?>
                    </td>
                    <td><?=e($labels[$journal['outcome'] ?? 'pending'])?></td>
                    <td><?=e($journal['message'] ?? '—')?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php if ($lastPage>1): ?>
            <div class="procurement-shortcuts">
                <?php if ($page>1): ?><a href="<?=e(url('supplier-gl-export?id='.$id.'&result_page='.($page-1)))?>">Previous results</a><?php endif; ?>
                <span>Page <?=$page?> of <?=$lastPage?></span>
                <?php if ($page<$lastPage): ?><a href="<?=e(url('supplier-gl-export?id='.$id.'&result_page='.($page+1)))?>">Next results</a><?php endif; ?>
            </div>
        <?php endif; ?>
    </div>
    <?php if ($counts['matched']<count($journals) && can_access('finance','edit')): ?>
        <div class="card formcard"><div class="section"><div><h3>Record GL import results</h3>
            <p>Use the result from your GL. For posted journals, enter the GL reference and actual debit and credit. For rejected journals, enter the rejection message and leave both amounts blank.</p>
            <a href="<?=e(url('supplier-gl-export?id='.$id.'&download=result-template'))?>">Download result template CSV</a>
        </div></div>
            <form method="post" enctype="multipart/form-data" class="compact-form" action="<?=e(url('supplier-gl-export'))?>">
                <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                <input type="hidden" name="id" value="<?=$id?>">
                <input type="hidden" name="request_key" value="<?=e(bin2hex(random_bytes(32)))?>">
                <label>GL import result reference<input name="result_reference" maxlength="200" required></label>
                <label>Result CSV<input name="result_csv" type="file" accept=".csv,text/csv" required></label>
                <button class="btn" name="action" value="record_result">Import and compare</button>
            </form>
        </div>
    <?php endif; ?>
    <?php if ($history): ?>
        <div class="card"><div class="section"><h3>GL result upload history</h3></div>
            <div class="scroll"><table>
                <thead><tr><th>GL import result reference</th><th>Recorded</th><th>Recorded by</th><th>Matched</th><th>Amount differences</th><th>Rejected</th></tr></thead>
                <tbody>
                <?php foreach ($history as $entry): ?>
                    <tr><td><?=e($entry['result_reference'])?></td><td><?=e($entry['recorded_at'])?></td><td><?=e($entry['creator'])?></td>
                        <td><?=e($entry['matched'])?></td><td><?=e($entry['differences'])?></td><td><?=e($entry['rejected'])?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        </div>
    <?php endif; ?>
    <?php
}
