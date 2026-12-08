<?php
declare(strict_types=1);

function can_publish_procurement_rfq(bool $tender): bool
{
    return can_access('procurement','create') || ($tender && can_access('tenders','create'));
}

function rfq_accepts_responses(array $rfq, string $today): bool
{
    return $rfq['status']==='issued' && $rfq['response_due_date'] >= $today;
}

function rfq_bids_are_sealed(array $rfq): bool
{
    return (bool)$rfq['is_tender'] && $rfq['opened_at']===null;
}

function rfq_can_open_tender(array $rfq, string $today): bool
{
    return rfq_bids_are_sealed($rfq) && $rfq['status']==='issued'
        && $rfq['response_due_date']<$today && (int)$rfq['created_by']!==(int)user()['id'];
}

function rfq_can_award(array $rfq): bool
{
    if (!$rfq['is_tender']) { return in_array($rfq['status'],['issued','closed'],true); }
    return $rfq['status']==='closed' && !rfq_bids_are_sealed($rfq) && (int)$rfq['created_by']!==(int)user()['id'];
}

function tender_for_requisition(PDO $pdo, int $id): ?int
{
    $query=$pdo->prepare("SELECT id FROM rfqs WHERE requisition_id=? AND is_tender=1 AND status<>'cancelled'");
    $query->execute([$id]);
    $tender=$query->fetchColumn();
    return $tender ? (int)$tender : null;
}

function lock_procurement_rfq(PDO $pdo, int $id): array
{
    $query=$pdo->prepare('SELECT * FROM rfqs WHERE id=? FOR UPDATE');
    $query->execute([$id]);
    $rfq=$query->fetch();
    if (!$rfq) { throw new DomainException('The RFQ or tender is unavailable.'); }
    return $rfq;
}

function lock_eligible_procurement_vendor(PDO $pdo, int $id): array
{
    $query=$pdo->prepare('SELECT id,office_id,active,blacklisted,name,email,gstin FROM vendors WHERE id=? FOR UPDATE');
    $query->execute([$id]);
    $vendor=$query->fetch();
    if (!$vendor || !$vendor['active'] || $vendor['blacklisted']) {
        throw new DomainException('The vendor is inactive or blacklisted and cannot participate.');
    }
    return $vendor;
}

function lock_invited_procurement_vendor(PDO $pdo, int $rfqId, int $vendorId): array
{
    $vendor=lock_eligible_procurement_vendor($pdo,$vendorId);
    $query=$pdo->prepare('SELECT invitation_status FROM rfq_vendors WHERE rfq_id=? AND vendor_id=? FOR UPDATE');
    $query->execute([$rfqId,$vendorId]);
    if ($query->fetchColumn()!=='invited') {
        throw new DomainException('The vendor has no pending invitation for this request.');
    }
    return $vendor;
}

function procurement_quote_input(array $input, array $itemIds, bool $portal): array
{
    foreach (['vendor_reference','quote_date','valid_until','payment_terms','evaluation_score','delivery_days'] as $field) {
        if (isset($input[$field]) && !is_string($input[$field])) {
            throw new DomainException('Enter valid quotation details.');
        }
    }
    $reference=trim($input['vendor_reference'] ?? '');
    $date=$input['quote_date'] ?? '';
    $validUntil=$input['valid_until'] ?? '';
    $terms=trim($input['payment_terms'] ?? '');
    $score=$portal ? '' : ($input['evaluation_score'] ?? '');
    $days=$input['delivery_days'] ?? '';
    $delivery=$days==='' && !$portal ? null : filter_var($days,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>3650]]);
    $today=date('Y-m-d');
    $prices=$input['unit_price'] ?? [];
    $rates=$input['gst_rate'] ?? [];
    $remarks=$input['remarks'] ?? [];
    if (!$itemIds || $reference==='' || mb_strlen($reference)>100 || str_contains($date,"\0") || !valid_iso_date($date) || $date>$today
        || ($validUntil!=='' && (str_contains($validUntil,"\0") || !valid_iso_date($validUntil) || $validUntil<$date))
        || mb_strlen($terms)>500 || $delivery===false
        || ($score!=='' && (!is_numeric($score) || (float)$score<0 || (float)$score>100))
        || !is_array($prices) || !is_array($rates) || !is_array($remarks)
        || count($prices)!==count($itemIds) || count($rates)!==count($itemIds)) {
        throw new DomainException('Enter a valid quotation reference, dates, terms and amounts for all items.');
    }

    $lines=[];
    foreach ($itemIds as $id) {
        $price=$prices[$id] ?? null;
        $rate=$rates[$id] ?? null;
        $remark=$remarks[$id] ?? '';
        if (!is_numeric($price) || (float)$price<0 || (float)$price>999999999999.99
            || !gst_rate_within_limit($rate) || !is_string($remark) || mb_strlen($remark)>500) {
            throw new DomainException('Enter a valid price, GST rate from 0% to '.GST_RATE_MAX.'%, and remarks for each item.');
        }
        $lines[]=[(int)$id,round((float)$price,2),round((float)$rate,2),trim($remark) ?: null];
    }
    return [[$reference,$date,$validUntil ?: null,$delivery,$terms ?: null,$score==='' ? null : (float)$score],$lines];
}

