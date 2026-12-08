# Inventory development log

## 2 December 2026 — Inventory controls and batch tracking

Implemented:

- Stock adjustments require a reason and independent inventory approval. Approved changes update the stock balance and ledger atomically; negative stock is blocked.
- Physical counts save a book quantity snapshot and counted quantity. Approval is blocked if stock changed after the count was submitted.
- Office-to-office transfers follow request, independent approval, dispatch and destination receipt. Source stock decreases on dispatch; destination stock increases on receipt. Shortages need an explanation.
- Opening balances are one-time entries. Later corrections use the approval workflow.
- Accepted GRN quantities require a supplier batch number and receipt date.
- The inventory ledger helper keeps batch quantities aligned as receipts, sales, adjustments, counts and transfer dispatch/receipt movements post. Outbound movements consume FIFO batches; transfer receipts carry the dispatched batch identifiers and original receipt dates.
- The batch aging report shows 0–30, 31–90, 91–180 and 181+ day buckets, and separately identifies legacy stock that has no trustworthy receipt date.
- Inventory workflows and reports apply office and regional scope.

Remaining Inventory SRS work:

- Physical warehouse/bin locations and multi-location stock transfers; current location boundary is office-level.
- Quality inspection and batch holds are available for PO receipts. The inspection history supports defect photos. Inspection for legacy direct receipts and outgoing inspection remain pending.
- Multi-product transfer manifests, count sessions, cycle-count schedules, alerts and formal variance sign-off.
- Historical aging reconstruction for old stock; current opening balances without lot dates appear as unaged legacy.
- UAT, accounting reconciliation and operational sign-off.

## 3 December 2026 — Inventory reconciliation

- Added a read-only, office-scoped report that compares on-hand stock balances with summed batch quantities by office and product. It surfaces variances even when one side has no recorded balance.
- Accounting ledger reconciliation and business sign-off remain pending.

- Added the Inventory Accuracy Dashboard (Volume 18 REP-INV-008) using approved physical counts grouped by office and filtered by approval date. Accuracy is the share of count lines that matched the recorded book quantity. The dashboard applies the 99% target in BR-INV-GOV-002.

## 7 December 2026 — Inventory completion items

- Warehouse and bin locations, multi-product transfers, outgoing and direct-receipt inspections, count scheduling and variance sign-off, and inventory-to-finance reconciliation are available in the app.
- Batch aging and Stock put-away link to Receipt date recovery. An inventory editor can submit documented dates and quantities for one or more portions of an undated batch. A separate approver reviews the request. The workflow preserves office stock and bin totals and keeps uncovered quantities undated. Approval rejects stale snapshots after the batch or its allocation changes.
- Workflow settings includes Cycle count deadline. Choose recipient roles, set the reminder interval and enable notifications. The existing worker can notify the selected roles for counts still scheduled or in progress. Count sign-off has its own alert rule.
- Historical backfill requires receipt or stock records for the quantities still on hand. Finance reconciliation requires the corresponding finance schedule and GL balance. Operational sign-off still requires JCI review and UAT evidence.
