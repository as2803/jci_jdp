<?php
const GST_RATE_MAX = 40;

function gst_rate_within_limit(mixed $rate): bool
{
    return is_numeric($rate) && (float)$rate>=0 && (float)$rate<=GST_RATE_MAX;
}

function e($v):string{return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function url($p=''):string{global $config;return rtrim($config['base_url'],'/').'/'.ltrim($p,'/');}
function go($p):never{header('Location:'.url($p));exit;}
function csrf():string{if(empty($_SESSION['_csrf']))$_SESSION['_csrf']=bin2hex(random_bytes(32));return $_SESSION['_csrf'];}
function verify_csrf():void{if(!hash_equals(csrf(),(string)($_POST['_csrf']??''))){http_response_code(419);exit('Session expired. Reload and try again.');}}
function user(){return $_SESSION['user']??null;}
function auth():void{if(!user())go('login');}
function can(...$roles):bool{return user()&&in_array(user()['role_code'],$roles,true);}
function can_access(string $module,string $action='view'):bool{if(!user())return false;if(user()['role_code']==='ADMIN')return true;static $cache=[];$key=user()['role_id'].':'.$module;if(!array_key_exists($key,$cache)){global $pdo;$q=$pdo->prepare('SELECT can_view,can_create,can_edit,can_approve FROM role_permissions WHERE role_id=? AND module_code=?');$q->execute([user()['role_id'],$module]);$cache[$key]=$q->fetch()?:['can_view'=>0,'can_create'=>0,'can_edit'=>0,'can_approve'=>0];}$column=['view'=>'can_view','create'=>'can_create','edit'=>'can_edit','approve'=>'can_approve'][$action]??'can_view';return (bool)$cache[$key][$column];}
function require_access(string $module,string $action='view'):void{auth();if(!can_access($module,$action)){http_response_code(403);exit('Your role does not have permission to access this module or action.');}}
function role(...$roles):void{auth();if(!can(...$roles)){http_response_code(403);exit('Permission denied.');}$path=trim(parse_url($_SERVER['REQUEST_URI']??'/',PHP_URL_PATH)??'/','/');$base=trim((string)(parse_url(url(),PHP_URL_PATH)??''),'/');if($base&&str_starts_with($path,$base))$path=trim(substr($path,strlen($base)),'/');$module=match(true){$path===''||$path==='dashboard'=>'dashboard',str_starts_with($path,'requisitions')=>'procurement',in_array($path,['vendors','customers','products','offices','inventory','sales','sales-history','reports','users','audit','role-access','role-master'],true)=>['role-access'=>'role_access','role-master'=>'role_master','sales-history'=>'sales'][$path]??$path,str_starts_with($path,'invoice')=>'sales',default=>null};if($module){$action='view';if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'){$action=match($module){'procurement'=>str_contains($path,'new')?'create':'approve','sales'=>'create','inventory'=>'edit','role_access'=>'edit','role_master'=>isset($_POST['id'])&&(int)$_POST['id']>0?'edit':'create',default=>isset($_GET['edit'])||isset($_POST['id'])?'edit':'create'};}require_access($module,$action);}}
function flash($s,$t='success'):void{$_SESSION['_flash']=[$s,$t];}
function audit($db,$action,$entity,$id,$details=[]):void{$q=$db->prepare('INSERT INTO audit_logs(user_id,office_id,action,entity_type,entity_id,details_json,ip_address) VALUES(?,?,?,?,?,?,?)');$q->execute([user()['id']??null,user()['office_id']??null,$action,$entity,$id,json_encode($details),$_SERVER['REMOTE_ADDR']??null]);}
function consume_inventory_bin_balances(PDO $pdo, int $batchId, float $batchQuantity, float $quantityOut): void
{
    $query=$pdo->prepare('SELECT bin_id,quantity_on_hand FROM inventory_bin_balances
        WHERE batch_id=? AND quantity_on_hand>0 ORDER BY bin_id FOR UPDATE');
    $query->execute([$batchId]);
    $bins=$query->fetchAll();
    $assigned=round(array_sum(array_column($bins,'quantity_on_hand')),3);
    if ($assigned>$batchQuantity) {
        throw new RuntimeException('Bin balances exceed the batch total. Reconcile stock before issuing this batch.');
    }
    // Issue unassigned stock first within a batch, then issue from bins in stable order.
    $remaining=round($quantityOut-($batchQuantity-$assigned),3);
    $update=$pdo->prepare('UPDATE inventory_bin_balances SET quantity_on_hand=quantity_on_hand-? WHERE batch_id=? AND bin_id=?');
    foreach ($bins as $bin) {
        if ($remaining<=0) { break; }
        $take=min($remaining,(float)$bin['quantity_on_hand']);
        $update->execute([$take,$batchId,$bin['bin_id']]);
        $remaining=round($remaining-$take,3);
    }
}

function record_inventory_batch_movement(PDO $pdo,int $productId,int $officeId,float $quantityIn,float $quantityOut,string $sourceType,?int $sourceId,?int $userId,?string $batchNumber=null,?string $receivedOn=null,?int $binId=null):void
{
    $balanceQ=$pdo->prepare('SELECT quantity FROM product_stock WHERE product_id=? AND office_id=? FOR UPDATE');$balanceQ->execute([$productId,$officeId]);$balanceAfter=(float)$balanceQ->fetchColumn();$before=round($balanceAfter-$quantityIn+$quantityOut,3);
    $sumQ=$pdo->prepare('SELECT quantity_on_hand FROM inventory_batches WHERE product_id=? AND office_id=? ORDER BY id FOR UPDATE');$sumQ->execute([$productId,$officeId]);$batchTotal=round(array_sum($sumQ->fetchAll(PDO::FETCH_COLUMN)),3);
    if($batchTotal>$before+0.0005)throw new RuntimeException('Batch quantities exceed the stock balance; reconcile inventory before posting this movement.');
    $legacyGap=round($before-$batchTotal,3);
    if($legacyGap>0){$legacy='LEGACY-'.$productId.'-'.$officeId;$pdo->prepare("INSERT INTO inventory_batches(product_id,office_id,batch_number,received_on,quantity_on_hand) VALUES(?,?,?,NULL,?) ON DUPLICATE KEY UPDATE quantity_on_hand=quantity_on_hand+VALUES(quantity_on_hand)")->execute([$productId,$officeId,$legacy,$legacyGap]);$batchQ=$pdo->prepare('SELECT id FROM inventory_batches WHERE product_id=? AND office_id=? AND batch_number=?');$batchQ->execute([$productId,$officeId,$legacy]);$batchId=(int)$batchQ->fetchColumn();$pdo->prepare("INSERT INTO inventory_batch_movements(batch_id,quantity_in,quantity_out,source_type,source_id,created_by) VALUES(?, ?,0,'legacy_reconciliation',NULL,?)")->execute([$batchId,$legacyGap,$userId]);}
    if ($quantityOut>0) {
        $remaining=round($quantityOut,3);
        $order=' ORDER BY b.received_on IS NOT NULL,b.received_on,b.id FOR UPDATE';
        if ($binId===null) {
            $query=$pdo->prepare('SELECT b.id,b.quantity_on_hand,b.quantity_on_hand AS available
                FROM inventory_batches b WHERE b.product_id=? AND b.office_id=? AND b.quantity_on_hand>0'.$order);
            $query->execute([$productId,$officeId]);
        } else {
            $query=$pdo->prepare('SELECT b.id,b.quantity_on_hand,s.quantity_on_hand AS available
                FROM inventory_batches b JOIN inventory_bin_balances s ON s.batch_id=b.id
                WHERE b.product_id=? AND b.office_id=? AND s.bin_id=? AND s.quantity_on_hand>0'.$order);
            $query->execute([$productId,$officeId,$binId]);
        }
        $batches=$query->fetchAll();
        $debitBatch=$pdo->prepare('UPDATE inventory_batches SET quantity_on_hand=quantity_on_hand-? WHERE id=?');
        $debitBin=$pdo->prepare('UPDATE inventory_bin_balances SET quantity_on_hand=quantity_on_hand-? WHERE batch_id=? AND bin_id=?');
        $record=$pdo->prepare('INSERT INTO inventory_batch_movements(batch_id,quantity_in,quantity_out,source_type,source_id,created_by)
            VALUES(?,0,?,?,?,?)');
        foreach ($batches as $lot) {
            if ($remaining<=0) { break; }
            if ((float)$lot['available']>(float)$lot['quantity_on_hand']) {
                throw new DomainException('Bin stock exceeds the batch balance. Reconcile the batch before dispatch.');
            }
            $take=min($remaining,(float)$lot['available']);
            if ($binId===null) {
                consume_inventory_bin_balances($pdo,(int)$lot['id'],(float)$lot['quantity_on_hand'],$take);
            } else {
                $debitBin->execute([$take,$lot['id'],$binId]);
            }
            $debitBatch->execute([$take,$lot['id']]);
            $record->execute([$lot['id'],$take,$sourceType,$sourceId,$userId]);
            $remaining=round($remaining-$take,3);
        }
        if ($remaining>0) {
            throw new DomainException($binId===null ? 'Available batch stock is below the stock ledger quantity.'
                : 'The selected source bin does not have enough stock for this product.');
        }
        return;
    }
    if($quantityIn<=0)return;
    $allocations=[];
    if (in_array($sourceType,['transfer_receive','transfer_item_receive'],true) && $sourceId!==null) {
        $dispatchType=$sourceType==='transfer_item_receive' ? 'transfer_item_dispatch' : 'transfer_dispatch';
        $query=$pdo->prepare('SELECT b.batch_number,b.received_on,m.quantity_out
            FROM inventory_batch_movements m JOIN inventory_batches b ON b.id=m.batch_id
            WHERE m.source_type=? AND m.source_id=? AND b.product_id=? AND m.quantity_out>0 ORDER BY m.id');
        $query->execute([$dispatchType,$sourceId,$productId]);
        $left=round($quantityIn,3);
        foreach ($query as $row) {
            if ($left<=0) { break; }
            $take=min($left,(float)$row['quantity_out']);
            $allocations[]=['number'=>$row['batch_number'],'date'=>$row['received_on'],'qty'=>$take];
            $left=round($left-$take,3);
        }
        if ($left>0) {
            if ($sourceType==='transfer_item_receive') {
                throw new DomainException('The dispatch batch history does not cover the quantity received.');
            }
            $allocations[]=['number'=>'TRANSFER-'.$sourceId,'date'=>date('Y-m-d'),'qty'=>$left];
        }
    }
    if(!$allocations){if($sourceType==='goods_receipt_line'&&$sourceId!==null){$q=$pdo->prepare('SELECT i.batch_number,g.received_on FROM goods_receipt_items i JOIN goods_receipts g ON g.id=i.goods_receipt_id WHERE i.id=?');$q->execute([$sourceId]);$row=$q->fetch();$batchNumber=$batchNumber??(string)($row['batch_number']??'');$receivedOn=$receivedOn??($row['received_on']??null);}if(!$batchNumber)$batchNumber=strtoupper(substr(preg_replace('/[^A-Za-z0-9-]/','-',($sourceType?:'LOT').'-'.($sourceId??'MANUAL')),0,80));$allocations[]=['number'=>$batchNumber,'date'=>$receivedOn,'qty'=>$quantityIn];}
    foreach($allocations as $lot){$pdo->prepare('INSERT INTO inventory_batches(product_id,office_id,batch_number,received_on,quantity_on_hand) VALUES(?,?,?,?,?) ON DUPLICATE KEY UPDATE quantity_on_hand=quantity_on_hand+VALUES(quantity_on_hand),received_on=COALESCE(received_on,VALUES(received_on))')->execute([$productId,$officeId,$lot['number'],$lot['date'],$lot['qty']]);$q=$pdo->prepare('SELECT id FROM inventory_batches WHERE product_id=? AND office_id=? AND batch_number=?');$q->execute([$productId,$officeId,$lot['number']]);$batchId=(int)$q->fetchColumn();if($binId!==null){$pdo->prepare('INSERT INTO inventory_bin_balances(batch_id,bin_id,quantity_on_hand) VALUES(?,?,?) ON DUPLICATE KEY UPDATE quantity_on_hand=quantity_on_hand+VALUES(quantity_on_hand)')->execute([$batchId,$binId,$lot['qty']]);}$pdo->prepare('INSERT INTO inventory_batch_movements(batch_id,quantity_in,quantity_out,source_type,source_id,created_by) VALUES(?,?,0,?,?,?)')->execute([$batchId,$lot['qty'],$sourceType,$sourceId,$userId]);}
}
function record_stock_movement(PDO $pdo,int $productId,int $officeId,float $quantityIn,float $quantityOut,string $movementType,string $sourceType,?int $sourceId,?int $userId,?string $batchNumber=null,?string $receivedOn=null,?int $binId=null):void{$q=$pdo->prepare('SELECT quantity FROM product_stock WHERE product_id=? AND office_id=? FOR UPDATE');$q->execute([$productId,$officeId]);$balance=$q->fetchColumn();if($balance===false)throw new RuntimeException('Stock balance is missing for this movement.');$q=$pdo->prepare('INSERT INTO stock_movements(product_id,office_id,movement_type,quantity_in,quantity_out,balance_after,source_type,source_id,created_by) VALUES(?,?,?,?,?,?,?,?,?)');$q->execute([$productId,$officeId,$movementType,$quantityIn,$quantityOut,$balance,$sourceType,$sourceId,$userId]);record_inventory_batch_movement($pdo,$productId,$officeId,$quantityIn,$quantityOut,$sourceType,$sourceId,$userId,$batchNumber,$receivedOn,$binId);}
function nav_active(string $target):string{$path=trim(parse_url($_SERVER['REQUEST_URI']??'/',PHP_URL_PATH)??'/','/');$base=trim((string)(parse_url(url(),PHP_URL_PATH)??''),'/');if($base&&str_starts_with($path,$base))$path=trim(substr($path,strlen($base)),'/');$path=$path?:'dashboard';if($target==='')$target='dashboard';return ($path===$target||($target!==''&&str_starts_with($path,$target.'/')))?'active':'';}
function scope():array{$u=user();$all=in_array($u['role_code'],['ADMIN','HO_MANAGER','PROCUREMENT_HEAD','DIRECTOR'],true);$regional=($u['office_type']??'')==='RO';return [$all||$regional?null:(int)$u['office_id'],$all?null:(int)$u['region_id']];}
function page_head(string $title):void
{
    ?>
    <!doctype html>
    <html lang="en">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title><?=e($title)?> · JCI JDP</title>
        <link rel="stylesheet" href="<?=e(url('assets/app.css?v=20261202-sidebar-drawer'))?>">
        <link rel="stylesheet" href="<?=e(url('assets/workspace.css?v=20261208-back-buttons'))?>">
    </head>
    <?php
}

function workspace_nav_link(string $target, string $icon, string $label):void
{
    $active = nav_active($target) === 'active';
    ?>
    <a href="<?=e(url($target))?>"<?=$active ? ' class="active" aria-current="true"' : ''?>>
        <span class="workspace-nav-icon" aria-hidden="true"><?=e($icon)?></span>
        <span><?=e($label)?></span>
    </a>
    <?php
}

function workspace_nav_groups():array
{
    $procurement = can_access('procurement');
    $quality = can_access('quality');
    $inventory = can_access('inventory');
    $sales = can_access('sales');
    $finance = can_access('finance');
    $reports = can_access('reports');
    $audit = can_access('audit');
    $writeoffs = can_access('writeoffs');
    $admin = can('ADMIN');
    $officeManager = can('ADMIN', 'HO_MANAGER', 'RO_MANAGER', 'DPC_OFFICER', 'PROCUREMENT_HEAD', 'DIRECTOR');

    return [
        'Procurement & quality' => [
            ['requisitions', '⇄', 'Procurement', $procurement],
            ['rfqs', '↔', 'RFQs and tenders', $procurement],
            ['purchase-orders', '▣', 'Purchase orders', $procurement],
            ['goods-receipts', '⇩', 'Goods receipts', $procurement],
            ['goods-receipts', '✓', 'Incoming inspection', $quality && !$procurement],
            ['inventory-quality', '✓', 'Direct and outgoing quality', $quality],
            ['procurement-delegations', '⇄', 'Delegations', $procurement && $officeManager],
            ['procurement-settings', '⚖', 'Approval limits', $procurement && $admin],
        ],
        'Inventory' => [
            ['inventory', '▤', 'Inventory', $inventory],
            ['inventory-transfers', '⇄', 'Warehouse transfers', $inventory],
            ['inventory-cycle-counts', '✓', 'Cycle counts', $inventory],
            ['inventory-verifications', '✓', 'Physical verification', $inventory],
            ['inventory-adjustments', '⚖', 'Stock adjustments', $inventory],
            ['inventory-reconciliation', '▤', 'Stock reconciliation', $inventory],
            ['inventory-aging', '◷', 'Batch aging', $inventory],
            ['inventory-accuracy', '▥', 'Inventory accuracy', $inventory],
            ['inventory-locations', '▦', 'Warehouse locations', $inventory],
        ],
        'Sales' => [
            ['sales-quotations', '▤', 'Sales quotations', $sales],
            ['sales-orders', '▤', 'Sales orders', $sales || can_access('sales_orders')],
            ['sales', '₹', 'New Sale', $sales],
            ['gst-invoices', '▤', 'GST invoice preparation', $sales || $finance],
            ['sales-history', '▤', 'Sales History', $sales],
            ['sales-returns', '⇄', 'Sales returns', $sales || $quality || $finance],
        ],
        'Finance' => [
            ['receivables', '▤', 'Receivables', $finance],
            ['supplier-invoice-matching', '▤', 'Supplier invoices', $finance],
            ['supplier-payables', '▤', 'Supplier payables', $finance],
            ['credit-limit-requests', '▤', 'Credit limit approvals', function_exists('can_view_credit_limit_requests') && can_view_credit_limit_requests()],
            ['writeoffs', '▤', 'Receivable write-offs', $writeoffs],
            ['inventory-finance-reconciliation', '▤', 'Inventory finance reconciliation', $finance],
            ['supplier-gl-export', '▤', 'Supplier GL export', $finance],
        ],
        'Reports & monitoring' => [
            ['reports', '▥', 'Reports', $reports],
            ['enterprise-reports', '▥', 'Executive dashboard', $reports],
            ['procurement-dashboard', '▥', 'Procurement KPIs', $procurement],
            ['procurement-reports', '▥', 'Procurement reports', $procurement],
            ['workflow-monitor', '◷', 'Workflow monitor', function_exists('can_view_workflow') && can_view_workflow()],
        ],
        'Master data' => [
            ['vendors', '♧', 'Vendors', can_access('vendors')],
            ['products', '▧', 'Products', can_access('products')],
            ['product-category-master', '▤', 'Product Category master', can_access('products', 'create') || can_access('products', 'edit')],
            ['customers', '♙', 'Customers', can_access('customers')],
            ['offices', '⌂', 'Office master', can_access('offices')],
            ['organization-master', '⌖', 'Organization & locations', $officeManager],
            ['regional-office-master', '▤', 'Regional Office master', $admin],
            ['dpc-master', '▤', 'DPC details', $admin],
            ['department-master', '▤', 'Department master', $admin],
            ['designation-master', '▤', 'Designation master', $admin],
            ['office-type-master', '▤', 'Office Type master', $admin],
        ],
        'Administration' => [
            ['users', '♙', 'User management', can_access('users')],
            ['role-access', '⚙', 'Role access', can_access('role_access')],
            ['role-master', '☷', 'Role master', can_access('role_master')],
            ['credit-limit-settings', '⚖', 'Credit approval settings', can_access('credit_limit_settings')],
            ['writeoff-settings', '⚖', 'Write-off approval settings', can_access('writeoff_settings') && !$writeoffs],
            ['audit', '◷', 'Audit trail', $audit],
            ['audit-controls', '◷', 'Audit controls', $audit],
        ],
    ];
}


function header_ui($title, ?array $back = null):void
{
    $u = user();
    $f = $_SESSION['_flash'] ?? null;
    unset($_SESSION['_flash']);
    page_head((string) $title);
    if (!$u): ?>
        <body class="account-page">
        <main class="auth" id="main-content">
            <?php if ($f): ?><p class="notice <?=e($f[1])?>"><?=e($f[0])?></p><?php endif; ?>
        <?php return;
    endif; ?>
    <body class="workspace-page">
    <a class="workspace-skip-link" href="#main-content">Skip to content</a>
    <aside id="workspace-sidebar">
        <a class="brand" href="<?=e(url())?>" aria-label="JCI JDP overview">
            <i aria-hidden="true">J</i><b>JCI JDP<small>Enterprise workspace</small></b>
        </a>
        <p class="label">Workspace</p>
        <nav aria-label="Workspace modules">
            <?php workspace_nav_link('', '▦', 'Overview'); ?>
            <?php workspace_nav_link('workflow-inbox', '▤', 'Workflow inbox'); ?>
            <?php foreach (workspace_nav_groups() as $heading => $links):
                $visible = array_filter($links, static fn(array $link):bool => $link[3]);
                if (!$visible) {
                    continue;
                }
                ?>
                <div class="workspace-nav-group" role="group" aria-label="<?=e($heading)?>">
                    <p class="workspace-nav-heading" aria-hidden="true"><?=e($heading)?></p>
                    <?php foreach ($visible as [$target, $icon, $label]):
                        workspace_nav_link($target, $icon, $label);
                    endforeach; ?>
                </div>
            <?php endforeach; ?>
        </nav>
        <div class="secure"><span class="workspace-status-dot" aria-hidden="true"></span><div>Secure workspace<small>Organization data scoped</small></div></div>
    </aside>
    <button class="sidebar-backdrop" type="button" aria-label="Close navigation" tabindex="-1"></button>
    <main class="workspace-main" id="main-content" tabindex="-1">
        <header class="workspace-topbar">
            <button class="sidebar-toggle" type="button" aria-label="Toggle navigation" aria-expanded="false" aria-controls="workspace-sidebar">☰</button>
            <div class="workspace-location"><a href="<?=e(url())?>" aria-label="JCI JDP overview">JCI JDP</a><span aria-hidden="true">/</span><span><?=e($title)?></span></div>
            <details class="workspace-account">
                <summary aria-label="Account menu for <?=e($u['name'])?>">
                    <span class="workspace-avatar" aria-hidden="true"><?=e(mb_strtoupper(mb_substr(trim($u['name']), 0, 1)))?></span>
                    <span class="workspace-account-name"><strong><?=e($u['name'])?></strong><small><?=e($u['office_name'])?> · <?=e($u['role_name'])?></small></span>
                </summary>
                <div class="workspace-account-menu">
                    <div class="workspace-account-context"><strong><?=e($u['name'])?></strong><small><?=e($u['office_name'])?> · <?=e($u['role_name'])?></small></div>
                    <a href="<?=e(url('change-password'))?>">Change password</a>
                    <form method="post" action="<?=e(url('logout'))?>">
                        <input type="hidden" name="_csrf" value="<?=e(csrf())?>">
                        <button type="submit">Sign out</button>
                    </form>
                </div>
            </details>
        </header>
        <section class="content workspace-content" aria-labelledby="workspace-page-title">
            <div class="title workspace-title">
                <div class="title-heading">
                    <?php if ($back !== null): ?>
                        <a class="page-back-link" href="<?=e(url($back[0]))?>"><span aria-hidden="true">←</span><span>Back to <?=e($back[1])?></span></a>
                    <?php endif; ?>
                    <h1 id="workspace-page-title"><?=e($title)?></h1>
                </div>
                <?php if ($title === 'Procurement' && can_access('procurement', 'create')): ?>
                    <a class="btn" href="<?=e(url('requisitions/new'))?>">＋ New requisition</a>
                <?php endif; ?>
            </div>
            <?php if ($f): ?><p class="notice <?=e($f[1])?>"><?=e($f[0])?></p><?php endif; ?>
    <?php
}



function footer_ui():void
{
    $signedIn = (bool) user();
    if ($signedIn): ?>
        </section><footer>JCI ENTERPRISE DIGITAL PLATFORM <span>INTERNAL · <?=date('Y')?></span></footer></main>
    <?php else: ?>
        </main>
    <?php endif; ?>
    <script src="<?=e(url('assets/vendor-master.js?v=20261130-product-measurements'))?>" defer></script>
    <?php if ($signedIn): ?>
        <script src="<?=e(url('assets/sidebar.js?v=20261208-workspace'))?>" defer></script>
    <?php endif; ?>
    </body></html>
<?php
}
function auth_layout(string $title, string $heading, string $description, callable $body): void
{
    layout($title, function () use ($heading,$description,$body) { ?>
        <div class="login-shell"><section class="login-brand"><div class="login-brand-mark">J</div><div class="login-brand-copy"><span>JUTE CORPORATION OF INDIA LIMITED</span><h2>One workspace.<br>Connected operations.</h2><p>Manage procurement, inventory, sales and approvals in one secure place.</p></div><div class="login-brand-footer"><span class="login-status-dot"></span> INTERNAL JCI WORKSPACE</div></section><section class="login">
        <div class="login-heading"><span class="login-eyebrow">JCI ENTERPRISE JDP</span><h1><?=e($heading)?></h1><p><?=e($description)?></p></div>
        <?php $body(); ?>
        <div class="login-authorization">Authorized JCI personnel only</div></section></div>
    <?php });
}

function layout($title, $fn, ?array $back = null):void{header_ui($title, $back);$fn();footer_ui();}
function can_enter_requisition_receiving(array $requisition): bool
{
    return can_access('procurement','view') && can_access('procurement','create')
        && ((int)$requisition['created_by']===(int)user()['id']
            || (int)$requisition['requester_office_id']===(int)user()['office_id']);
}

function requisition_receiving_record(PDO $pdo, int $id, bool $forUpdate=false): array
{
    $sql = 'SELECT r.created_by,r.office_id,r.status,r.receive_date,u.office_id AS requester_office_id
            FROM requisitions r JOIN users u ON u.id=r.created_by WHERE r.id=?';
    $query = $pdo->prepare($sql.($forUpdate ? ' FOR UPDATE' : ''));
    $query->execute([$id]);
    return $query->fetch() ?: [];
}

function req_table($rows, $actions=false): void
{
    global $pdo;
    $returnParams = [];
    if (isset($_GET['page'])) {
        $returnParams['page'] = (int)$_GET['page'];
    }
    if (isset($_GET['q'])) {
        $returnParams['q'] = (string)$_GET['q'];
    }
    $context = $actions && can_access('procurement','approve') ? requisition_approval_context($pdo) : null;
    $viewer = $context['people'][(int)user()['id']] ?? null;
    $canRoute = $viewer && requisition_global_authorities($viewer);
    ?>
    <div class="scroll"><table>
        <thead><tr><th>Requisitions ID</th><th>OFFICE</th><th>REQUESTER</th><th>ESTIMATED VALUE</th><th>Vendor</th>
            <th>STATUS / APPROVER</th><?php if ($actions): ?><th>ACTION</th><?php endif; ?><th>VIEW</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $r):
            $pending = $r['status']==='pending';
            $assignment = $pending && $viewer ? requisition_review_assignment($pdo,$context,$r,(int)$viewer['id']) : null;
            $assigned = $context['people'][(int)($r['approver_id'] ?? 0)] ?? null;
            $canReceive = $actions && $r['status']==='approved' && can_enter_requisition_receiving($r);
            ?>
            <tr>
                <td><b><?=e($r['title'])?></b><small>JDP-<?=e(date('dmy',strtotime($r['created_at'])))?>-<?=str_pad((string)$r['id'],5,'0',STR_PAD_LEFT)?></small></td>
                <td><?=e($r['office_name'])?></td>
                <td><?=e($r['requester'])?></td>
                <td>₹ <?=number_format($r['estimated_amount'],2)?></td>
                <td><?=e($r['vendor_name']??'—')?></td>
                <td><em class="<?=e($r['status'])?>"><?=e(strtoupper($r['status']))?></em>
                    <?php if (!empty($r['approved_by_name'])): ?>
                        <small><?=e($r['status']==='approved'?'Approved':'Returned')?> by <?=e($r['approved_by_name'])?> · <?=e($r['approved_at']?date('d M Y H:i',strtotime($r['approved_at'])):'')?></small>
                    <?php elseif ($pending): ?>
                        <?php if ($r['head_approver_id'] !== null || $r['regional_approver_id'] !== null): ?><small><?=e(requisition_stage((int)$r['approval_level']))?> approval</small><?php endif; ?>
                        <small>Awaiting <?=e($assigned ? requisition_approver_label($assigned) : ($r['assigned_approver_name'] ?? 'authorized approver'))?></small>
                    <?php endif; ?>
                </td>
                <?php if ($actions): ?>
                    <td>
                        <?php if ($assignment): ?>
                            <?php render_requisition_decision((int)$r['id']); ?>
                        <?php endif; ?>
                        <?php if ($pending && $canRoute): ?>
                            <a href="<?=e(url('requisitions/approval-route?id='.(int)$r['id']))?>">Change approval route</a>
                        <?php elseif (!$assignment && !$canReceive): ?>—<?php endif; ?>
                        <?php if ($canReceive): ?>
                            <?php if ($r['receive_date']===null): ?>
                                <a class="btn btn-light requisition-orderrecv-link" href="<?=e(url('requisitions/receive?'.http_build_query(['id'=>$r['id']]+$returnParams)))?>">Order Receiving Details</a>
                            <?php else: ?>
                                <button class="btn btn-light requisition-orderrecv-link" type="button" disabled title="Receipt has been saved">Order Receiving Details</button>
                            <?php endif; ?>
                        <?php endif; ?>
                    </td>
                <?php endif; ?>
                <td><a class="btn btn-light requisition-view-link" href="<?=e(url('requisitions/view?'.http_build_query(['id'=>$r['id']]+$returnParams)))?>">View</a></td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$rows): ?><tr><td colspan="<?=$actions?8:7?>" class="empty">No matching requisitions found.</td></tr><?php endif; ?>
        </tbody>
    </table></div>
    <?php
}
