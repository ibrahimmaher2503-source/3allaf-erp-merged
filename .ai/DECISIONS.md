# Owner Decisions

- 2026-09-15 — Egyptian feed-store extension: preserve the current modular monolith and `products.product_type`; add product-specific units, feed classification, quantity snapshots, commercial customer/supplier ledgers, landed cost, general treasury, expenses, and optional batches incrementally. Existing stock history is immutable, `stock_balances.average_cost` remains the operational inventory-valuation source, balances are derived rather than stored on parties or cash accounts, and the owner explicitly authorizes focused tests, the existing suite, local MariaDB `migrate --seed`, and integrity auditing for this named task only.

- 2026-08-23 — Owner-requested privileged role-permission override: a super-admin or user holding the active `system-administrator` role may manage all active permissions, including sensitive permissions, for every role except the `system-administrator` role itself. Canonical role metadata remains protected, and maker/checker rules remain unchanged.

- 2026-08-26 — Source-handoff repository hygiene: generated/runtime artifacts, environment overrides, secrets, caches, logs, local databases/dumps, temporary exports/backups, and private attachments are excluded from version control while intentional examples, migrations, public source assets, and Laravel placeholder `.gitignore` files remain tracked. Item 36 removed the two tracked browser verification logs and generated PHPUnit compiled-view artifacts without rewriting history; the placeholder files were preserved. The stable source-handoff reference is `v0.1.3-source-handoff-complete`, which will be corrected to the item-35 documentation commit after that commit is created.

- 2026-08-26 — Isolated sanitized release lineage: Release Candidate publication uses `release/v0.1.4-rc1-sanitized`, created by removing only the approved QA/runtime/database path roots from isolated history. The original handoff branch remains unchanged as local recovery history and is not approved for publication. The sanitized lineage has no remotes and passed prohibited-path and high-confidence secret scans. Production deployment, migrations, backup verification, QA/UAT, release approval, and owner production approval remain unclaimed.

- 2026-08-27 — M50A shell architecture: one centralized permission-filtered navigation definition powers the desktop sidebar, mobile drawer, and command search. The global `/dashboard` is an operational cross-module summary; existing route-owned module landing pages remain module workspaces. POS stays a dedicated full-screen archetype under Sales & POS. Arabic uses locally hosted Cairo variable fonts, while locale-derived document direction and logical layout utilities preserve RTL/LTR behavior. M50A adds no route, schema, mutation, or commercial-template dependency.

- 2026-08-27 — M50A.1 visual correction: retain the M50A route/permission architecture, make Sales Overview the Sales & POS landing concept while keeping POS directly reachable, and use Inventory as the first real-data module-dashboard implementation. A centralized module-dashboard specification records ten module contracts for staged M50B delivery. Arabic rendering is accepted only with local WOFF2 response, FontFace readiness, Cairo-first computed styles, and glyph-metric evidence; a CSS family declaration alone is insufficient. Mobile KPI regions are keyboard-focusable horizontal strips, while the global document remains overflow-free.

- 2026-08-27 — M50B.1 internal-page and shell-state boundary: resource lists use shared page headers, GET filter summaries, responsive labeled rows, bounded 20/50/100 pagination, and server-validated sort allowlists. Desktop collapse is Rajeh-owned; only a valid version-2 local preference may select collapsed mode, while missing, legacy, unknown, empty, or corrupt state self-recovers to expanded. Flux remains responsible only for the mobile overlay drawer.

## 2026-08-27 — M50B.2 purchasing landing and payable boundary

- Use the existing authorized `purchasing.orders` route as the module landing/dashboard and order/receiving queue; do not add a route.
- Do not infer supplier due/overdue amounts without an authoritative payable ledger.
- Preserve existing routes, Gates, policies, visible-store/branch scopes, actions, calculations, approvals, inventory mutations, and schema.

## 2026-08-27 — M50B.3 inventory scope and Settings loading boundary

