# AJCore ecosystem roadmap

Last updated: 2026-12-10. Numbers are stable; do not renumber.

## Insurance · 1914 J N Pease Pl

1. [x] Trace Rentec’s suite fields.
2. [x] Show and filter commercial renters by suite while retaining the policy address.
3. [ ] Verify suite labels and address fallback in AJ Ops after static checks.

## Architecture (decided)

- **AJCore**: generic base plugin on every site. Base REST API (`/ajcore/v1`) and extension hooks.
- **AJCore-RA**: private extension for ncllcagents.com + universityofficesuites.com. Registers its routes into AJCore's REST namespace. Needs AJCore extension API >= `AJCORE_RA_MIN_EXTENSION_API` (23). RA cannot change AJCore; it only checks the number.
- **AJCore-HOA** (planned): private extension for wozig.com (AJCore + AJCore-HOA, no AJOps today).
- **AJOps** (Next.js) and the iOS app: one app each, able to switch between sites. Generic core screens plus one module per extension, shown only when the site's capabilities list includes it (`ajops-ra`, `ajops-hoa` as modules in the same codebase, not separate repos, unless someone else runs AJOps).
- Deploy order: AJCore, then RA (then HOA), then AJOps, then iOS.

## Phase 1: finish the AJCore-RA migration

1. [x] University Place brand (filters in AJCore, defaults in RA)
2. [x] Flyers: one shared file each, no mail import, manual update UI, auto-share to RA / ncllcagents.com customers
3. [x] File categories and tags moved to RA (AJCore ships generic defaults; RA-only names hidden on non-RA sites)
4. [x] Articles of Organization folded into Formation Documents
5. [x] Expense invoices removed entirely (never used); invoices return as a workflow on Requests (see 12)
6. [x] AJPhone stays in AJCore (decided 2026-11-05: phone integration is generic, every business can use it)
7. [x] Zoho Calendar and Reservations stay in AJCore (decided 2026-11-05)
8. [ ] Luma: remove LUMA_* from the live OpenShift ConfigMap/Secret
9. [ ] Live ddev.site cleanup (see memory to-do)

Phase 1 status 2026-11-05: all code moves are done. Remaining items 8 and 9 are manual clean-up, not code.

