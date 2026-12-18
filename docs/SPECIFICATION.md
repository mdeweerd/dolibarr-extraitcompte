# Specification - extraitcompte

Baseline specification of the behaviour of the ExtraitCompte module,
updated with the statement models, the exports (1.1), the running
balance movements (1.2), the currency mention (1.3), the amounts
instance test (1.4) and the abandoned invoices of the opening
balance (1.5): the document states what exists and is the
reference for every commit and test.
Anything not stated here is out of scope.

## Purpose and context

ExtraitCompte adds an account extract tab to third parties: the
invoices and payments of a client from a start date, presented as one
of four statement models (classic invoice detail, running balance,
open invoices, aging report) or all of them at once, with a copy/print
presentation and PDF and XLSX exports. It is a Dolibarr module
(descriptor: core/modules/modExtraitCompte.class.php, module id
104201) deployed as htdocs/custom/extraitcompte.

## Hard constraints

- Target platform: current Dolibarr (the CI exercises it against
  24.x with PHP 8.3).
- No SQL schema of its own (sql/extraitcompte.sql is a placeholder); no
  core file modification; the tab and the pages only.
- Activation must stay replayable (idempotent statements and guards).
- The PDF export reuses the core PDF structures (pdf.lib.php helpers,
  TCPDF instance through pdf_getInstance, pdf_pagefoot) and the XLSX
  export reuses the core PhpSpreadsheet bootstrap
  (PHPEXCELNEW_PATH, export_excel2007 idioms); no bundled library.

## Roles

- Dolibarr administrator: activates the module, reads the admin pages,
  sets the default statement model.
- User holding the extraitcompte read right: opens the tab of a third
  party, selects the model, runs the exports.

## Functional requirements

- FR-1 Third-party tab "ExtraitCompte" on every societe card
  (descriptor tabs), gated by the module read right, pointing to
  /extraitcompte/card.php?id=__ID__. The tab condition lives in a
  llx_const row that Dolibarr never refreshes, so the module
  activation rewrites it with the condition of the current descriptor
  (an instance upgraded from an older version keeps its tab).
- FR-2 Account extract page (card.php): invoices and payments of the
  client from a start date, with the running balance
  (class/ExtraitCompte.class.php, displayExtraitCompte).
- FR-3 Start date filter: a date field on the page (start_date), an
  "all dates" mode (all_dates); the default start is the first day of
  the previous quarter (getFirstDayOfPreviousTrimester).
- FR-4 Backtrack rule: when an unpaid invoice predates the start date,
  the extract starts at that invoice date instead. Exception: the
  running balance model (balanceforward) shows the opening balance at
  the start date instead of backtracking, because its movements
  restart from that balance. The opening balance carries the part of
  the older invoices still unpaid at the start date; the payments they
  receive during the period are movements of the period. An invoice
  classified abandoned (Dolibarr status 3) is not due anymore: it
  feeds neither the opening balance nor any movement, not even for
  the payments it still receives in the period, the same way the
  backtrack rule skips it.
- FR-5 Copy button (clipboard) and print stylesheet on the extract
  table.
- FR-6 Admin page (admin/extraitcompte.php) with the module status;
  about tab (admin/about.php).
- FR-7 Permissions: "Lire les extraits de compte", the single-level
  module right read ($user->rights->extraitcompte->read,
  hasRight('extraitcompte', 'read')) gates the page and the exports;
  "Envoyer l'extrait de compte par courriel", the single-level module
  right send ($user->rights->extraitcompte->send,
  hasRight('extraitcompte', 'send')), gates the send-by-email action
  and its button: the action requires both rights plus the CSRF token.
- FR-8 Statement models: classic (invoice detail, the 1.0 layout,
  ending with the total row of its matrix - RowTotal, totals HT/TVA/
  TTC/paid and the total remaining due - so the page shows the same
  totals as the PDF and XLSX exports),
  balanceforward (opening balance, movements with a running balance,
  closing balance), openitem (unpaid invoices with due date and days
  late), aging (amounts bucketed by days past due: not due, 1-30,
  31-60, 61-90, over 90) and all (every model rendered one after the
  other). The page offers a model selector; the default model is a
  module constant (EXTRAITCOMPTE_DEFAULT_MODEL) set on the admin page;
  an unknown model value falls back to the default.
  In the running balance model, a credit note is carried by its own
  invoice row and a discount consumed on an invoice appears once, as
  the payment line of the target invoice: a discount never adds a
  second movement.
- FR-9 PDF export: a button on the page streams a PDF built with the
  core PDF structures (pdf.lib.php, TCPDF, pdf_pagefoot), one model
  report per page, with the "under all reserves" statement
  (StatementUnderReserve) in the head of every page. The classic
  report prints every payment and credit note of an invoice on its own
  line in the payments column: the other columns are narrowed so a
  payment line fits without wrapping. The reference and status
  columns fit their longest value (invoice reference, status label)
  on one line. A column header that wraps
  enlarges the header band of the table, never the data rows: the band
  grows and the data always start below the tallest header.