- Use `inventory.index` as the existing module landing route and keep catalog, balances, transfers, counts, adjustments, and barcode labels in one permission-filtered navigation group.
- Display inventory value only from authoritative `stock_balances.total_value` and only when `inventory_stock_card.cost_view` is allowed.
- Treat Flux submit loading and an Alpine idle-disabled state as separate concerns: the Company review button invokes only `previewCompany`, while every Settings save action has an explicit loading target.
- Preserve inventory mutations, costing, barcode allocation, routes, permissions, policies, and schema.


## 2026-08-27 — M50B.4 pricing capability and work-context boundary

- Treat immutable `PriceList`/`PriceVersion`/`PriceLine` records, effective dates, open-price bounds, approval, and POS cart-discount permissions as the authoritative pricing capabilities. Do not present standalone promotions or campaign discounts because no such source-owned model/workflow exists.
- Do not infer margin from unrelated or mixed store costs. Pricing coverage and exception indicators remain authorized-store scoped and read-only.
- The prior header selected the first visible store while most dashboards aggregated all visible stores. The shell now defaults to “All authorized stores,” persists an optional permission-checked store in the existing session context, and applies it to supported Sales, Purchasing, Inventory, and Pricing views. POS continues to use its existing shift/store ownership and is never silently reassigned by the shell.

## 2026-08-27 — M50B.5 Party capability and customer-history boundary

- Use the existing authorized `parties.bookings.index` route as the Party module landing page and keep calendar, invoice/payment, operating-order, and booking-detail workflows on their current routes and action boundaries.
- Treat `PartyBooking.location` and Party invoice service lines as the authoritative current venue/service description. Do not invent package, venue, resource-capacity, deposit, or approval master records that do not exist.
- Reuse the existing Customer identity and expose separately scoped Party history in its profile. Retail sales, Product Wallet, Party Wallet, Party invoices, and Party payments remain distinct ledgers and histories.

## 2026-08-28 — v0.1.13 guided-setup and administration UX boundary

- Keep `InitialSetupStatus` as the readiness authority and derive continuation from the first authorized required incomplete item; visiting a page never marks it complete and no persisted wizard-position field is introduced.
- The canonical hierarchy is `Branch → Store(type=selling) → CashDrawer → PosShift`. Present it as Branch → Sales Outlet → Cashier Till → Shift while preserving every internal class, field, route, permission, action, and relationship.
- Settings navigation wraps existing save methods: navigation happens only after successful validation/persistence, each control targets its exact action, and read-only history has no save action.
- Branch success guidance may prefill only the existing authorized store form. Primary-outlet selection appears only through the existing mapping action and is never fabricated or silently reassigned.


## 2026-08-28 — v0.1.14 navigation, table and action-system boundary

- Server-resolved route patterns are the authority for active module and destination state; local storage controls only the valid expanded/collapsed desktop preference and is migrated to version 3 with an expanded fallback.
- `InitialSetupStatus` remains the sole readiness authority. The primary 21-step context persists on linked pages and the settings-only numbered navigator remains secondary; neither writes progress.
- Management lists share table density, focus, mobile-record, and semantic action presentation. Print/PDF/export documents and the operational POS cart remain specialized and are intentionally excluded.
- Exact `wire:target` values scope confirmed loading states to their actual action. Routes, methods, permissions, policies, schema, calculations, and workflows are unchanged.


## 2026-08-28 — v0.1.15 genuine visual acceptance boundary

- `InitialSetupStatus` remains the sole readiness authority. The UI maps all 22 unique steps, including the existing `opening-configuration` step after approved selling prices; totals remain permission-filtered and derived rather than hard-coded.
- Settings actions retain their original methods and validation. The shared loading button exposes a spinner only for its exact `wire:target`; read-only sections never receive a save action.
- Responsive management tables stop horizontal scrolling when they have transformed into mobile record cards. Desktop/tablet overflow behavior remains available where content genuinely needs it.
- Genuine evidence may read authoritative data only through GET/HEAD requests guarded by a database read-only session and request rollback, with all writable runtime state task-local. No production record mutation is permitted.

