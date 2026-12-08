# Start using JCI JDP

## Daily work

Open [JCI JDP sign-in](http://127.0.0.1/JCI_JDP_XAMPP/login) with your assigned work account. The dashboard and menu follow your role and office.

For a new office, an administrator first sets up the organization, user roles, product categories and products. Complete vendor and customer verification, set the approval and credit limits, and confirm the available stock before posting transactions.

| You need to | Start here | Follow the workflow |
|---|---|---|
| Buy stock | [Procurement](http://127.0.0.1/JCI_JDP_XAMPP/requisitions) | New requisition → approval → RFQ and supplier comparison → purchase order → goods receipt → quality inspection |
| Review stock | [Inventory](http://127.0.0.1/JCI_JDP_XAMPP/inventory) | Confirm the office and available stock. Open transfers, counts or batch aging from Inventory. |
| Record a counter sale | [New Sale](http://127.0.0.1/JCI_JDP_XAMPP/sales) | Find the customer, select available products, confirm the quantities and review the invoice before saving. |
| Sell through an approved order | [Sales quotations](http://127.0.0.1/JCI_JDP_XAMPP/sales-quotations) | Quotation → approval → sales order → outgoing inspection → dispatch → invoice → delivery confirmation |
| Record customer payments or check balances | [Receivables](http://127.0.0.1/JCI_JDP_XAMPP/receivables) | Select the invoice, allocate the receipt and review the remaining balance. |
| Review performance | [Executive dashboard](http://127.0.0.1/JCI_JDP_XAMPP/enterprise-reports) | Select the date range and report. Use Workflow Inbox for approvals and exceptions. |

## Try the local demo

Open [JCI JDP UAT Demo](http://127.0.0.1/JCI_JDP_UAT/login) on the XAMPP PC. Demo accounts use the suffix **@jdp-uat.example.test**. The demo has its own database, sign-in session and fictional masters.

| Try this | Sign in as | Where to start |
|---|---|---|
| Start an entry or follow a waiting requisition | **entry** to enter and **regional** to review | [Pending purchase requisition](http://127.0.0.1/JCI_JDP_UAT/requisitions/view?id=1) |
| Compare three supplier offers | **checker** or **admin** | [RFQ comparison](http://127.0.0.1/JCI_JDP_UAT/rfq-view?id=1) |
| Receive a purchase order, inspect held goods, or match the accepted receipt to a supplier invoice | **entry** for receiving, **qc** for inspection and **finance** for matching | [Released purchase order](http://127.0.0.1/JCI_JDP_UAT/purchase-order?id=1) · [Goods receipts](http://127.0.0.1/JCI_JDP_UAT/goods-receipts) · [Supplier invoice matching](http://127.0.0.1/JCI_JDP_UAT/supplier-invoice-matching) |
| Check stock, transfer products, and sign off a count | **entry** to count, **checker** to review and **regional** for the transfer | [Batch aging](http://127.0.0.1/JCI_JDP_UAT/inventory-aging) · [Warehouse transfers](http://127.0.0.1/JCI_JDP_UAT/inventory-transfers) · [Cycle count](http://127.0.0.1/JCI_JDP_UAT/inventory-cycle-counts?id=1) |
| Follow a sale through tax preparation and delivery | **entry** for sales entry, **sales** to confirm a submitted order and **qc** for outgoing inspection | [New Sale](http://127.0.0.1/JCI_JDP_UAT/sales) · [Interstate draft quotation](http://127.0.0.1/JCI_JDP_UAT/sales-quotation?id=2) · [Completed order](http://127.0.0.1/JCI_JDP_UAT/sales-order?id=1) · [GST preparation](http://127.0.0.1/JCI_JDP_UAT/gst-invoices?id=1) |
| Check a partial payment or try the return workflow and journal export | **finance**, **financecheck** or **admin** as appropriate | [Receivables](http://127.0.0.1/JCI_JDP_UAT/receivables) · [Sales return](http://127.0.0.1/JCI_JDP_UAT/sales-return?id=1) · [Sales GL for the demo depot](http://127.0.0.1/JCI_JDP_UAT/sales-gl?office_id=7) |
| Check reporting, user roles and audit history | **admin** | [Executive dashboard](http://127.0.0.1/JCI_JDP_UAT/enterprise-reports) · [Audit Controls](http://127.0.0.1/JCI_JDP_UAT/audit-controls) |

For a simple sales test, look up the fictional Kolkata customer using **9800000001**. For example, enter a quantity greater than the stock on hand to see the server reject the sale. Switch from **entry** to the relevant approver to test independent approval. The demo GST JSON uses fictional identifiers. Live email, SMS, GST portal registration, external accounting and Power BI publishing require their approved environments.
