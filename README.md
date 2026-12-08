# JCI Enterprise JDP Platform — XAMPP release

This PHP 8.1+/MySQL application is installed through the browser. See `README_XAMPP.txt` for new-install and update steps. Existing installs should keep `config.php`; application startup applies additive database migrations.

## Implemented modules

- HO, RO, DPC office master and role-assigned user management.
- Vendor register with GSTIN, PAN, MSME/Udyam, bank details, contacts, office scope, active approval state and blacklist flag.
- Customer register with GSTIN/PAN, classification, address, credit terms and risk category.
- Product master with SKU, category, HSN, unit and GST rate.
- Product-linked procurement requests with quantity, required date and justification; maker-checker approve/return.
- RFQ register from approved requisitions; eligible vendor invitations; supplier quote capture with GST, delivery and payment terms; side-by-side comparative statement and quotation selection.
- Draft purchase orders from selected quotations, delegated role value limits, maker-checker approval, release workflow, and order event history.
- Customer sales quotations with multi-product lines, amount and GST estimates, validity dates, independent approval, returns for revision, and printing. Configure Sales approval access for reviewers in Role access.
- Office product stock balance maintenance and sales register with GST-rate calculation, stock deduction, and printable invoice preview.
- Date/office filtered sales, procurement and stock reports with CSV export.
- Admin account creation/edit/disable/password reset, database-verified password recovery, role master entry, role permissions, and audit trail.

See `docs/IMPLEMENTATION_SCOPE.md` for SRS traceability and deferred enterprise capabilities. In particular, current GST calculation does not create a statutory invoice/e-invoice, and stock balance adjustment is a starter capability rather than a controlled GRN workflow.

## XAMPP setup

1. Start Apache and MySQL.
2. Extract `JCI_JDP_XAMPP` under `C:\xampp\htdocs`.
3. Open `http://localhost/JCI_JDP_XAMPP/setup.php`, enter first administrator details and MySQL credentials. For standard XAMPP, MySQL user is `root` with a blank password.
4. Sign in at `http://localhost/JCI_JDP_XAMPP/`.

Password recovery uses a single-use, six-digit email code valid for 10 minutes. Configure the sender in the local SMTP settings. UAT environments without SMTP can use demo sign-in details or an administrator reset through User Management.

## Customer and vendor onboarding

- Open the onboarding register from Customer or Vendor Master. Drafts move through submission, verification, approval, and activation. Verification and approval require separate users with the module approval permission and neither can be the maker.
- New retail registrations from Sales create inactive drafts. Complete the PAN and onboarding in Customer Master before using them in invoices. Existing active records remain available until a change to identity, banking, office, or credit details requires renewed review.
- View field changes and review actions in the onboarding history. Customer and vendor queues also appear in the workflow monitor and SLA reports.
- Vendor Compliance stores GST, PAN, MSME, ISO and licence documents. Renewals retain the previous version. The workflow worker issues in-app notices at the applicable milestone within 30 days, within seven days, on the expiry date, and after expiry. A version receives each notice only once per recipient, and renewal closes its notices.
- Vendor Performance defaults to the current calendar quarter and applies the SRS 70% minimum to the weighted price, delivery, quality and RFQ response scores. The initial weights are 25% each. Administrators can adjust them. A rating requires observations for all four criteria. Older awards without enough evidence of a competitive comparison are excluded from the price score.
- Finance records customer payments against existing invoices. Payments can be fully allocated across several invoices for the same customer and office. A separate Finance reviewer can reverse a receipt, restoring its balance and retaining the original allocation trail. Receivables supports an as-of view, aging buckets, and CSV export.
- New invoices store their due date using the credit terms at issue. Older invoices keep an unrecorded due date. Reconcile historical payments before relying on outstanding balances for credit decisions.
- Tender controls and order-time credit blocking are separate development items.

## Sales delivery and accounting

Open **Sales orders** to record delivery against a dispatched or invoiced order. Enter the actual delivery date, recipient and proof reference. An optional PDF, JPG or PNG is available to users who can view the order.

Open **Receivables → Sales GL export** to set the office's approved GL account mappings and create a journal CSV for a posting date range. Exports cover invoices, return credits, receipts, refunds, write-offs and applicable reversals. Credit allocations within the same office and customer remain in the receivables subledger. Finance should align the export dates with the accounting system's cutoff and review the tax account mappings before importing.

Download the result CSV template from an export and upload the accounting results with their import reference. JDP compares the posted debit and credit totals and records matches, rejections and differences. Use the original journal identifier when correcting an accounting posting.

GST invoice preparation exports the B2B invoice payload for an authorized IRP. JCI must configure the registered seller profile and arrange IRP access for live IRN issuance and e-way bill testing.

## Supplier email queue

The RFQ screen queues invitations per supplier. Releasing or cancelling a released purchase order queues its supplier notice with the order change. The existing Windows workflow task checks the queue every five minutes while its Windows account is signed in. A temporary SMTP failure is retried up to four times after the first attempt. A procurement user can requeue failed invitations, and an authorized manager can requeue a failed PO notice from the order. **Sent to mail server** means the server accepted the message.

Use the existing SMTP settings and set `procurement_supplier_url` in local `config.php` to the supplier-facing JDP URL, including its subdirectory if applicable. The queue uses `base_url` when this setting is empty. For RFQ and PO release links, a loopback URL leaves the message in **Failed** until the URL is corrected and the message is requeued.