## 2026-08-29 — v0.1.16 Setup decision and Cashier boundary

- `InitialSetupStatus` remains the sole readiness calculator; `InitialSetupRouteMap` is the sole ordered group/route ownership map. Product Import is an action inside Product Cards, not a readiness step.
- Setup skip/defer choices are append-only company-scoped records with actor and timestamp. Skipping applies only to optional steps; deferring required work never marks readiness complete and is surfaced after other actionable work.
- Supplier readiness is an active Supplier plus an active preferred financial-settlement Payment Method. Payment terms and supplier-product/SKU references remain optional.
- The built-in Cashier template uses only existing POS, collection/evidence, assigned shift, catalog/stock read, and customer permissions. Existing user branch/store scopes and active till/shift assignment remain the authorization boundary; no user is auto-assigned.

## 2026-08-30 — M52 catalog identity and opening-inventory boundary

- International barcodes remain string identities and use applicable GTIN check digits. Local barcodes are exactly `0` plus the first four numeric supplier-code digits plus a six-digit per-supplier committed sequence, allocated under a database row lock and uniqueness constraint.
- Product cost and base consumer selling price are separate explicit fields; neither is inferred from the other. The shared pricing contract permits changes only from the corresponding approved explicit input.
- Opening Inventory is a dedicated immutable ledger document, not a transfer, purchase invoice, or count. It posts all lines transactionally once; corrections use a referenced reversal. Setup readiness requires an approved non-reversed opening document or the audited company zero-opening decision.

## 2026-08-31 — M53 reusable price-list boundary

- Product Card `sale_price` remains the authoritative Base Price List 0 value and is not duplicated into derived lines. Additional list percentages always calculate from that base and round upward to the next 5 EGP with decimal-scaled integer arithmetic.
- Outlet assignment resolves in the order outlet, branch default, then List 0. Branches remain organizational; only stock-bearing Sales Outlets resolve selling prices.
- Manual product/list overrides are dated, reasoned, company-scoped, and audited. They never overwrite Product Card prices; removing an override restores derived pricing immediately.
- Existing approved price versions/lines and historical invoice/sale snapshots remain immutable. The new resolver/DTO is the contract for later sales, transfer, label, and report integration rather than a rewrite of historical records.

## 2026-09-05 — Hotfix14 pricing and POS cash rounding

- The M53 automatic percentage-derived selling-price rule is confirmed as decimal-safe upward rounding to the next 5 EGP. Base List 0 prices, explicit manual overrides, costs, and historical or posted document snapshots never enter that rounding path.
- POSF-02 is owner-approved at exactly 5 EGP using the existing nearest-denomination algorithm. It applies to cash tender settlement only; electronic and other non-cash-only settlement retains the exact invoice total.
- `pos.cash_rounding_denomination` remains append-only versioned configuration. Hotfix14 appends `5.0000` only when it is not already the effective value. Missing or invalid state disables cash with a localized safe message rather than an unhandled exception; it does not disable a valid non-cash tender.


## 2026-09-05 — Hotfix15 complete-batch boundaries

- The owner-directed Hotfix15 closes all four named scopes together from exact Hotfix14. The UI removals delete presentations only; canonical pages, routes, permissions, underlying readiness logic, and lower sidebar destinations remain.
- Every downloadable import workbook is generated fresh for the authorized company, carries an exact schema/company identity and machine-header contract, and uses a dedicated `Data Entry` worksheet plus current reference worksheets. Opening Inventory pre-fills eligible current products without unit cost; only authorized location and quantity are editable. Altered schemas, company identities, headers, locked references, formulas, or out-of-scope data fail closed or produce explicit row rejections.
- Product/location assignment is configuration only and never creates stock. Opening Inventory remains a separate company/location-scoped immutable document: Product Card cost is authoritative, approval posts the ledger once under a transaction, and correction uses a referenced reversal.
- Because Product is currently a global master without a company ownership column, permanent removal is allowed only when the centralized dependency scan finds no operational/history dependency and exclusive company scope is provable. Any operational/history dependency forces archive; ambiguous multi-company ownership fails closed for central review. Direct model deletion is blocked outside the guarded removal action.
- QA/UAT/demo product discovery and cleanup are separate root-only commands. The audit is read-only; cleanup requires explicit audited IDs, an exact confirmation token, a fresh dependency/scope check inside the transaction, and a pre-cleanup production backup. Neither command is part of release activation and neither was run during candidate preparation.

