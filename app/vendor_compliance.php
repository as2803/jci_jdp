<?php
declare(strict_types=1);

function vendor_document_types(): array
{
    return ['gst'=>'GST registration','pan'=>'PAN','msme'=>'MSME / Udyam','iso'=>'ISO certification','license'=>'Licence'];
}

function vendor_document_status(?string $expiry, string $today): string
{
    if ($expiry===null) { return 'no_expiry'; }
    if ($expiry<$today) { return 'expired'; }
    $cutoff=(new DateTimeImmutable($today))->modify('+30 days')->format('Y-m-d');
    return $expiry<=$cutoff ? 'due' : 'current';
}

function vendor_compliance_states(): array
{
    return ['due'=>'Due within 30 days','expired'=>'Expired','current'=>'Current','no_expiry'=>'No expiry recorded'];
}

function read_vendor_compliance_upload(?array $upload): array
{
    $path=$upload['tmp_name'] ?? null;
    if (($upload['error'] ?? null)!==UPLOAD_ERR_OK || !is_string($path) || !is_uploaded_file($path)) {
        throw new DomainException('Attach a PDF, JPG or PNG file up to 5 MB.');
    }
    $maximum=5*1024*1024;
    $data=file_get_contents($path,false,null,0,$maximum+1);
    if ($data===false || $data==='' || strlen($data)>$maximum) {
        throw new DomainException('The document must be between 1 byte and 5 MB.');
    }
    $mime=(new finfo(FILEINFO_MIME_TYPE))->buffer($data);
    if ($mime==='application/pdf') {
        if (!str_starts_with($data,'%PDF-') || !str_contains(substr($data,-2048),'%%EOF')) {
            throw new DomainException('The uploaded PDF is incomplete.');
        }
    } elseif (in_array($mime,['image/jpeg','image/png'],true)) {
        $info=@getimagesizefromstring($data);
        if (!$info || $info['mime']!==$mime || $info[0]*$info[1]>25000000) {
            throw new DomainException('Attach a valid JPG or PNG image up to 25 megapixels.');
        }
    } else {
        throw new DomainException('Only PDF, JPG and PNG documents are accepted.');
    }
    return ['mime'=>$mime,'contents'=>$data];
}