- FR-10 XLSX export: a button on the page streams a spreadsheet built
  with the core PhpSpreadsheet, one sheet per model, the reserve
  statement under the sheet title. The data range of every sheet has
  wrapText on, so the line breaks of the multi-line cells (the payments
  column of the classic model) are visible in Excel. The columns are
  sized to their longest cell, except the date column of a sheet,
  which keeps the width of the column next to it (the reference column
  of the classic, open item and debt statement models): the header
  lines of rows 1 to 5 overflow into the empty cells next to them and
  do not widen the date column.
- FR-11 Currency of the amounts: every model states the main currency
  of the instance once, with the label of the currency and its ISO
  code ("Montants en Euros (EUR)" in the document language): under
  the title of the page, in the head of every PDF page and under the
  title of every XLSX sheet. Invoice totals and payments are recorded
  in the main currency of the instance.
- FR-14 Debt statement model (debtstatement): the état de dettes French
  courts ask a creditor to produce to prove a debt (requête en
  injonction de payer, déclaration de créance in a collective
  proceeding): every document of the period listed with its date,
  reference, due date, TTC amount, amount paid on it and remaining
  due - paid documents stay listed, the court reads the whole account
  - and a total row carrying the solde dû (ColTotalDue). Available on
  the page, in the model selector, in 'all', and in the PDF and XLSX
  exports like every other model.
- FR-12 Draft documents excluded: an invoice in draft status appears
  in no statement model (page, PDF, XLSX) and never triggers the
  backtrack rule of FR-4 (class/ExtraitCompte.class.php,
  prepareExtraitCompte and findEarliestUnpaidInvoiceDate skip
  Facture::STATUS_DRAFT).
- FR-13 Send by email: a button on the page, shown and accepted only
  with the read and send rights (FR-7), action send_email with the CSRF
  token checked like the exports, generates the PDF of the selected model.
  The rights are enforced at every layer, not only on the button: the
  send_email action checks them before anything, and attachStatementPdf
  (class/ExtraitCompteExport.class.php) checks them again itself, so
  the PDF generation and the ECM attachment cannot happen without
  them - and without the attached file, no email carrying the
  statement can be built or sent.
  and attaches it to the thirdparty before any mail is built, so a
  copy stays on the card: the file lands in the thirdparty document
  directory and is indexed in the ECM (llx_ecm_files with
  src_object_type 'societe'). Its name starts with the day date and
  carries the ECM id just before the extension, the rest is the
  export base name unchanged: {Y-m-d}_{base}_{ecm_id}.pdf. The page
  then opens the mail form of the thirdparty card
  (societe/card.php?action=presend, without mode=init so the attached
  files are kept) with the generated file already attached under the
  'thi{id}' track id.

## Non-functional requirements

- NFR-1 Activation replay: activating an already-activated module
  replays without error; it rewrites the module tab constants so they
  match the current descriptor, and it stays otherwise idempotent.
- NFR-2 CSRF: every POST form carries the token; the export actions
  check the token before streaming.
- NFR-3 Translations: every UI string in the lang files (fr_FR first,
  en_US second); no hardcoded string in the pages or the exports.
- NFR-4 CI: lint (php -l, pre-commit), static analysis (phpstan, phan,
  from generated baselines, scanning the core TCPDF, TCPDI and
  PhpSpreadsheet trees for symbols), instance tests and page smoke
  against a real Dolibarr - see .github/workflows.
- NFR-5 Amount display: every amount displayed by the statement (page
  and exports) is rounded at the total precision of the instance
  (price2num 'MT'); a fully paid invoice whose float difference
  leaves a residue shows 0,00, never the 0,00000000 that price()
  produces from that residue.
- NFR-6 Amount correctness under test: instance tests
  (test/phpunit/BalanceForwardAmountsTest.php,
  test/phpunit/AbandonedOpeningBalanceTest.php) seed a third party
  through the core classes (Facture, Paiement, DiscountAbsolute) and
  assert the statement amounts cent-exact, whatever the language and
  the currency of the instance: the opening balance (part of the older
  invoices still due at the start date, never the part of an
  abandoned invoice nor the payment it receives in the period), each
  movement counted once
  (the credit note of the period and its consumed discount included),
  and the closing balance equal to the total remaining due of the
  classic model. The statement is a financial document its reader
  relies on in court; the fixture deletes everything it created.

## Acceptance criteria summary

Activation on a Dolibarr 24.0.4 demo instance succeeds; the extract tab
page of a demo third party and the admin pages answer 200 with their
marker and no PHP error; every model renders; both exports stream a
file; the pre-commit hooks pass over the whole tree; the analysers pass
from their committed baselines and fail on new findings.

## Out of scope

- Objects other than client invoices and payments (credits, standing
  orders, supplier side).
- Multi-entity specifics.
- Verifying the print rendering pixel-perfect in CI (the page is
  smoked, the printed layout is not).
- Attachments of the exports to third party documents or emails.
