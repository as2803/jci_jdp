<?php
declare(strict_types=1);

function public_rfq_token(int $id): string
{
    global $config;
    return hash_hmac('sha256','open-rfq:'.$id,$config['app_key']);
}

function public_rfq_url(int $id): string
{
    global $config;
    $path='open-supplier-quote?'.http_build_query(['id'=>$id,'token'=>public_rfq_token($id)]);
    $base=rtrim(trim((string)($config['procurement_supplier_url'] ?? '')),'/');
    return $base!=='' ? $base.'/'.$path : url($path);
}

function open_rfq_supplier_portal(PDO $pdo, string $method): never
{
    header('Cache-Control: private, no-store');
    header('Referrer-Policy: no-referrer');
    if (!in_array($method,['GET','POST'],true)) {
        http_response_code(405);
        exit;
    }
    $input=$method==='POST' ? $_POST : $_GET;
    $id=(int)filter_var($input['id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $token=$input['token'] ?? '';
    if (!$id || !is_string($token) || !hash_equals(public_rfq_token($id),$token)) {
        supplier_notice('Supplier quotation','This open quotation link is invalid.',404);
    }

    $query=$pdo->prepare('SELECT id,rfq_number,requisition_id,response_due_date,status,terms,is_tender,is_open FROM rfqs WHERE id=?');
    $query->execute([$id]);
    $rfq=$query->fetch();
    if (!$rfq || !$rfq['is_open'] || !rfq_accepts_responses($rfq,date('Y-m-d'))) {
        supplier_notice('Supplier quotation','This request is no longer accepting open quotations.',410);
    }
    $query=$pdo->prepare('SELECT ri.id,ri.quantity,p.sku,p.name,p.unit FROM requisition_items ri
        JOIN products p ON p.id=ri.product_id WHERE ri.requisition_id=? ORDER BY ri.line_number');
    $query->execute([$rfq['requisition_id']]);
    $items=$query->fetchAll();
    if (!$items) {
        supplier_notice('Supplier quotation','There are no quoteable line items. Contact JCI Procurement.',400);
    }
    if ($method==='POST') {
        verify_csrf();
        try {
            foreach (['supplier_name','contact_email','gstin'] as $field) {
                if (!is_string($_POST[$field] ?? '')) {
                    throw new DomainException('Enter valid supplier contact details.');
                }
            }
            $name=trim($_POST['supplier_name'] ?? '');
            $email=strtolower(trim($_POST['contact_email'] ?? ''));
            $gstin=strtoupper(trim($_POST['gstin'] ?? ''));
            if (mb_strlen($name)<2 || mb_strlen($name)>150 || strlen($email)>190 || !filter_var($email,FILTER_VALIDATE_EMAIL)) {
                throw new DomainException('Enter your supplier name and a valid work email.');
            }
            if ($gstin!=='' && !preg_match('/\A\d{2}[A-Z]{5}\d{4}[A-Z][1-9A-Z]Z[A-Z0-9]\z/',$gstin)) {
                throw new DomainException('Enter a valid GSTIN if your business has one.');
            }
            $pdo->beginTransaction();
            $locked=lock_procurement_rfq($pdo,$id);
            if (!$locked['is_open'] || !rfq_accepts_responses($locked,date('Y-m-d'))) {
                throw new DomainException('This request is no longer accepting open quotations.');
            }
            [$fields,$lines]=procurement_quote_input($_POST,array_column($items,'id'),true);
            $insert=$pdo->prepare('INSERT INTO rfq_public_responses(rfq_id,supplier_name,contact_email,gstin,vendor_reference,quote_payload)
                VALUES(?,?,?,?,?,?) ON DUPLICATE KEY UPDATE id=id');
            $insert->execute([$id,$name,$email,$gstin ?: null,$fields[0],json_encode([$fields,$lines],JSON_THROW_ON_ERROR)]);
            if ($insert->rowCount()===1) {
                $responseId=(int)$pdo->lastInsertId();
                $pdo->prepare("INSERT INTO audit_logs(office_id,action,entity_type,entity_id,details_json)
                    VALUES(?,'open_supplier_response','rfq_public_response',?,JSON_OBJECT('rfq_id',?))")
                    ->execute([$locked['office_id'],$responseId,$id]);
            }
            $pdo->commit();
            supplier_notice('Quotation received','JCI received a response for '.$rfq['rfq_number'].'. Procurement will verify the supplier before evaluating the quotation.');
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            if (!$error instanceof DomainException) {
                error_log('Open supplier response could not be saved for RFQ '.$id);
            }
            supplier_notice('Supplier quotation',$error instanceof DomainException ? $error->getMessage() : 'The quotation could not be recorded. Contact JCI Procurement.',422);
        }
    }
    render_supplier_quote_response($rfq,$items,$token,true);
    exit;
}

function match_public_rfq_vendors(PDO $pdo, array $response): array
{
    $hasGst=$response['gstin']!==null;
    $field=$hasGst ? 'gstin' : 'email';
    $value=$hasGst ? $response['gstin'] : $response['contact_email'];
    $query=$pdo->prepare("SELECT id,name,vendor_code FROM vendors WHERE $field=? AND active=1 AND blacklisted=0 ORDER BY name");
    $query->execute([$value]);
    return $query->fetchAll();
}

function review_public_rfq_response(PDO $pdo,int $rfqId,int $responseId,int $vendorId): void
{
    $pdo->beginTransaction();
    try {
        $rfq=lock_procurement_rfq($pdo,$rfqId);
        if (!$rfq['is_open'] || !rfq_can_award($rfq)) {
            throw new DomainException('Responses can be reviewed while the request awaits award. Sealed tenders must be opened first.');
        }
        $query=$pdo->prepare('SELECT * FROM rfq_public_responses WHERE id=? AND rfq_id=? FOR UPDATE');
        $query->execute([$responseId,$rfqId]);
        $response=$query->fetch();
        if (!$response || $response['quotation_id']!==null) {
            throw new DomainException('This response is unavailable or already linked to a quotation.');
        }
        $vendor=lock_eligible_procurement_vendor($pdo,$vendorId);
        $match=$response['gstin']!==null
            ? strtoupper((string)$vendor['gstin'])===$response['gstin']
            : strtolower(trim((string)$vendor['email']))===$response['contact_email'];
        if (!$match) {
            throw new DomainException('Choose an approved supplier matching the response GSTIN or, if none was supplied, its email.');
        }
        $query=$pdo->prepare('SELECT id FROM supplier_quotations WHERE rfq_id=? AND vendor_id=?');
        $query->execute([$rfqId,$vendorId]);
        if ($query->fetchColumn()) {
            throw new DomainException('This supplier already has a quotation for the request.');
        }
        [$fields,$lines]=json_decode($response['quote_payload'],true,512,JSON_THROW_ON_ERROR);
        $query=$pdo->prepare('SELECT id FROM requisition_items WHERE requisition_id=? ORDER BY line_number');
        $query->execute([$rfq['requisition_id']]);
        if (array_map('intval',$query->fetchAll(PDO::FETCH_COLUMN))!==array_column($lines,0)) {
            throw new DomainException('The requested items changed after this response was submitted.');
        }
        $pdo->prepare("INSERT INTO rfq_vendors(rfq_id,vendor_id,invitation_status) VALUES(?,?,'responded')
            ON DUPLICATE KEY UPDATE invitation_status='responded'")->execute([$rfqId,$vendorId]);
        $quoteId=insert_procurement_quotation($pdo,$rfqId,$vendorId,$fields,$lines,(int)user()['id']);
        $pdo->prepare('UPDATE rfq_public_responses SET quotation_id=? WHERE id=?')->execute([$quoteId,$responseId]);
        audit($pdo,'review_open_supplier_response','supplier_quotation',$quoteId,['rfq_id'=>$rfqId,'response_id'=>$responseId,'vendor_id'=>$vendorId]);
        $pdo->commit();
    } catch (Throwable $error) {
        $pdo->rollBack();
        throw $error;
    }
}
