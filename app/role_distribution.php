<?php
declare(strict_types=1);

function role_distribution_assignments(PDO $pdo, ?int $designationId): array
{
    $sql = 'SELECT *
         FROM (
             SELECT d.id AS designation_id, d.name AS designation_name, d.is_active AS designation_active,
                    dep.name AS department_name, o.name AS office_name, COALESCE(ot.name COLLATE utf8mb4_unicode_ci, o.type) AS office_type,
                    r.id AS role_id, r.name AS role_name, r.code AS role_code,
                    SUM(CASE WHEN u.is_active = 1 THEN 1 ELSE 0 END) AS active_count,
                    SUM(CASE WHEN u.is_active = 0 THEN 1 ELSE 0 END) AS disabled_count
             FROM users u
             LEFT JOIN designations d ON d.id = u.designation_id
             LEFT JOIN departments dep ON dep.id = u.department_id
             JOIN offices o ON o.id = u.office_id
             LEFT JOIN office_types ot ON ot.code COLLATE utf8mb4_unicode_ci = o.type
             JOIN roles r ON r.id = u.role_id
             GROUP BY d.id, d.name, d.is_active, dep.id, dep.name, o.id, o.name, o.type, ot.name, r.id, r.name, r.code

             UNION ALL

             SELECT d.id, d.name, d.is_active, NULL, NULL, NULL, NULL, NULL, NULL, 0, 0
             FROM designations d
             WHERE NOT EXISTS (SELECT 1 FROM users u WHERE u.designation_id = d.id)
         ) AS distribution';
    if ($designationId !== null) {
        $sql .= ' WHERE designation_id = :designation_id';
    }
    $sql .= ' ORDER BY CASE WHEN designation_id IS NULL THEN 1 ELSE 0 END,
                        designation_name, department_name, office_type, office_name, role_name, role_id';
    $query = $pdo->prepare($sql);
    $query->execute($designationId === null ? [] : ['designation_id' => $designationId]);
    return $query->fetchAll();
}

function render_role_access_navigation(string $current): void
{
    ?>
    <nav class="sales-workspace-tabs role-access-tabs" aria-label="Role access views">
        <a href="<?=e(url('role-access'))?>"<?=$current === 'permissions' ? ' class="active" aria-current="page"' : ''?>>Module permissions</a>
        <a href="<?=e(url('role-access?view=distribution'))?>"<?=$current === 'distribution' ? ' class="active" aria-current="page"' : ''?>>Role distribution</a>
    </nav>
    <?php
}

function render_role_access_selector(array $roles, array $designations, ?int $roleId, ?int $designationId): void
{
    $selected = match (true) {
        $designationId !== null => 'designation:'.$designationId,
        $roleId !== null => 'role:'.$roleId,
        default => 'distribution',
    };
    ?>
    <form method="get" action="<?=e(url('role-access'))?>" class="role-select">
        <label>Select role or designation
            <select name="selection" onchange="this.form.submit()">
                <optgroup label="Designations">
                    <option value="distribution"<?=$selected === 'distribution' ? ' selected' : ''?>>All designations</option>
                    <?php foreach ($designations as $designation):
                        $value = 'designation:'.$designation['id'];
                        ?>
                        <option value="<?=e($value)?>"<?=$selected === $value ? ' selected' : ''?>><?=e($designation['name'])?><?=!(int) $designation['is_active'] ? ' (inactive)' : ''?></option>
                    <?php endforeach; ?>
                </optgroup>
                <optgroup label="Application roles">
                    <?php foreach ($roles as $role):
                        $value = 'role:'.$role['id'];
                        ?>
                        <option value="<?=e($value)?>"<?=$selected === $value ? ' selected' : ''?>><?=e($role['name'])?></option>
                    <?php endforeach; ?>
                </optgroup>
            </select>
        </label>
        <noscript><button class="btn" type="submit">View selection</button></noscript>
    </form>
    <?php
}


