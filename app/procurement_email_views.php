<?php
declare(strict_types=1);

function render_procurement_email_status(array $message): void
{
    $status=$message['status'] ?? null;
    $attempts=(int)($message['attempts'] ?? 0);
    $label=match ($status) {
        'pending'=>$attempts ? 'Retry scheduled' : 'Queued',
        'sent'=>'Sent to mail server',
        'failed'=>'Failed',
        'skipped'=>'Skipped',
        default=>'No send record',
    };
    $date=$status==='sent' ? $message['sent_at'] : ($message['next_attempt_at'] ?? null);
    $details=$date ? date('d M Y H:i',strtotime($date)).' IST' : '';
    if ($attempts>0) {
        $details.=($details ? ' · ' : '').$attempts.' '.($attempts===1 ? 'attempt' : 'attempts');
    }
    ?><b><?=e($label)?></b>
    <?php if ($details!==''): ?><small><?=e($details)?></small><?php endif; ?>
    <?php if (!empty($message['last_error'])): ?><small><?=e($message['last_error'])?></small><?php endif;
}

function render_procurement_po_emails(array $po,array $messages,?array $ack): void
{
    $revision=(int)$po['revision'];
    $hasCurrentRelease=false;
    foreach ($messages as $message) {
        if ($message['kind']==='po_release' && (int)$message['revision']===$revision) {
            $hasCurrentRelease=true;
            break;
        }
    }
    if (!$hasCurrentRelease && !empty($ack['sent_at'])) {
        $messages[]=['kind'=>'po_release','revision'=>$revision,'status'=>'sent','sent_at'=>$ack['sent_at']];
    }
    if (!$messages && !$ack) {
        return;
    }
    ?><div class="section"><div><h3>Supplier email status</h3></div></div>
    <div class="scroll"><table>
        <thead><tr><th>NOTICE</th><th>REVISION</th><th>STATUS</th><th>ACTION</th></tr></thead>
        <tbody><?php foreach ($messages as $message):
            $release=$message['kind']==='po_release';
            $retry=$message['status']==='failed' && (int)$message['revision']===$revision
                && $po['status']===($release ? 'released' : 'cancelled')
                && can_retry_procurement_po_email($message['kind']);
            ?><tr>
                <td><?=$release ? 'PO release and acknowledgement' : 'PO cancellation'?></td>
                <td><?=e($message['revision'])?></td>
                <td><?php render_procurement_email_status($message); ?></td>
                <td><?php if ($retry): ?>
                    <form method="post" action="<?=e(url('purchase-order?id='.$po['id']))?>">
                        <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                        <input type="hidden" name="po_id" value="<?=e($po['id'])?>">
                        <input type="hidden" name="kind" value="<?=e($message['kind'])?>">
                        <button class="btn btn-light" name="action" value="retry_po_email">Retry email</button>
                    </form>
                <?php endif; ?></td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$messages): ?><tr><td colspan="4">No supplier email send record.</td></tr><?php endif; ?>
        </tbody>
    </table></div><?php
}