## Workflow automation, reporting, and audit controls

- **Workflow settings** configures approval roles for the supported procurement, quotation, inventory, and incoming inspection stages. Existing office, assignment, and value checks still apply. Set an SLA and escalation interval in hours, choose up to four recipient roles, and enable in-app alerts for each workflow. The monitor uses a 24-hour SLA until a rule is configured.
- The Windows task **JCI JDP Workflow Automation** runs `bin/run_workflow_automation.php` every five minutes while its Windows account is signed in on the local XAMPP host. The worker needs MariaDB to be running. It creates each escalation once per approval cycle and level, and expires ended procurement delegations.
- The **Workflow inbox** shows an individual user's alerts. To enable SMTP copies, configure the existing SMTP account, set `workflow_smtp_enabled` in local configuration, and enable email in Workflow settings. Delivery is retried up to five times. For SMS, configure a Twilio Messaging Service and API key in `workflow_sms`. Enable SMS in Workflow settings. Users opt in with their own number from the Workflow inbox. The worker checks delivery status and retries rate-limited submissions. [Twilio Messaging API](https://www.twilio.com/docs/messaging/api/message-resource)
- **Audit controls** supports scoped searches, CSV export, and a retention policy with a ten-year minimum. `bin/install_audit_guards.php` installs MariaDB guards against ordinary row updates and deletes. The worker copies audit events into an append-only archive with integrity hashes. To export encrypted backups to separate storage, set `audit_backup.directory` to a writable directory outside the web root and set `audit_backup.public_key_file` to an RSA public-key PEM. Store the private key separately. `bin/read_audit_backup.php` verifies and reads an encrypted backup with its private key. Retention review sign-off remains an operations responsibility.
- The **Executive dashboard** provides invoiced sales, period growth, released procurement spend, catalogue-based stock estimates, and pending approvals. Report datasets cover monthly revenue, product sales, inventory balances and aging, stock movements, and procurement spend. Actual inventory valuation, working capital, and receivables depend on finance data.
- **Power BI** uses the read-only `bi-feed` endpoint. Generate or rotate a dedicated password under **Executive dashboard → Power BI access**. The local `power_bi_key` setting remains available for installations that manage credentials outside the app. Connect using Basic authentication with username `powerbi` and the dedicated key as password. The key grants access to all reporting offices. The feed accepts remote connections over HTTPS and local connections via loopback. Never place the key in the query URL or workbook.
- Copy `docs/POWER_BI_QUERY.m` into a Power Query function. Update the endpoint for your installation and call the function with a dataset name, start date, and end date. Supported datasets are `revenue`, `product-sales`, `stock`, `movement`, `procurement`, `quotations`, and `workflow-sla`. The SLA dataset uses the policy in effect when each approval stage started. Power BI Service publishing and scheduled refresh require the organization to configure its workspace and access to the on-premises source. See the [Power Query Web connector documentation](https://learn.microsoft.com/en-us/power-query/connectors/web/web).

## Reporting and operations verification

Open **Executive dashboard → Operations status** as an administrator to check the worker, report schedule, reporting feed, audit guards, encrypted audit backup and SIEM forwarding. Record a reference to each production test, restore drill or signed UAT result from the same page.

- **Procurement reports.** Set `procurement_report_enabled`, `procurement_report_time` in IST and the approved `procurement_report_recipients` in `config.php`. The workflow task checks the schedule every five minutes while its Windows account is signed in. Each recipient receives one report per day, with up to five attempts after mail errors. Run `php bin/send_procurement_report.php --dry-run` to check report row counts.
- **Power BI.** Set the endpoint in `docs/POWER_BI_QUERY.m` to the address reachable by JCI's gateway before publishing. Issue the dedicated feed credential from **Power BI access**. In the JCI workspace, map the semantic model to the gateway data source and verify a successful refresh in its refresh history. [Microsoft scheduled-refresh guide](https://learn.microsoft.com/en-us/power-bi/connect-data/refresh-scheduled-refresh)
- **SIEM.** Set `siem_syslog.enabled`, `host`, `port`, `source` and an approved `ca_file` if the receiver uses a private CA. The worker uses TLS with hostname verification and sends archived event metadata using octet-counted syslog. Configure the collector to deduplicate by `event_id`. Confirm that the collector indexes an event before recording the verification. [RFC 5425](https://datatracker.ietf.org/doc/html/rfc5425)
- **Database recovery.** Use a writable directory outside the web root and an approved RSA keypair. Schedule the backup using an account authorized to read the full database, and use an account authorized to create and remove a temporary database for the drill.

```powershell
C:\xampp\php\php.exe bin/database_recovery.php backup "D:\JDP-Backups\jdp-2026-12-07.jdp-db" "D:\JDP-Keys\public.pem"
C:\xampp\php\php.exe bin/database_recovery.php drill "D:\JDP-Backups\jdp-2026-12-07.jdp-db" "D:\JDP-Keys\private.pem"
```

The drill checks the restored table inventory and MariaDB integrity in a temporary database. The encrypted tool supports SQL dumps up to 64 MiB. Keep the backup, the private key and the matching local configuration in separate protected locations. A production recovery also requires the deployed application files, the matching `app_key`, and restoration of JCI's scheduler and external connections. Retain the drill output and the signed UAT result as verification evidence.