function render_role_distribution(array $assignments, array $roles, array $designations, ?int $designationId): void
{
    $rolesByCode = array_column($roles, null, 'code');
    $guide = [
        ['Director / delegated senior approving authority', 'Head Office', 'DIRECTOR',
            'Decide escalated procurement, sales order, credit and write-off cases at the assigned approval tier.'],
        ['Head Office Manager', 'Head Office', 'HO_MANAGER',
            'Oversee Head Office operations and review procurement and master data within configured authority.'],
        ['Regional Office Manager', 'Regional Office', 'RO_MANAGER',
            'Manage regional operations and review requests for the region and its reporting units within configured authority.'],
        ['DPC In-Charge / JDP Shop In-Charge', 'DPC or JDP Shop', 'DPC_OFFICER',
            'Record local requisitions, stock and sales. Review another user’s request only where the workflow and approval limit allow it.'],
        ['Procurement Head', 'Head Office', 'PROCUREMENT_HEAD',
            'Oversee procurement and supplier decisions. Review purchase orders within the configured approval limit.'],
        ['Tender Coordinator', 'Procurement office', 'TENDER_COORDINATOR',
            'Coordinate tenders and supplier responses. Route award decisions to the assigned approver.'],
        ['Designated requisition approver', 'Assigned office or region', 'APPROVER',
            'Review requisitions routed to the post within scope. The requester and approver are separate users.'],
        ['Quality Control Officer / Inspector', 'Assigned receiving or dispatch office', 'QC_OFFICER',
            'Inspect incoming, direct or outgoing goods and record acceptance, hold or rejection under the quality workflow.'],
        ['Sales Manager', 'Assigned sales office or region', 'SALES_MANAGER',
            'Review sales orders at the manager approval tier within the assigned scope.'],
        ['Head of Sales', 'Head Office', 'SALES_HEAD',
            'Review escalated sales orders at the head-of-sales approval tier.'],
        ['Accounts Officer / Assistant Manager, Finance (entry)', 'Assigned finance office', 'FINANCE_OFFICER',
            'Record receivables and prepare credit-limit or write-off requests for an independent decision.'],
        ['Finance Manager / designated finance approver', 'Assigned finance office or region', 'FINANCE_MANAGER',
            'Review finance transactions and decide credit or write-off requests at the configured manager tier.'],
        ['Head of Finance', 'Head Office', 'FINANCE_HEAD',
            'Decide escalated credit and write-off requests at the configured finance-head tier.'],
        ['Internal Auditor', 'Assigned audit scope', 'AUDITOR',
            'Review reports and audit trails within scope.'],
        ['System Administrator', 'Central system administration', 'ADMIN',
            'Manage accounts, role permissions and system configuration. Assign this role to designated system administrators.'],
    ];

    layout('Role distribution', function () use ($assignments, $roles, $rolesByCode, $designations, $designationId, $guide) {
        render_role_access_navigation('distribution');
        render_role_access_selector($roles, $designations, null, $designationId);
        ?>
        <section class="card" aria-labelledby="assigned-role-heading">
            <div class="section">
                <div>
                    <h3 id="assigned-role-heading">Assigned roles by designation</h3>
                    <p><?php if ($designationId !== null): ?>Account counts for <?=e($designations[$designationId]['name'])?> by department, assigned office and role.<?php else: ?>Account counts by designation, department, assigned office and application role.<?php endif; ?></p>
                </div>
                <a class="btn btn-light" href="<?=e(url('users'))?>">User management</a>
            </div>
            <div class="scroll" role="region" aria-labelledby="assigned-role-heading" tabindex="0">
                <table class="role-distribution-table">
                    <thead><tr>
                        <th scope="col">Designation / post</th>
                        <th scope="col">Department</th>
                        <th scope="col">Office</th>
                        <th scope="col">Assigned role</th>
                        <th scope="col" class="role-account-count">Active accounts</th>
                        <th scope="col" class="role-account-count">Disabled accounts</th>
                    </tr></thead>
                    <tbody>
                        <?php foreach ($assignments as $row): ?>
                            <tr>
                                <th scope="row">
                                    <?=e($row['designation_name'] ?? 'Designation unspecified')?>
                                    <?php if ($row['designation_id'] !== null && !(int) $row['designation_active']): ?>
                                        <small>Inactive designation</small>
                                    <?php endif; ?>
                                </th>
                                <td><?=e($row['department_name'] ?? ($row['role_id'] === null ? '—' : 'Unspecified'))?></td>
                                <td>
                                    <?=e($row['office_name'] ?? '—')?>
                                    <?php if ($row['office_type'] !== null): ?><small><?=e($row['office_type'])?></small><?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($row['role_id'] !== null): ?>
                                        <a href="<?=e(url('role-access?role_id='.(int) $row['role_id']))?>"><?=e($row['role_name'])?></a>
                                        <small><?=e($row['role_code'])?></small>
                                    <?php else: ?>
                                        No accounts assigned
                                    <?php endif; ?>
                                </td>
                                <td class="role-account-count"><?=number_format((int) $row['active_count'])?></td>
                                <td class="role-account-count"><?=number_format((int) $row['disabled_count'])?></td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$assignments): ?>
                            <tr><td class="empty" colspan="6">No designations or account assignments found.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="card" aria-labelledby="role-guide-heading">
            <div class="section">
                <div>
                    <h3 id="role-guide-heading">Recommended roles by post</h3>
                    <p>Choose a role based on assigned duties, department and office scope. Approval follows the configured workflow and limits.</p>
                </div>
            </div>
            <div class="scroll" role="region" aria-labelledby="role-guide-heading" tabindex="0">
                <table class="role-distribution-table">
                    <thead><tr>
                        <th scope="col">Post or responsibility</th>
                        <th scope="col">Typical assignment</th>
                        <th scope="col">Application role</th>
                        <th scope="col">Duties and approval responsibility</th>
                    </tr></thead>
                    <tbody>
                        <?php foreach ($guide as [$post, $office, $code, $duties]):
                            $role = $rolesByCode[$code] ?? null;
                            ?>
                            <tr>
                                <th scope="row"><?=e($post)?></th>
                                <td><?=e($office)?></td>
                                <td>
                                    <?php if ($role): ?>
                                        <a href="<?=e(url('role-access?role_id='.(int) $role['id']))?>"><?=e($role['name'])?></a>
                                        <small><?=e($code)?></small>
                                    <?php else: ?>
                                        <?=e($code)?>
                                        <small>Role unavailable</small>
                                    <?php endif; ?>
                                </td>
                                <td><?=e($duties)?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
        <?php
    });
}