## 2026-09-06 — Hotfix16 POS open-order, settlement, and receipt boundary

- Open POS orders are durable server records and remain drafts until the existing `RetailSaleAction` completes payment and posting. Their authorization identity is the exact company, branch, selling outlet, cash drawer, shift, cashier, and stable checkout token; no cross-scope fallback is permitted.
- Existing price, tax, approval, cash-rounding, shift, drawer, inventory, accounting, loyalty, audit, numbering, payment evidence, gift-card, idempotency, and immutable sale-snapshot services remain authoritative. Hotfix16 coordinates them and does not reimplement or weaken them.
- Electronic portions are explicit positive allocations. At most one cash portion is allowed and it settles only the residual after electronic portions; change derives only from cash tendered. Safe references reject likely PAN/security data and no PAN, CVV, track data, or PIN field exists.
- Receipt preview requires an approved visible sale and an active printer/template assignment matching the sale company, branch/outlet eligibility, sales-invoice document type, paper size, and locale or bilingual setting. The UI always exposes a localized browser-print fallback rather than silently routing to an unrelated printer.
- The owner authorized exactly one database-free focused Hotfix16 source-contract run plus syntax, Blade, route, locale, diff, and conditional frontend-build checks. Database and browser execution remain unauthorized.

## 2026-09-06 — Hotfix17 POS compact refund and financial reversal boundary

- Hotfix16 durable open orders and `CompletePosOpenOrderAction` remain the sole POS sale-posting path. Hotfix17 changes proportions and interaction placement without introducing a second cart, checkout, payment, inventory, tax, rounding, receipt, or idempotency implementation.
- Refunds extend the existing `RetailReturnAction` lifecycle and tables. Creation reserves remaining refundable quantities; submission remains separate from approval; a non-Super-Admin creator cannot approve or reject their own request; only an approved return can complete.
- Completion serializes on the immutable source sale, locks source/return/payment rows, revalidates company/branch/outlet, quantities, return locations, totals, taxes and Hotfix14 rounding, and posts inventory plus append-only settlement portions in one transaction. A stable completion key and payload hash make retries safe; original sale, payment, and stock rows are never rewritten.
- Any refund allocation using cash requires the cashier's current active assignment to the exact original branch, selling outlet, and drawer. Card/electronic portions never expose cash received, denominations, or change, and safe references pass the existing PAN/CVV guard.
- The current retail sale architecture has no general-ledger journal posting service. Hotfix17 therefore does not invent or duplicate a ledger: it preserves the established operational accounting contract through immutable source-linked refund settlements, reversing inventory movements, shift expected-total deductions, and a financial reversal snapshot for gross revenue, discount, tax, cash rounding, settlement allocation, and returned inventory cost.
- Refund printing resolves only an active `sales_return` template/printer matching the return company, permitted branch/outlet, paper size, and locale/bilingual setting. Browser print remains explicit fallback; cross-scope silent printing is prohibited.

## 2026-09-07 — Hotfix18 corrective activation boundary

- Hotfix18 changes no POS or refund behavior: it retains exact Hotfix17 functionality and repairs only compiler-confirmed Blade/PHP structures in the POS page, cart, checkout panel, and purchasing-return print fallback.
- The owner-verified production baseline is exact Hotfix16 while additive migration 000111 is already Ran. Activation must accept 000111 as either Ran or Pending, run the normal idempotent migration command as `rajeh`, and require it to be Ran afterward; no new migration is permitted.
- Promotion and activation must prepare `bootstrap/cache` with `rajeh:rajeh` ownership and mode `0770` before every possible Artisan call. Exact Hotfix16 remains both the required active release and failure rollback target.