function insert_procurement_quotation(PDO $pdo,int $rfqId,int $vendorId,array $fields,array $lines,int $submittedBy): int
{
    $pdo->prepare('INSERT INTO supplier_quotations
        (rfq_id,vendor_id,vendor_reference,quote_date,valid_until,delivery_days,payment_terms,evaluation_score,submitted_by)
        VALUES(?,?,?,?,?,?,?,?,?)')->execute([$rfqId,$vendorId,...$fields,$submittedBy]);
    $quoteId=(int)$pdo->lastInsertId();
    $insert=$pdo->prepare('INSERT INTO supplier_quotation_items
        (quotation_id,requisition_item_id,unit_price,gst_rate,remarks) VALUES(?,?,?,?,?)');
    foreach ($lines as $line) { $insert->execute([$quoteId,...$line]); }
    $pdo->prepare("UPDATE rfq_vendors SET invitation_status='responded' WHERE rfq_id=? AND vendor_id=?")
        ->execute([$rfqId,$vendorId]);
    $pdo->prepare('UPDATE rfq_vendor_portal_tokens SET used_at=NOW() WHERE rfq_id=? AND vendor_id=? AND used_at IS NULL')
        ->execute([$rfqId,$vendorId]);
    return $quoteId;
}

function save_procurement_quote(PDO $pdo, int $rfqId, int $vendorId, array $input, ?string $tokenHash=null): void
{
    $portal=$tokenHash!==null;
    $pdo->beginTransaction();
    try {
        $rfq=lock_procurement_rfq($pdo,$rfqId);
        if (!rfq_accepts_responses($rfq,date('Y-m-d'))) {
            throw new DomainException('The submission deadline has passed or the request is closed.');
        }
        if ($rfq['is_tender'] && !$portal) {
            throw new DomainException('Tender bids must be submitted by the invited supplier through its private link.');
        }
        lock_invited_procurement_vendor($pdo,$rfqId,$vendorId);
        if ($portal) {
            $query=$pdo->prepare('SELECT token_hash,expires_at,used_at FROM rfq_vendor_portal_tokens
                                  WHERE rfq_id=? AND vendor_id=? FOR UPDATE');
            $query->execute([$rfqId,$vendorId]);
            $token=$query->fetch();
            if (!$token || $token['used_at']!==null || !hash_equals($token['token_hash'],$tokenHash)
                || strtotime($token['expires_at'])<time()) {
                throw new DomainException('This supplier invitation has expired or was replaced.');
            }
        }

        $items=$pdo->prepare('SELECT id FROM requisition_items WHERE requisition_id=? ORDER BY line_number');
        $items->execute([$rfq['requisition_id']]);
        [$fields,$lines]=procurement_quote_input($input,$items->fetchAll(PDO::FETCH_COLUMN),$portal);
        $submittedBy=$portal ? (int)$rfq['created_by'] : (int)user()['id'];
        $quoteId=insert_procurement_quotation($pdo,$rfqId,$vendorId,$fields,$lines,$submittedBy);

        $details=['rfq_id'=>$rfqId,'vendor_id'=>$vendorId];
        if ($portal) {
            $pdo->prepare("INSERT INTO audit_logs(office_id,action,entity_type,entity_id,details_json)
                VALUES(?,'supplier_portal_submit','supplier_quotation',?,?)")
                ->execute([$rfq['office_id'],$quoteId,json_encode($details,JSON_THROW_ON_ERROR)]);
        } else {
            audit($pdo,'capture','supplier_quotation',$quoteId,$details);
        }
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $error;
    }
}

function open_procurement_tender(PDO $pdo, int $rfqId): void
{
    $pdo->beginTransaction();
    try {
        $rfq=lock_procurement_rfq($pdo,$rfqId);
        if (!rfq_can_open_tender($rfq,date('Y-m-d'))) {
            throw new DomainException('A different Procurement approver can open the tender after the response deadline.');
        }
        $pdo->prepare("UPDATE rfqs SET status='closed',opened_by=?,opened_at=NOW() WHERE id=?")
            ->execute([(int)user()['id'],$rfqId]);
        $count=$pdo->prepare('SELECT COUNT(*) FROM supplier_quotations WHERE rfq_id=?');
        $count->execute([$rfqId]);
        audit($pdo,'open_tender','rfq',$rfqId,['bid_count'=>(int)$count->fetchColumn(),'deadline'=>$rfq['response_due_date']]);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $error;
    }
}

function procurement_comparison(PDO $pdo, int $rfqId, string $today): array
{
    $query=$pdo->prepare("SELECT q.*,v.name AS vendor_name,t.subtotal,t.tax,t.subtotal+t.tax AS total,
                                 CASE WHEN v.blacklisted=1 THEN 'Blacklisted vendor'
                                      WHEN v.active=0 THEN 'Inactive vendor'
                                      WHEN q.status='withdrawn' THEN 'Withdrawn quotation'
                                      WHEN q.valid_until<? THEN 'Expired quotation'
                                      ELSE NULL END AS ineligible_reason
                          FROM supplier_quotations q JOIN vendors v ON v.id=q.vendor_id
                          JOIN (
                              SELECT qi.quotation_id,SUM(qi.unit_price*ri.quantity) AS subtotal,
                                     SUM(ROUND(qi.unit_price*ri.quantity*qi.gst_rate/100,2)) AS tax
                              FROM supplier_quotations s JOIN supplier_quotation_items qi ON qi.quotation_id=s.id
                              JOIN requisition_items ri ON ri.id=qi.requisition_item_id
                              WHERE s.rfq_id=? GROUP BY qi.quotation_id
                          ) t ON t.quotation_id=q.id WHERE q.rfq_id=? ORDER BY total,q.id");
    $query->execute([$today,$rfqId,$rfqId]);
    return $query->fetchAll();
}

function select_procurement_quotation(PDO $pdo, int $rfqId, int $quoteId, string $reason): void
{
    $pdo->beginTransaction();
    try {
        $rfq=lock_procurement_rfq($pdo,$rfqId);
        if (!rfq_can_award($rfq)) {
            $message=$rfq['is_tender']
                ? 'Tender awards require an opened tender and an approver other than the issuer.'
                : 'This RFQ is closed to further awards.';
            throw new DomainException($message);
        }
        // Keep eligibility and the comparative statement stable until the award commits.
        $query=$pdo->prepare('SELECT v.id FROM rfq_vendors i JOIN vendors v ON v.id=i.vendor_id
                              WHERE i.rfq_id=? ORDER BY v.id FOR UPDATE');
        $query->execute([$rfqId]);
        $query->fetchAll(PDO::FETCH_COLUMN);
        $ranked=array_values(array_filter(procurement_comparison($pdo,$rfqId,date('Y-m-d')),
            static fn(array $quote): bool=>$quote['status']==='submitted' && $quote['ineligible_reason']===null));
        $totals=array_column($ranked,'total','id');
        if (!isset($totals[$quoteId])) {
            throw new DomainException('Select a currently eligible, valid quotation for this request.');
        }

        $query=$pdo->prepare('SELECT r.estimated_amount>p.competitive_threshold AS competitive,p.minimum_quotes
                              FROM requisitions r CROSS JOIN procurement_rules p WHERE r.id=? AND p.id=1');
        $query->execute([$rfq['requisition_id']]);
        $policy=$query->fetch();
        if (!$policy) { throw new DomainException('Procurement competition rules are unavailable.'); }
        if ($policy['competitive'] && count($ranked)<(int)$policy['minimum_quotes']) {
            throw new DomainException('The configured competition rule requires more eligible quotations before award.');
        }

        $lowestId=(int)$ranked[0]['id'];
        if ($quoteId!==$lowestId && $reason==='') {
            throw new DomainException('Give a written justification when selecting a quotation other than the lowest eligible offer.');
        }
        $pdo->prepare("UPDATE supplier_quotations SET status=IF(id=?,'selected','not_selected')
                       WHERE rfq_id=? AND status='submitted'")->execute([$quoteId,$rfqId]);
        $pdo->prepare("UPDATE rfqs SET status='awarded' WHERE id=?")->execute([$rfqId]);
        audit($pdo,'award','supplier_quotation',$quoteId,[
            'rfq_id'=>$rfqId,'lowest_quote_id'=>$lowestId,'eligible_quote_count'=>count($ranked),
            'lowest_quote_total'=>$totals[$lowestId],'selected_quote_total'=>$totals[$quoteId],'justification'=>$reason ?: null,
        ]);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        throw $error;
    }
}