Zoho Mail (shared inbox): moved to RA 2026-11-05 (own settings option `ajcore_ra_zoho_mail`, seeded once from AJCore's old zoho_mail_* keys; same URLs and redirect URI). Not working yet; revisit when Zoho's API change lands. AJCore still carries the old zoho_mail_* settings keys (unused) so a settings save cannot drop them before the seed.

Not moving: **Zoho Calendar and Reservations** (decided), **AJPhone** (generic), **Service Requests** (see 12) and the **accounting catalog** (core Products & Services uses it).

## Phase 2: ajcore-hoa (basic)

10. [ ] Create the plugin: registers with `AJCore_Extensions`, requires the same minimum API check as RA.
11. [ ] HOA fields and screens on top of base AJCore (leads exist in base).
12. [ ] **Requests as workflows** (generic, in AJCore):
    - A request has a type, ordered steps, a current step, assignees, due dates, notes, attachments, vendor/payee, costs and payments, and a history log.
    - Invoices and payments are steps/fields of a request, not a separate screen.
    - Extensions supply workflow templates. HOA example: repair request, vendor assigned, work done, pending vendor receipt, payment, closed. RA's add-service / change-of-RA flows become templates later.
    - Today's Service Requests are Stripe-tied (customer + price/product); build the generic engine beside them, migrate RA over afterwards.
13. [ ] HOA inspections as a request type with its own steps.

Compliance (decided 2026-11-05): "Tasks" is now called Compliance everywhere users see it. AJCore keeps only the generic compliance feature plus generic templates (license/permit renewal, insurance renewal, tax filing, upload document, review and sign, annual review). Registered Agent compliance (entities, filings, reminders, and the BOI report, annual report, confirm-agent-address and tax-return templates) lives in AJCore-RA. HOA compliance will live in AJCore-HOA. The customer portal Compliance tab is off by default in AJCore, on by default in RA, and toggled under Client Portal, Menu. Still to do: an enable/disable checkbox in AJOps.

Request statuses (2026-11-06): AJCore ships only generic workflow statuses (New, Welcome, Under Review, Pending Customer, Pending Agent, Meeting Scheduled, Active, Completed, Cancelled) and one generic pipeline. RA adds its statuses, per-product pipelines and product detection through the filters ajcore_service_status_labels, ajcore_service_status_pipelines and ajcore_service_request_product_type. Still in AJCore code (not yet extracted): the quick-action logic keyed on signing_cmra / updating_sosn and the payment-state values updating_sosn and signing_cmra; fold these into the Requests engine (item 12). The iOS apps still carry their own status labels.

Gmail Intake (idea 2026-11-06, not decided): move the mailbox connection, filing engine and intake log back into AJCore as a generic feature, with the intake rules (what to match, how to name and categorize, who to notify) supplied by AJCore-RA and AJCore-HOA through filters. Today it is entirely in RA. Decide before building HOA intake (vendor invoice emails, violation photos).

Invoice workflows (decided 2026-11-05): AJCore ships a generic invoice template (Received, Approved, Paid; vendor, amount, due date, attachments, payment method). AJCore-RA and AJCore-HOA register their own variants through a filter, adding steps/fields or replacing the template. AJCore holds no business-specific steps.

Invoices (done 2026-11-05): the standalone expense-invoices screen, routes and RA class were removed. The `aj_portal_expense_invoices` table is no longer created for new sites; existing sites keep it until dropped by hand. Invoices come back as a workflow template on Requests (above).

Open questions for 12/13: exact HOA steps, who sees what (do owners see requests?), whether vendors get a portal.

## Phase 3: AJOps and iOS

14. [ ] AJCore capabilities endpoint (active extensions and features).
15. [ ] AJOps site switcher (check how the AJCore URL and login token are stored today).
16. [ ] AJOps module structure: `ra` and `hoa` module folders, registry of nav items and routes, hidden when not in capabilities.
17. [ ] iOS app: same capabilities list and site switching (one app, or a second app if needed).
18. [ ] Build the HOA AJOps module.
19. [ ] E-Sign Virtual Office agreement: expose active subscription merge fields, prepare the supplied agreement as an unsigned reusable PDF form, then package and verify it after the canonical plugin change is deployed.
20. [ ] E-Sign Registered Agent PDF forms: inventory, map fields, package as built-in forms, and verify after item 19 passes.

## Phase 4: Telephony Management

Requirements: `ajcore/docs/architecture/telephony-management.md`. M001 plan: `ajcore/docs/architecture/telephony-m001-plan.md`.
Placement (decided 2026-12-05): the generic engine is in AJCore (accounts, sync, inventory, settings, billing, assignments, offboarding engine). Suite/lease associations, lease-triggered offboarding and the lease recheck are in AJCore-RA through filters. The UI is an AJOps `telephony` module. AJPhone stays separate until M010.

21. [ ] M001: Zoom Phone management, billing, tenant/lease associations, offboarding (code complete 2026-12-05 in AJCore `modules/telephony`, RA `class-ra-telephony.php` and AJOps; untested)
22. [ ] M002: expanded Zoom administration (bulk, config history, porting, webhooks, dependencies)
23. [ ] M003: physical phone inventory and network discovery
24. [ ] M004: device provisioning and firmware (OBi200 first)
25. [ ] M005: Google Voice Business
26. [ ] M006: Google Voice Personal (three accounts, mostly manual)
27. [ ] M007: Twilio
28. [ ] M008: Asterisk / FreePBX
29. [ ] M009: unified cross-provider management
30. [ ] M010: evaluate AJPhone integration

## Phase 5: Invoices in the Rentec Transactions tab

**Changed 2026-12-10 (later the same day): invoices are posted from Work Orders; the Invoices tab is removed.** The vendor's invoice is attached to the work order; **Post** on the work order opens New Invoice pre-filled (property, vendor, cost, issue), posts to the "1005 Unpaid Invoices" bank, and AJCore-RA starts the Memo with `WO #<number>`. Work Orders shows Invoice = Not posted / Unpaid / Paid by matching that tag (one cached call per bank, last 12 months); Paid once the owner moves the entry to a real bank in Rentec. `/rentec?resource=invoices|transactions` redirects to Work Orders. The text below records the earlier tab design; its form, holding bank and status logic carry over.

34. [x] Work Orders: Invoice column (status pill, amount, Pay ↗, Rentec ↗), Attach to the work order, Post (2026-12-10, untested).
35. [x] Work Orders: Invoice filter All / Not posted / Unpaid / Paid (2026-12-10, untested).
36. [x] Invoices tab removed from AJOps and the shared screen definition (2026-12-10).
37. [ ] Pay link: kept at the end of Memo as " · Pay: <link>" (Rentec's API ignores Display As; tested 2026-12-10). Ref # has no API field.
38. [x] Invoices tab back as its own tab (2026-12-10, untested): Unpaid Invoices bank + every "WO #" expense; links to the work order; "No WO" highlighted. Replaces item 36.
39. [x] Work orders with no posted invoice highlighted; the UNPD/PAID pill opens the Invoices tab filtered to that WO (2026-12-10, untested).
40. [x] Post adds a private note on the work order: amount, vendor, category, bank, date, transaction #, memo, Rentec property link (2026-12-10, untested).
41. [x] New Work Order sets Status and Cost at creation (Rentec 405s every work-order update, tested live on WO #446) (2026-12-10, untested).

Decided 2026-12-10: invoices are designed in AJOps **Rentec → Transactions** (`/rentec?resource=transactions`). The tab's **New Expense** form is the starting point and becomes **New Invoice**. Rentec is the system of record for properties, vendors and expenses; there is no second invoice ledger in AJ. The design is being worked out step by step with the user; build only what has been agreed. This is RA's invoice variant from item 12; the generic Requests engine is still wanted for HOA.

Today: the Transactions tab has a Property / Bank / Category filter and From/To dates (built 2026-12-10, untested). New Expense posts `records/expenses` (property, vendor, tenant, category, amount, payment type, date, check #, memo).

31. [x] Rename New Expense to New Invoice (2026-12-10, untested).
32. [x] "1005 Unpaid Invoices" bank created in both Rentec accounts (2026-12-10: bank 117925 MANSA SINGH LLC, 117926 Nanda and Company LLC; type Undeposited funds, so keep it out of deposits).
33. [x] Status from the bank: invoices posted to Unpaid Invoices show as Unpaid; after paying, the owner changes the entry's bank in Rentec (the API cannot edit), and it shows as Paid. Unpaid / Paid / All switch, Status column, per-row Attach, Missing invoice filter (2026-12-10, untested).

Decided so far (2026-12-10, built, untested):
- The list shows **expenses only**: debits (amount < 0) of any category. Vendor invoices are often booked "0000 Uncategorized". Owner payouts (class OWNERPAY) and liability moves (type L) are left out. With no property picked, it shows "All properties": each bank's ledger, property rows only, with hidden properties removed and group units counted under the group.
- The form follows Rentec's Post Expense: Date, Payment Type, Check #, Payee, Bank, Category (default Uncategorized, id 0; non-income accounts grouped by type), Memo, Amount, and Charge Tenant behind an explicit Property / Charge tenant choice (filled from the current lease). Attach Files uploads to the new transaction.
- ACH needs an ACH-enabled bank (`payment_types` includes ACH). Payment type ACH only labels how it was paid; per the owner (2026-12-10) it does not start Rentec's ACH payment workflow.
- Not yet done: Rentec's Mailing Address, Recurring and Depreciate options. Account numbers ("6200 Repairs") are not in the API.

Facts (verified live 2026-12-10): Rentec lists transactions only with one of property_id, bank_id, category_id or renter_id, plus optional start_date/end_date (default: last 12 months), 300 per page. Each transaction carries a `files` list, so an invoice file may attach to the expense itself. Still to confirm: how the API attaches a file to a transaction.

Not chosen: putting invoices in the Purchases pipeline. Purchases keeps its own flow; its unbuilt `posted` stage is unrelated for now.

## Virtual office onboarding

42. [x] AJOps customer → **Onboard Virtual Office** (shown for Virtual Office customers; RA Authorization is hidden unless they also have Registered Agent): emails a private link on the customer's own site for photo ID, proof of address and USPS Form 1583, signed at the office or notarized (2026-12-16, untested).
43. [x] Uploads go to the customer's Files on the Master and are linked on the Mailbox / VO Profile; Form 1583 moves to Sent, then Received. Staff set Notarized / complete (2026-12-16, untested).

## Registered Agent + LLC Setup onboarding

59. [x] AJOps customer → **Onboard Registered Agent** / **Onboard LLC Setup**: private link like the VO one, answers autosave so the customer can come back (`class-ra-onboarding.php`, table `aj_ra_onboarding`). RA asks existing or new entity, entity name, members (name + mailing address), then current agent (existing), signer, company mailing address, filing choice. LLC Setup: names, members, management, contact (2026-12-23, untested).
60. [x] Company mailing address → Stripe `shipping`; AJOps and AJOpsiOS show Billing and Mailing addresses, editable in AJOps (2026-12-23, untested).
61. [x] Staff panel "Onboarding Answers" on the AJOps customer page; "We file: invoice filing fee" badge when the customer wants us to file (2026-12-23, untested).
62. [ ] NC change of registered agent PDF as an E-Sign template: place `{{onboarding.*}}` boxes once in the template editor, signers Client + Registered Agent. Signed copy already goes to the customer's Files and email.
63. [ ] LLC Setup: fill the NC Articles of Organization from the answers (collect only for now).
77. [x] **Onboard LLC Setup** is now **LLC Setup Appointment**: the email asks for up to three appointment times (same link and saved answers; only times and contact details are required), and customers without Registered Agent get a "separate service" box. The button also shows for one-time LLC Setup purchases, AJOps and AJOpsiOS (2026-12-29, untested).
78. [x] LLC Setup workflow: new **Meeting Offered** step between Welcome and Meeting Scheduled, set by itself when the LLC Setup Appointment email goes out (2026-12-29, untested).

## Tenants: overdue rent

44. [x] Tenants, same in AJOps and wp-admin: group checkboxes (Residential, UPOS, UPOS_VO, SCPB…), Active tenants only, full address with unit, Overdue rent / Any balance / All tenants, checkboxes, Rent Overdue and Last Notice columns. Ledgers are read only on a click, for the chosen group (2026-12-16, untested).
45. [x] Send Late Rent Notice: details, then a preview of every email and PDF, then Send; Demand for Possession PDF from sandip@intlord.com, Cc dyuti@intlord.com; the balance is read again before sending. Sent by hand for now (2026-12-16, untested).
59. [x] Overdue rent view and Rent Overdue column removed from Tenants (AJOps and wp-admin): Behind decides who to file on. Send Late Rent Notice reads the ticked tenants' ledgers itself and skips anyone not overdue that day (2026-12-16, untested).
60. [x] Rentec > Messages screen removed (AJOps and wp-admin), with its sync and unread count: not used, and Rentec's API only records messages, it cannot send them (2026-12-16, untested).
61. [x] Rentec > Files dashboard (AJOps and wp-admin): files by tenant, property, vendor, transaction and work order, and by category (from the name, or the Lease/Insurance/Notice mark); click a person for theirs, a file for its details, download, upload by name. Rentec lists only the newest 100 files per account, so the sync reads each tenant's, property's, vendor's and work order's list and 10 years of bank transactions a few at a time (`file_lists`) (2026-12-16, untested).
62. [x] WS Rentec menu: items with a red number first, the largest on top (2026-12-16, untested).
63. [x] Late rent notices: one email per tenant and a separate copy to dyuti@, so Logs counts each person's opens; the PDF is saved on the main tenant in Rentec and marked as their current Notice. Viewing an email in Logs no longer counts as an open (2026-12-16, untested).
64. [x] Court time and courtroom on eviction cases, set in AJOps (Update status) and shown on Tenants; the AJOps Dashboard lists hearings from two court days before and writs to file from one (2026-12-17, untested).
65. [x] Tenants: the Total Owed filter takes an amount (1000 = that or more, >1000, <500, 1000-2000), in AJOps and wp-admin (2026-12-17, untested).
66. [x] Eviction (AJOps): full address above every case, Property dropdown gone (kept under "Property" only when Rentec does not say which one); file names, addresses and court forms take the apartment ("304-1A") from the Rentec unit nickname (2026-12-17, untested).
67. [x] Eviction (AJOps): warns when two cases have the same file number; SCRA needs SSN or DOB, not both; court forms drop characters a PDF cannot print, and a form that fails says why (2026-12-17, untested).
68. [x] Eviction (AJOps): court costs per case, charged at closing: filing $126, summons $30 per defendant, 5% of rent once filed or 10% instead after judgment, writ $25 + $30 sheriff; each line can be typed over, and closed cases not charged show in red. Recorded in AJOps only: Rentec's API cannot create the charge (2026-12-17, untested).
69. [x] Eviction (AJOps): Charge tenant posts the court costs to Rentec with Add Invoice's form, as an expense on the tenant with `COURT #<file number>` in the Memo. Refresh balances finds the charge on the tenant's ledger and marks it paid from payments with that number (`COURT #` is optional when typed by hand), or once the tenant owes nothing. Needs the matching AJCore-RA. To check with the first one: Rentec adds it to the tenant's balance (2026-12-17, untested).
70. [x] Eviction (AJOps): the monthly rent is saved with each case, and the lease and property lists are tried again when they fail, so the 5% / 10% court fee no longer drops to $0 (2026-12-17, untested).
71. [x] Charging a tenant: court costs are posted without a property, which put the first one on the property instead of the tenant; on New Invoice > Charge tenant the property can be blank. Rentec then needs the bank. Needs the matching AJCore-RA (2026-12-17, untested).
72. [x] Eviction (AJOps), replaces 69 and 71: tenants are charged by hand in Rentec. The shared Charge Tenant form (`ChargeTenantModal`: date, amount, memo, files, recurring) copies the Memo (`COURT #<file number>`), opens the tenant, then Mark charged saves the files to the tenant in Rentec; Recurring is ticked in Rentec; Refresh balances finds the charge and its payments. Rentec's API only creates expenses, which need a property or a bank, so it cannot charge a tenant. Charges posted that way show in red (2026-12-17, untested).
73. [x] Charge Tenant posts to Rentec with the tenant only, no property or bank (`records/charges`, owner's decision; Rentec's documentation asks for one of them). If Rentec refuses, or for a recurring charge, the form falls back to 72's steps. Needs the matching AJCore-RA. To check with the first one: it is on the tenant's ledger (2026-12-17, untested). First try: refused, HTTP 400 Validation failed. Now sends the Product / Service instead of an expense category, and shows Rentec's reason per field (2026-12-17, untested). **Removed, see 74.**
74. [x] Charge Tenant is entered on Rentec's Post Charge page (72), not posted: the API refuses a product (HTTP 403, category_id must be an expense category) and an expense without a property or bank (HTTP 400). `records/charges` removed (2026-12-17). Open: the Post Charge page's address, to open it directly. **Wrong, see 75.**
75. [x] Charge Tenant posts in one click (`records/charges`): tenant + "Unpaid Invoices" bank + expense category 13, no property. Tested live 2026-12-17 with $1.00: on the tenant's ledger, balance up by $1.00. Filed as an expense under Legal and Professional Fees, not as the 150 Legal Costs product. Recurring, or a refusal, uses 72's steps. Form untested. **Replaced by 76.**
76. [x] Charge Tenant is the two steps again (72), owner's decision 2026-12-17: 75 worked on the balance but made an expense transaction on a bank, not a charge (no invoice, no 150 Legal Costs). `records/charges` removed; charges posted by 75 show in red as "a transaction, not a charge". Open: the Post Charge page's address, to open it directly; asking Rentec for an API endpoint.

## CMRA: one mailbox record

46. [x] The customer page's Mailbox / VO Profile and CMRA are one record; it is checked and edited in CMRA, the customer page shows a summary (2026-12-16, untested).
47. [x] Work queue: Review documents, Update at USPS, Ready for USPS, Information missing, Entered at USPS, Closed. New customers appear before they have a PMB (2026-12-16, untested).
48. [x] Notes and history per mailbox; a replaced ID keeps its type, issuer, number and expiration (2026-12-16, untested).
49. [x] Standard file names, old documents marked OLD, files in RustFS (`AJCore_RA_CMRA_Record`) (2026-12-16, untested).
50. [ ] USPS submission: no public API found. Entered by hand in the USPS CMRA Customer Registration Database and dated here; check its user guide for a bulk upload.

## Tenants and Eviction linked

51. [x] One case list for both AJOps screens: Status column and Update status on Tenants, new status Giving time with a decide-by date (2026-12-16, untested). The list is kept encrypted in AJOps; wp-admin gets only dates and stages (item 54).
52. [x] Same dashboard numbers on both, per household; residential counts as behind from $400 (2026-12-16, untested).

## Two companies on one customer

53. [x] Business name "A LLC && B LLC": Compliance keeps one record and one annual report per company; a single "&" stays part of the name (2026-12-16, untested).
54. [x] Tenants: one line per household (same lease, or same residential property) with everyone in it and the balance once; wp-admin's Tenants tab matches AJOps: dashboard numbers, Status, column filters, header. AJOps sends case dates and stages to POST /ops/rentec/cases; statuses are still set in AJOps (2026-12-16, untested).
55. [x] Leases: roommates named under the main tenant; wp-admin Rentec has a Leases tab matching AJOps /leases, and the sync line sits at the right of the header (2026-12-16, untested).
56. [x] Leases: ending soon means 60 days for residential and 90 for suites (AJCore_RA_Suite_Sync::DUE_DAYS), also in the menu number; dashboard tiles on both screens, and the number first and in red on the AJOps and wp-admin dashboards (2026-12-16, untested).
57. [x] Rentec "Files & Leases" renamed to Files; Total Owed on Tenants is large, bold and red, on both screens (2026-12-16, untested).
58. [x] AJOpsiOS: Tenants (with the court result), Leases, CMRA (document photos), Guest Log and Reservations tabs, each one screen with details in a sheet; Customers redone; More grouped like the AJOps sidebar (2026-12-16, untested).

## Notes

- Rentec: create-only API (no update/delete except sticky notes). AJOps Rentec screens, forms and file upload exist; test with live keys. Property/tenant note screens not built.
- Message "Log Message" in Rentec records a communication; it does not send email.