## 2026-09-07 — Hotfix19 Livewire root and extracted-cache boundary

- Hotfix19 retains all Hotfix17/18 POS and refund behavior. The closed refund wizard must still render one permanent Livewire root; its dialog and every conditional state remain inside that wrapper.
- Promotion must create the extracted target bootstrap cache with mode `0775`, recursively set `rajeh:rajeh` ownership, and verify writability as `rajeh`. Activation repeats that preparation before any Artisan command and verifies writability immediately before and after cache generation.
- Exact active Hotfix16 is the only accepted activation baseline and exact rollback target. Migration 000111 is already Ran and must remain Ran; Hotfix19 adds no migration and activation does not execute a migration command.

## 2026-09-15 — Feed-store POS credit checkout (owner-approved local scope)

- The owner explicitly requires cash, unpaid credit, and partially paid POS sales. The Hotfix16 cash-residual rule remains for cash customers; an active credit customer may pay less than the residual in cash and leave the difference in the existing customer AR. Pure credit has no payment method or payment record. Existing credit-limit and approval-time settlement checks remain authoritative.
- This is a local D3 change only. Browser UAT, production, release, and deployment remain open.

## 2026-09-18 — Retire customer child profiles from operations

- Owner directed removal of child profiles from the system. Customer create/profile UI, customer child write routes, customer listing counts, and customer-create action input are retired locally.
- Existing `customer_children` records and their model/table remain read-only historical data because party bookings may hold restrictive foreign-key references and audit history must not be corrupted.
- Irreversible deletion of historical child data, its schema, or party-booking references requires an owner-approved migration, backup, retention decision, and separate I4/D3 verification.

## 2026-09-18 — R2 historical inventory valuation authority

- Posted `stock_movements` are the authoritative historical ledger. Movement quantity is already normalized to the product base unit; `unit_cost`, signed `total_cost`, and outgoing `consumed_cost` are immutable posting-time snapshots.
- Inventory valuation at a cutoff is `SUM(stock_movements.total_cost)` and historical quantity is `SUM(stock_movements.quantity)` through Cairo end-of-day. Historical unit cost is derived as value divided by quantity when quantity is positive. Current Product or StockBalance average cost must never be substituted.
- The movement card opening balance is every posted movement before the start boundary; period incoming/outgoing and running balance use deterministic `posted_at, id` order. Transfers report only posted dispatch/receipt movements, so partial receipts and shortages are not fabricated.
- Existing `(product_id, store_id, posted_at)` and store/date indexes cover the two report paths. No R2 migration or new index is justified by the reviewed plans and dataset.

## 2026-09-19 — Purchase-order save routes directly to approval

- Owner directed removal of the manual draft-then-submit step from the purchase-order UI. Saving a new or edited draft now submits it atomically to the existing approval workflow.
- A Super Admin uses the existing audited `canBypassApproval()` boundary and `purchase_orders.approve` authorization to approve immediately. Other authorized purchasing users create a pending approval record for the admin/reviewer inbox.
- Approval still has no stock, invoice, receipt, or cost-posting effect. Existing permission, store scope, locking, approval-record, audit, cancellation, and immutable approved-order safeguards remain authoritative.

## 2026-09-19 — Single default operating context in the UI

- The owner confirmed one operating branch, one warehouse, and one selling outlet. Operational screens therefore resolve the sole active record visible to the signed-in user and use it automatically instead of asking for a redundant selection.
- This is a reversible UI and defaulting rule, not a destructive data-model rewrite: existing company, branch, store, permission, audit, and historical document references remain intact. If more than one active visible record of a required type exists later, the relevant selector returns automatically.
- Warehouse-versus-selling-outlet choices remain visible where they are the business operation itself, especially stock balances, adjustments, counts, and transfer source/destination. Those are distinct stock locations, not competing branches.

