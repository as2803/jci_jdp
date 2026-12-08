# Procurement development log

This file tracks procurement work added to the project from 2 December 2026 onward.

## 2 December 2026 — RFQ, quotation and purchase order foundation

Implemented:

- Issue one RFQ from an approved purchase requisition and invite active, non-blacklisted vendors.
- Distribute RFQs by email using configured SMTP and expiring, one-use supplier response links; supplier quotations can be submitted through a public token-protected portal and are validated and audited.
- Capture supplier quote reference, quote and validity dates, delivery days, payment terms, evaluation score, item prices and quoted GST rates.
- Compare captured quotations by subtotal, GST and total, and record the selected quotation.
- Rank comparison by total cost, show delivery lead time, payment terms and supplier score, highlight the lowest total, and provide a print view for RFQs.
- Generate one draft purchase order from the selected quotation, with item and tax amounts copied from the offer.
- Seed DPC Officer, Regional Manager, Procurement Head and Director approver roles with the SRS authority bands (₹1 lakh, ₹5 lakh, ₹25 lakh, and above); administrators can change the caps, and routing checks scope and maker-checker separation.
- Submit, approve or return, and release a PO through maker-checker workflow with a recorded event history.
- Export procurement reports for PO register, released vendor spend, RFQ response counts, and requisition aging, with date filters and organization scope.
- Add pending PO aging, annual budget consumption, and a request-estimate variance report with CSV export and office/region scoping.
- Amend a released PO by retaining the prior header and line snapshot, recording a reason, incrementing its revision, and requiring approval again before release.
- Print a purchase order from its detail page with a clean page layout and visible current revision/status.
- Cancel draft/returned purchase orders or withdraw a submitted order with role and creator checks, required reason, event history and audit record. Authorized managers can also cancel approved/released POs; pending supplier acknowledgements are closed and released-order cancellation emails are attempted.
- Enforce the configurable minimum quotation count above the competitive threshold; the initial settings require three valid quotes at any value until JCI sets its threshold.
- Require an audited reason to award a bid above the lowest valid total.
- Configure annual procurement budgets per active office and block PO submission when the budget is missing or the commitment would exceed it.
- Provide a scoped procurement KPI dashboard for pending PRs/POs, released spend, RFQ response rate, and average cycle time.
- Capture the requester's assigned department on each PR and restrict approver selection to the same department or central procurement authority.
- Enforce office scope, active/non-blacklisted vendor checks, assigned approvers, configured monetary limits and separation between PO creator and approver.

Still pending in this procurement slice:


- The SRS delegation lifecycle is implemented with date-bounded requests, independent manager approval, revocation, expiry, audit history, and PO/requisition approval use. PO approvals retain the delegatee's own configured amount cap. The supplied PO matrix maps each value band to one approver; no multi-stage PO approval path is specified.
- The existing workflow task runs the daily procurement digest once its schedule and approved recipients are configured. A CLI dry run validates the four CSVs without sending mail. SMTP delivery still requires a test with an approved recipient.
- Verify supplier RFQ, PO release, and cancellation email delivery with a supplier-facing URL and a test mailbox. The queue now records SMTP acceptance and retries temporary failures.

- Goods receipt (GRN) is implemented for released POs with partial receipt, accepted/rejected quantities, rejection reasons, scoped detail views, audit history, and accepted stock ledger posting. POs with posted receipts are protected from amendment/cancellation to preserve the inventory record. Invoice matching, payment integration, end-to-end procurement testing, and UAT remain pending. The incoming inspection workflow is described below.

The implementation uses a one-RFQ/one-selected-supplier/one-PO path per requisition. Confirm this constraint and the GST treatment with JCI procurement and finance owners before production use.

## 3 December 2026 — Incoming quality inspection

- New purchase-order goods receipts hold batch quantities until an independent user with Quality control approval access records a decision. Accepted batches post to the stock and batch ledgers. Rejected batches free the outstanding PO quantity for replacement. Conditionally accepted batches stay on hold until a final decision.
- Each inspection records the date, inspector, quantity, decision, defect type, severity and comments. A Quality Control Officer role is available in User management. Existing receipt history retains its posted quantities.
- This slice addresses FR-QC-001, FR-QC-004 and VAL-QC-001 for purchase-order receipts. Outgoing inspection and inspection for legacy requisitions received without a PO remain pending. Requisitions with an active PO must use the PO receiving workflow.
- Added defect photo evidence for incoming inspections (FR-QC-003, SCR-QC-002). Inspectors may attach up to three JPG or PNG files per decision. Photos are stored with the inspection and can be opened from receipt history under the same office access rules.
- Added the Incoming Inspection and QC Rejection reports (REP-QC-001 and REP-QC-003) with office scope, inspection dates, decision filters and CSV export. Acceptance and rejection KPIs use final decisions. Conditional holds are counted separately.
- Added Defect Trend Analysis (REP-QC-002) and Vendor Quality Analysis (REP-QC-004) with date filters, office scope and CSV export. Trends count a defect type once per receipt line in the month it was first documented. Vendor metrics use final decisions and include earlier defects and average receipt-to-decision days.
- Added corrective and preventive action monitoring (REP-QC-005, BR-QC-GOV-005). A new inspection opens a case when the same defect has been recorded on another receipt line for the same vendor and office. Cases support a due date, root cause, corrective and preventive work, closure evidence, and an office-scoped report with closure rates and CSV export. Historical inspection records can establish recurrence, but existing cases are not backfilled.