function store_vendor_compliance_document(PDO $pdo,int $vendorId,int $previousId,array $input,array $file): int
{
    $type=$input['document_type'] ?? '';
    $reference=$input['reference_no'] ?? '';
    $issue=$input['issued_on'] ?? '';
    $expiry=$input['expires_on'] ?? '';
    $label=$input['description'] ?? '';
    if (!is_string($type) || !isset(vendor_document_types()[$type])
        || !is_string($reference) || trim($reference)==='' || mb_strlen(trim($reference))>100
        || !is_string($label) || mb_strlen(trim($label))>250
        || !is_string($issue) || !is_string($expiry) || str_contains($issue.$expiry,"\0")
        || ($issue!=='' && (!valid_iso_date($issue) || $issue>date('Y-m-d')))
        || ($expiry!=='' && (!valid_iso_date($expiry) || ($issue!=='' && $expiry<$issue)))) {
        throw new DomainException('Enter a document type, reference, and valid dates. Expiry cannot precede the issue date.');
    }
    $reference=trim($reference);
    $pdo->beginTransaction();
    try {
        $lock=$pdo->prepare('SELECT id,office_id FROM vendors WHERE id=? FOR UPDATE');
        $lock->execute([$vendorId]);
        $vendor=$lock->fetch();
        if (!$vendor || !party_is_visible($pdo,$vendor,true)) {
            throw new DomainException('This vendor is outside your editable office scope.');
        }
        if ($previousId) {
            $previous=$pdo->prepare('SELECT document_type FROM vendor_compliance_documents WHERE id=? AND vendor_id=? AND superseded_at IS NULL FOR UPDATE');
            $previous->execute([$previousId,$vendorId]);
            if ($previous->fetchColumn()!==$type) {
                throw new DomainException('Renew a current document with the same document type.');
            }
        }
        $duplicate=$pdo->prepare('SELECT id FROM vendor_compliance_documents WHERE vendor_id=? AND document_type=?
                                  AND reference_no=? AND superseded_at IS NULL AND id<>? LIMIT 1');
        $duplicate->execute([$vendorId,$type,$reference,$previousId]);
        if ($duplicate->fetchColumn()) {
            throw new DomainException('A current document already uses this reference. Open that document to renew it.');
        }
        $insert=$pdo->prepare('INSERT INTO vendor_compliance_documents
             (vendor_id,document_type,reference_no,description,issued_on,expires_on,previous_id,uploaded_by,mime_type,contents,content_sha256)
             VALUES(?,?,?,?,?,?,?,?,?,?,?)');
        $fields=[$vendorId,$type,$reference,trim($label) ?: null,$issue ?: null,$expiry ?: null,$previousId ?: null,
            (int)user()['id'],$file['mime'],$file['contents'],hash('sha256',$file['contents'])];
        foreach ($fields as $index=>$value) {
            $insert->bindValue($index+1,$value,$index===9 ? PDO::PARAM_LOB : ($value===null ? PDO::PARAM_NULL : PDO::PARAM_STR));
        }
        $insert->execute();
        $id=(int)$pdo->lastInsertId();
        if ($previousId) {
            $pdo->prepare('UPDATE vendor_compliance_documents SET superseded_at=NOW() WHERE id=?')->execute([$previousId]);
        }
        audit($pdo,$previousId ? 'vendor_document_renewed' : 'vendor_document_added','vendor_compliance',$id,
            ['vendor_id'=>$vendorId,'type'=>$type,'previous_id'=>$previousId ?: null,'expires_on'=>$expiry ?: null]);
        $pdo->commit();
        return $id;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $error;
    }
}

function queue_vendor_compliance_alerts(PDO $pdo, string $today): int
{
    $through=(new DateTimeImmutable($today))->modify('+30 days')->format('Y-m-d');
    $due=$pdo->prepare("SELECT d.id,d.vendor_id,d.expires_on,d.uploaded_by,v.office_id,o.region_id,
                               CASE WHEN d.expires_on<? THEN 'expired' WHEN d.expires_on=? THEN 'today'
                                    WHEN DATEDIFF(d.expires_on,?)<=7 THEN 'seven_days' ELSE 'thirty_days' END AS milestone
                        FROM vendor_compliance_documents d JOIN vendors v ON v.id=d.vendor_id
                        LEFT JOIN offices o ON o.id=v.office_id
                        WHERE d.superseded_at IS NULL AND d.expires_on<=? ORDER BY d.expires_on,d.id");
    $due->execute([$today,$today,$today,$through]);
    $recipients=$pdo->prepare(
        "SELECT u.id FROM users u JOIN roles r ON r.id=u.role_id JOIN offices co ON co.id=u.office_id
         LEFT JOIN role_permissions p ON p.role_id=u.role_id AND p.module_code='vendors'
         WHERE u.is_active=1 AND co.is_active=1 AND (r.code='ADMIN' OR p.can_view=1)
           AND (u.id=? OR (p.can_approve=1 AND (u.office_id=? OR (co.type='RO' AND co.id=?))))
           AND (r.code IN ('ADMIN','HO_MANAGER','PROCUREMENT_HEAD','DIRECTOR')
                OR (co.type='RO' AND co.id IN (?,?)) OR u.office_id=?)"
    );
    $fallback=$pdo->prepare("SELECT u.id FROM users u JOIN roles r ON r.id=u.role_id
                             WHERE u.is_active=1 AND r.code='ADMIN'");
    $notify=$pdo->prepare(
        "INSERT INTO vendor_compliance_alerts(document_id,user_id,milestone)
         SELECT id,?,? FROM vendor_compliance_documents WHERE id=? AND expires_on=? AND superseded_at IS NULL
         ON DUPLICATE KEY UPDATE id=vendor_compliance_alerts.id"
    );
    $created=0;
    foreach ($due->fetchAll() as $row) {
        $recipients->execute([$row['uploaded_by'],$row['office_id'],$row['region_id'],
            $row['office_id'],$row['region_id'],$row['office_id']]);
        $targets=$recipients->fetchAll(PDO::FETCH_COLUMN);
        if (!$targets) { $fallback->execute(); $targets=$fallback->fetchAll(PDO::FETCH_COLUMN); }
        foreach ($targets as $userId) {
            $notify->execute([$userId,$row['milestone'],$row['id'],$row['expires_on']]);
            $created+=$notify->rowCount();
        }
    }
    return $created;
}

function vendor_compliance_inbox(PDO $pdo,int $userId): array
{
    if (!can_access('vendors')) { return []; }
    $args=[$userId];
    $sql="SELECT a.id,a.milestone,a.created_at,a.read_at,d.vendor_id,d.document_type,d.reference_no,d.expires_on,
                 v.name AS vendor,v.vendor_code
          FROM vendor_compliance_alerts a JOIN vendor_compliance_documents d ON d.id=a.document_id
          JOIN vendors v ON v.id=d.vendor_id LEFT JOIN offices o ON o.id=v.office_id
          WHERE a.user_id=? AND d.superseded_at IS NULL";
    $scopeSql=workflow_scope_filter('v.office_id','o.region_id',$args);
    if ($scopeSql!=='') { $sql.=' AND (v.office_id IS NULL OR '.substr($scopeSql,5).')'; }
    $query=$pdo->prepare($sql.' ORDER BY (a.read_at IS NULL) DESC,a.id DESC LIMIT 100');
    $query->execute($args);
    return $query->fetchAll();
}

function render_vendor_compliance_inbox(array $alerts): void
{
    $types=vendor_document_types();
    $labels=['thirty_days'=>'Due within 30 days','seven_days'=>'Due within seven days','today'=>'Expires today','expired'=>'Expired'];
    ?><div class="card"><div class="section">
        <h3>Vendor compliance alerts</h3><a class="btn btn-light" href="<?=e(url('vendor-compliance'))?>">Compliance register</a>
    </div>
    <?php if (!$alerts): ?><p class="notice">No vendor compliance alerts for your account.</p><?php else: ?>
        <div class="scroll"><table>
            <thead><tr><th>VENDOR</th><th>DOCUMENT</th><th>VALID THROUGH</th><th>REMINDER</th><th>ACTION</th></tr></thead>
            <tbody><?php foreach ($alerts as $alert): ?><tr>
                <td><a href="<?=e(url('vendor-documents?vendor_id='.$alert['vendor_id']))?>"><?=e($alert['vendor_code'].' · '.$alert['vendor'])?></a></td>
                <td><?=e($types[$alert['document_type']].' · '.$alert['reference_no'])?></td>
                <td><?=e($alert['expires_on'])?></td><td><?=e($labels[$alert['milestone']])?></td>
                <td><?php if ($alert['read_at']): ?>Read<?php else: ?><form method="post">
                    <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                    <input type="hidden" name="action" value="read_vendor_compliance">
                    <input type="hidden" name="id" value="<?=e($alert['id'])?>">
                    <button class="btn btn-light">Mark read</button>
                </form><?php endif; ?></td>
            </tr><?php endforeach; ?></tbody>
        </table></div>
    <?php endif; ?>
    </div><?php
}

function handle_vendor_compliance(PDO $pdo,string $path,string $method): void
{
    if (!in_array($path,['vendor-compliance','vendor-documents'],true)) { return; }
    require_access('vendors');
    $today=date('Y-m-d');
    if ($path==='vendor-compliance') {
        if ($method!=='GET') { header('Allow: GET'); http_response_code(405); exit; }
        show_vendor_compliance_register($pdo,$today);
        exit;
    }

    $vendorId=filter_var($_GET['vendor_id'] ?? 0,FILTER_VALIDATE_INT) ?: 0;
    $lookup=$pdo->prepare('SELECT id,name,vendor_code,office_id FROM vendors WHERE id=?');
    $lookup->execute([$vendorId]);
    $vendor=$lookup->fetch();
    if (!$vendor || !party_is_visible($pdo,$vendor)) { http_response_code(404); exit('Vendor not found.'); }
    $url='vendor-documents?vendor_id='.$vendorId;
    $canEdit=can_access('vendors','edit') && party_is_visible($pdo,$vendor,true);
    if ($method==='POST') {
        require_access('vendors','edit');
        verify_csrf();
        try {
            $file=read_vendor_compliance_upload($_FILES['document'] ?? null);
            $previous=filter_var($_POST['previous_id'] ?? 0,FILTER_VALIDATE_INT) ?: 0;
            store_vendor_compliance_document($pdo,$vendorId,$previous,$_POST,$file);
            flash($previous ? 'Renewal saved. The previous document is retained in history.' : 'Compliance document saved.');
        } catch (DomainException $error) {
            flash($error->getMessage(),'error');
        } catch (Throwable $error) {
            error_log($error->getMessage());
            flash('The compliance document could not be saved.','error');
        }
        go($url);
    }
    if ($method!=='GET') { header('Allow: GET, POST'); http_response_code(405); exit; }
    if (isset($_GET['download'])) {
        $id=filter_var($_GET['download'],FILTER_VALIDATE_INT) ?: 0;
        $query=$pdo->prepare('SELECT mime_type,contents,content_sha256 FROM vendor_compliance_documents WHERE id=? AND vendor_id=?');
        $query->execute([$id,$vendorId]);
        $file=$query->fetch();
        if (!$file) { http_response_code(404); exit('Document not found.'); }
        if (!hash_equals($file['content_sha256'],hash('sha256',$file['contents']))) {
            http_response_code(500);
            exit('Document integrity check failed.');
        }
        $extension=match($file['mime_type']) {'application/pdf'=>'pdf','image/jpeg'=>'jpg','image/png'=>'png'};
        header('Content-Type: '.$file['mime_type']);
        header('X-Content-Type-Options: nosniff');
        header("Content-Security-Policy: default-src 'none'; sandbox");
        header('Cache-Control: private, no-store');
        header('Content-Disposition: attachment; filename="vendor-document-'.$id.'.'.$extension.'"');
        header('Content-Length: '.strlen($file['contents']));
        echo $file['contents'];
        exit;
    }

    $query=$pdo->prepare('SELECT d.id,d.document_type,d.reference_no,d.description,d.issued_on,d.expires_on,
                                 d.superseded_at,d.uploaded_at,u.name AS uploader
                          FROM vendor_compliance_documents d JOIN users u ON u.id=d.uploaded_by
                          WHERE d.vendor_id=? ORDER BY (d.superseded_at IS NULL) DESC,d.id DESC LIMIT 200');
    $query->execute([$vendorId]);
    $docs=$query->fetchAll();
    $renewal=null;
    $renewId=filter_var($_GET['renew'] ?? 0,FILTER_VALIDATE_INT) ?: 0;
    if ($renewId && $canEdit) {
        foreach ($docs as $doc) {
            if ((int)$doc['id']===$renewId && !$doc['superseded_at']) { $renewal=$doc; break; }
        }
        if (!$renewal) { http_response_code(404); exit('Current document not found.'); }
    }
    render_vendor_documents($vendor,$docs,$canEdit,$renewal,$today);
    exit;
}

function show_vendor_compliance_register(PDO $pdo,string $today): void
{
    $status=$_GET['status'] ?? '';
    $search=$_GET['q'] ?? '';
    $types=vendor_document_types();
    $states=vendor_compliance_states();
    if (!is_string($search) || !is_string($status) || ($status!=='' && !isset($states[$status]))) {
        go('vendor-compliance');
    }
    $search=mb_substr(trim($search),0,120);
    $args=[$today,(new DateTimeImmutable($today))->modify('+30 days')->format('Y-m-d')];
    $base="SELECT d.id,d.vendor_id,d.document_type,d.reference_no,d.expires_on,v.vendor_code,v.name AS vendor,o.name AS office,
                 CASE WHEN d.expires_on IS NULL THEN 'no_expiry' WHEN d.expires_on<? THEN 'expired'
                      WHEN d.expires_on<=? THEN 'due' ELSE 'current' END AS state
          FROM vendor_compliance_documents d JOIN vendors v ON v.id=d.vendor_id
          LEFT JOIN offices o ON o.id=v.office_id WHERE d.superseded_at IS NULL";
    $scopeSql=workflow_scope_filter('v.office_id','o.region_id',$args);
    if ($scopeSql!=='') { $base.=' AND (v.office_id IS NULL OR '.substr($scopeSql,5).')'; }
    if ($search!=='') {
        $base.=' AND (v.name LIKE ? OR v.vendor_code LIKE ? OR d.reference_no LIKE ?)';
        $like='%'.$search.'%';
        array_push($args,$like,$like,$like);
    }
    $sql='SELECT * FROM ('.$base.') compliance';
    if ($status!=='') { $sql.=' WHERE state=?'; $args[]=$status; }
    $count=$pdo->prepare('SELECT COUNT(*) FROM ('.$sql.') matching');
    $count->execute($args);
    $lastPage=max(1,(int)ceil((int)$count->fetchColumn()/50));
    $page=min($lastPage,max(1,filter_var($_GET['page'] ?? 1,FILTER_VALIDATE_INT) ?: 1));
    $query=$pdo->prepare($sql." ORDER BY FIELD(state,'expired','due','current','no_expiry'),expires_on,vendor,id
                               LIMIT 50 OFFSET ".(($page-1)*50));
    $query->execute($args);
    $rows=$query->fetchAll();
    layout('Vendor compliance',function () use ($rows,$types,$states,$status,$search,$page,$lastPage) {
        ?><div class="procurement-shortcuts"><a href="<?=e(url('vendors'))?>">Vendor master</a>
            <a href="<?=e(url('workflow-inbox'))?>">Workflow inbox</a><?php if(can_access('procurement')): ?> <a href="<?=e(url('vendor-performance'))?>">Vendor performance</a><?php endif; ?></div>
        <div class="card formcard"><form method="get">
            <label>Vendor, code or document reference<input name="q" value="<?=e($search)?>" maxlength="120"></label>
            <label>Status<select name="status"><option value="">All statuses</option>
                <?php foreach ($states as $key=>$label): ?><option value="<?=e($key)?>" <?=$key===$status?'selected':''?>><?=e($label)?></option><?php endforeach; ?>
            </select></label><div class="actions wide"><button class="btn">Apply filters</button></div>
        </form></div>
        <div class="card"><div class="section"><h3>Vendor compliance register</h3></div>
            <div class="scroll"><table>
                <thead><tr><th>VENDOR</th><th>OFFICE</th><th>DOCUMENT</th><th>REFERENCE</th><th>VALID THROUGH</th><th>STATUS</th></tr></thead>
                <tbody><?php if (!$rows): ?><tr><td colspan="6">No compliance documents match these filters.</td></tr><?php endif; ?>
                    <?php foreach ($rows as $row): ?><tr>
                        <td><a href="<?=e(url('vendor-documents?vendor_id='.$row['vendor_id']))?>"><?=e($row['vendor_code'].' · '.$row['vendor'])?></a></td>
                        <td><?=e($row['office'] ?? 'Shared')?></td><td><?=e($types[$row['document_type']])?></td>
                        <td><?=e($row['reference_no'])?></td><td><?=e($row['expires_on'] ?? '—')?></td>
                        <td><?=e($states[$row['state']])?></td>
                    </tr><?php endforeach; ?>
                </tbody>
            </table></div>
            <?php if ($lastPage>1): ?><nav class="report-pagination" aria-label="Compliance pages">
                <?php if ($page>1): ?><a class="btn btn-light" href="<?=e(url('vendor-compliance?'.http_build_query(['q'=>$search,'status'=>$status,'page'=>$page-1])))?>">Previous</a><?php endif; ?>
                <span>Page <?=e($page)?> of <?=e($lastPage)?></span>
                <?php if ($page<$lastPage): ?><a class="btn btn-light" href="<?=e(url('vendor-compliance?'.http_build_query(['q'=>$search,'status'=>$status,'page'=>$page+1])))?>">Next</a><?php endif; ?>
            </nav><?php endif; ?>
        </div><?php
    });
}

function render_vendor_documents(array $vendor,array $docs,bool $canEdit,?array $renewal,string $today): void
{
    $base='vendor-documents?vendor_id='.$vendor['id'];
    $types=vendor_document_types();
    $states=vendor_compliance_states();
    layout('Vendor documents',function () use ($vendor,$docs,$canEdit,$renewal,$today,$base,$types,$states) {
        ?><div class="procurement-shortcuts">
            <a href="<?=e(url('party-onboarding?kind=vendors&id='.$vendor['id']))?>">Vendor onboarding</a>
            <?php if(can_access('procurement')): ?><a href="<?=e(url('vendor-performance?vendor_id='.$vendor['id']))?>">Vendor performance</a><?php endif; ?>
        </div>
        <div class="hero"><h2><?=e($vendor['name'])?></h2><p><?=e($vendor['vendor_code'])?></p></div>
        <?php if ($canEdit): ?><div class="card formcard"><div class="section"><h3><?=$renewal?'Renew document':'Add compliance document'?></h3></div>
            <form method="post" enctype="multipart/form-data" action="<?=e(url($base))?>">
                <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                <input type="hidden" name="previous_id" value="<?=e($renewal['id'] ?? 0)?>">
                <?php if ($renewal): ?>
                    <input type="hidden" name="document_type" value="<?=e($renewal['document_type'])?>">
                    <p><?=e($types[$renewal['document_type']])?></p>
                <?php else: ?>
                    <label>Document type<select name="document_type" required><option value="">Select type</option>
                        <?php foreach ($types as $key=>$label): ?><option value="<?=e($key)?>"><?=e($label)?></option><?php endforeach; ?>
                    </select></label>
                <?php endif; ?>
                <label>Reference number<input name="reference_no" required maxlength="100" value="<?=e($renewal['reference_no'] ?? '')?>"></label>
                <label>Issued on<input type="date" name="issued_on" max="<?=e($today)?>"></label>
                <label>Valid through, if applicable<input type="date" name="expires_on"></label>
                <label class="wide">Notes<input name="description" maxlength="250" value="<?=e($renewal['description'] ?? '')?>"></label>
                <label class="wide">Document<input type="file" name="document" accept="application/pdf,image/jpeg,image/png" required>
                    <small>PDF, JPG or PNG. Maximum 5 MB.</small></label>
                <div class="actions wide"><button class="btn"><?=$renewal?'Save renewal':'Save document'?></button>
                    <?php if ($renewal): ?><a class="btn btn-light" href="<?=e(url($base))?>">Cancel renewal</a><?php endif; ?></div>
            </form>
        </div><?php endif; ?>
        <div class="card"><div class="section"><h3>Documents and renewal history</h3></div>
            <div class="scroll"><table>
                <thead><tr><th>TYPE</th><th>REFERENCE</th><th>ISSUED</th><th>VALID THROUGH</th><th>STATUS</th><th>UPLOADED BY</th><th>ACTION</th></tr></thead>
                <tbody><?php if (!$docs): ?><tr><td colspan="7">No compliance documents recorded.</td></tr><?php endif; ?>
                    <?php foreach ($docs as $doc): ?><tr>
                        <td><?=e($types[$doc['document_type']])?></td><td><?=e($doc['reference_no'])?>
                            <?php if ($doc['description']): ?><br><?=e($doc['description'])?><?php endif; ?></td>
                        <td><?=e($doc['issued_on'] ?? '—')?></td><td><?=e($doc['expires_on'] ?? '—')?></td>
                        <td><?=$doc['superseded_at']?'Superseded':e($states[vendor_document_status($doc['expires_on'],$today)])?></td>
                        <td><?=e($doc['uploader'])?><br><?=e($doc['uploaded_at'])?></td>
                        <td><a href="<?=e(url($base.'&download='.$doc['id']))?>">Download</a>
                            <?php if ($canEdit && !$doc['superseded_at']): ?> · <a href="<?=e(url($base.'&renew='.$doc['id']))?>">Renew</a><?php endif; ?></td>
                    </tr><?php endforeach; ?>
                </tbody>
            </table></div>
        </div><?php
    }, ['vendor-compliance', 'Compliance register']);
}