## 2026-11-23 — Owner-authorized Core change: supplier quantity discounts and bonus quantity

- Status: Approved by owner (Core change authorized in chat, 2026-11-23).
- Old behavior: new purchase-order lines forced discount to zero (Hotfix48, 2026-09-27); no free/bonus quantity existed; the receiving review kept the full fixed-amount discount when accepted quantity was cut; supplier returns from an invoice credited the gross `unit_cost`.
- New behavior: purchase-order and purchase-invoice lines accept a percentage or amount discount and a free `bonus_quantity`. Stock receives paid + bonus units, while the supplier payable stays paid quantity × price − discount, so the inventory unit cost falls. PO-linked invoice lines inherit the PO discount and draw bonus against the remaining PO bonus (`bonus_quantity_received`). The receiving review accepts paid and bonus separately and prorates a fixed-amount discount to the accepted paid quantity. Supplier returns credit the net paid goods cost per received unit (`subtotal / quantity`, landed charges excluded).
- Unchanged: the WAC formula, stock-movement posting, idempotency, landed-charge allocation, payable posting and supplier approved-price history (still the gross supplier price). Tax remains a zero legacy snapshot.
- Migration: additive `2026_11_23_090000_add_bonus_quantity_to_purchase_lines` (`purchase_order_lines.bonus_quantity`, `bonus_quantity_received`; `purchase_invoice_lines.bonus_quantity`, `original_bonus_quantity`), default 0 / nullable. Rollback: revert code; drop the columns only before any bonus line is approved.
- Regression scope: PO save/approve/PDF, invoice save/receive/approve/reverse, WAC, supplier payable, distribution transfers, supplier returns, landed charges.
- Not yet covered: tiered price breaks by quantity (phase 2) and bonus lines with zero paid quantity (a free item of a different product).

## 2026-11-25 — Owner decision: POS sales of batch/expiry-tracked products use first-expiry-first-out

- Status: Approved by owner in chat (2026-11-25), chosen over cashier batch selection.
- Old behavior: POS sales never passed a batch, so any product with `track_batches` or `track_expiry` failed at checkout ("A batch is required for this tracked product.").
- New behavior: `InventoryBatch::firstExpiringIdFor()` picks the active batch with the nearest unexpired expiry date (earliest id breaks ties; expiry required when the product tracks expiry). Used by POS sale posting, retail exchange-out and unverified returns. A verified return goes back into the batch of the original sale movement, falling back to the same rule for legacy sales without a batch. Untracked products post exactly as before.
- No migration. Rollback: revert the code; posted movements keep their batch ids.

## 2026-12-02 — Owner-authorized Core change: one configured default warehouse

- Previously the purchase forms only preselected a sole eligible warehouse. The owner authorized one explicitly configured active warehouse system-wide, with other eligible warehouses still available for manual selection. The configured warehouse takes priority in new purchase orders and standalone purchase invoices only when it is eligible in the user's existing company, branch and location scope. The sole-eligible fallback continues to apply.
- The Platform store master uses its existing create/edit authorization and audit paths. Setting a second default is rejected; removing, deactivating, archiving or retyping the current default releases the slot. Orders and order-linked invoices keep their existing destination rules.
- Migration adds a nullable unique store flag without backfilling warehouse designations or rewriting operational records. Rollback reverts the application code before dropping the flag and index; only the configured designation is discarded. Regression scope covers designation and duplicate rejection, lifecycle changes, new order/invoice defaults, manual warehouse selection, and cross-scope denial.

## 2026-12-02 — Treasury & banks screen (cash account management)

- Status: Requested by owner in chat (2026-12-02): full UI to view balances, add, edit, deactivate/delete, statement with date filter, and transfer between treasury and bank.
- Old behavior: cash accounts could only be created from Feed store operations. Balances were never shown, accounts could not be edited or deactivated, only the last 25 movements were listed, and no account-to-account transfer existed.
- New behavior: `treasury.accounts` (`/treasury`, nav "الخزينة والبنوك") lists accounts with live balances, totals per type/currency, and a per-account statement (date range, opening/in/out/closing, running balance). Add/edit with an optional one-time `opening_balance` movement; type and currency lock once an account has movements. Deactivate is blocked while an active drawer points at the account. Delete is allowed only for accounts with no movements and no drawer, expense, receipt or payment reference; otherwise deactivate. Transfer posts `transfer_out`/`transfer_in` with one `TRF-` reference in one transaction, same company and currency, no negative source balance, idempotent per form token.
- Authorization: view `shifts_cash_movements.view`; every change `shifts_cash_movements.approve` (the same permission that already created accounts). No new permission or migration. Movements stay append-only through `RecordCashTransactionAction`.
- Rollback: revert the code. Posted opening-balance and transfer movements remain valid ledger rows.

## 2026-12-02 — CORE CHANGE (owner-approved): purchase orders retired, purchase invoices post on save

- Status: Approved by owner in chat (2026-12-02) after a CORE CHANGE REQUIRED report. Owner chose: hide and close purchase orders (keep code and data), saving an invoice posts it immediately (no draft step), no purchase-invoice approval.
- Old behavior: purchase orders could be created, approved, printed and received into invoices. A purchase invoice was saved as draft, submitted to the approval inbox, then approved in the receiving review (accepted quantities, optional distribution, pay-now). Only approval posted stock, WAC, product card and supplier payable. The creator could not approve their own invoice unless they could bypass approval.
- New behavior: `config/purchasing.php` `purchase_orders_enabled` (env `PURCHASE_ORDERS_ENABLED`, default false). When false, `Gate::before` denies `purchase_orders.create|edit|approve|cancel`, the order pages redirect to purchase invoices, and order menu items, the invoice-readiness item and the dashboard "orders in receiving" KPI are hidden. Existing order records and their print/PDF routes remain. The invoice form's single "Save and post" button runs `SaveAndPostPurchaseInvoiceAction`: save + `ApprovePurchaseInvoiceAction(..., directPost: true)` + optional pay-now in one transaction, gated on `purchase_invoices.draft` (pay-now still needs `purchase_invoices.approve`). Direct posting creates no approval request, skips creator/approver separation, closes a legacy pending request if one exists, and audits `post_purchase_invoice` with `direct_post: true`. A form idempotency token prevents a double submit from posting twice. Older draft/submitted invoices get a "Post invoice" button through the same path. Posting rules (stock, WAC, credit limit, negative stock, payable, destination transfers, immutability, reversal) are unchanged; the approval-inbox path still works for any remaining pending records.
- Not included: invoice distribution to other stores in the new form (stock stays in the receiving store; move it with a stock transfer). System-wide approvals beyond purchasing were requested by the owner but are a separate Core change awaiting an itemised decision.
- No migration. Rollback: set `PURCHASE_ORDERS_ENABLED=true` (then `php artisan config:clear` and `route:clear`, or re-cache) for order screens, or revert the branch `feature/purchasing-direct-post`.

## 2026-12-02 — CORE CHANGE (owner-approved): remove operational approvals system-wide

- Status: Approved by owner in chat (2026-12-02) from an itemised old → new table. Scope: supplier returns, POS sale returns/refunds, stock transfers, inventory addition/deduction, stocktake reconciliation, shift close with variance, loyalty adjustments, product-wallet adjustments, party-wallet adjustments, price lists/prices/labels, company/platform settings, Excel imports, opening inventory, asset events. Not in scope: POS discount and open-price overrides (owner did not select them).
- Rule: the user allowed to create or submit the operation gets it executed immediately in the same transaction. No approval request is left pending, no creator/approver separation. Posting, stock, cash, ledger, idempotency, locking, scope and audit rules stay. Transfer destination receiving stays (it is not an approval). Pending approval records created before the change can still be decided in the inbox.
- No migration. Each item is committed separately on `feature/purchasing-direct-post` so it can be reverted alone.

## 2026-12-03 — Owner-authorized Core change: default warehouse for new warehouse operations

- New purchase and supplier-return forms, stock documents, bag opening, opening stock and stocktakes previously exposed one or more location choices. Use the single configured active warehouse in those new workflows, with no implicit fallback. Existing location and authorization checks still apply. Historical stock documents retain their stored locations, and an invoice-linked return uses the original invoice for cost and return limits while deducting from the configured warehouse.
- The owner selected disabling new transfers while keeping existing transfers available. Both the manual entry point and the purchase-distribution creation path are closed. Existing transfers can still be reviewed, dispatched or received under their permissions. An unposted invoice with a saved allocation can be posted after its existing allocation is explicitly cleared and audited.
- This is a code-only change atop the existing default-warehouse setting, with no schema change, balance transfer, or historical rewrite. Rollback by reverting the code restores the previous location-choice and transfer creation rules and does not move entries already posted. Before any rollout, resolve how selling outlets will replenish stock: POS still prices and posts against its selling outlet and new warehouse transfers no longer supply it.

## 2026-12-03 — Owner-authorized Core change: POS stock from the default warehouse

- The POS previously checked and deducted inventory at the selling outlet assigned to the active shift. An empty outlet blocked checkout even when the configured receiving warehouse had stock. The owner explicitly directed POS to use the default warehouse and retain shift and payment accounting at the selling outlet. The owner will handle the production data reset separately.
- The configured warehouse is the physical stock source for the POS catalog, cart, checkout, offline sync stock checks, scale pre-checks, exchanged merchandise and authorized unverified restocking. The server verifies the location is active and in the authorized outlet's company. A configured warehouse for another company cannot be used. Environments with no default designated still resolve the former outlet stock source, so designate the intended warehouse before production operations start.
- Sales, shifting, price and tax context, payment methods, cash, receipt identity and accounting scope still use the outlet. The existing sale line stock-movement reference determines where linked refunds restock, including historical sales. No migration, opening balance transfer, or historical rewrite. A code rollback restores the prior location resolution for future sales; stock already posted at the warehouse remains there.


## 2026-12-04 — Owner-authorized Core completion: retire approval inbox UI and remaining approval gates

- Status: Approved by owner in chat (2026-12-04) extending the 2026-12-02 system-wide approval removal and 2026-12-04 POS direct line-price/discount change.
- Old behavior: Even after operational actions posted directly, `/dashboard`, `/admin`, sidebar menus (`navigation.php`, `navigation_b.php`), `/approvals`, `/pricing/approvals`, POS shift variance notices, and module dashboards still rendered `صندوق الاعتمادات` (`Approval inbox`) and `اعتمادات معلقة` (`Pending approvals`), and customer XLSX import still enforced a separate `customers.import.approve` maker/checker step.
- New behavior: `config/approvals.php` adds `enabled` (`env('APPROVALS_ENABLED', false)`). When `false`:
  - `view-approval-inbox` gate returns `false` (hiding `صندوق الاعتمادات` in both sidebar variants and `/admin`), `/approvals` redirects to `dashboard`, and `/pricing/approvals` redirects to `pricing.index`.
  - `/dashboard` hides the `صندوق الاعتمادات` panel and `اعتمادات معلقة` KPI while switching `.dashboard-kpi-grid` to full width; `/admin`, pricing dashboard, purchasing dashboard, and POS shift variance views hide approval KPIs/links.
  - Customer XLSX import (`customers.import.approve` route + `pages/customers/import.blade.php`) allows the authorized uploader (`customers.create` / `customers.edit`) or reviewer to import valid rows immediately without maker/checker separation; catalog/reference import and POS blind-close copy reflect direct execution.
- No schema migration (`approval_records` table and historical rows remain untouched). Rollback: set `APPROVALS_ENABLED=true` (and clear/re-cache config/routes) or revert this commit.
