# Plan

## Phase 0 - CI baseline (this branch)

- [ ] CI files of the bootstrap commit: lint.yml (php -l, pre-commit),
      analyse.yml (phpstan, phan), test.yml (instance tests, page
      smoke), .ci/scripts, phpstan.neon.dist, .phan/config.php, the
      placeholder phpstan-baseline.neon, docs/SPECIFICATION.md, TODO.md
      and the project skill.
      Acceptance: every job starts; the analysers generate their
      baselines, commit them and pass from them.
      Done (bootstrap commit): the files landed; the whitespace and
      end-of-file cleanup of the existing files made the pre-commit
      fixers pass from the first run.
- [ ] Commit the generated baselines and re-run.
      The analyse workflow does it itself: its first run on a branch
      generates phpstan-baseline.neon and .phan/baseline.txt and
      pushes them to the branch with the workflow token (a commit
      made by that token never triggers another run, so there is no
      loop).
      Acceptance: analyse.yml green, failing only on new findings.
- [ ] Run the whole pipeline on the branch, fix what it reveals, then
      open the pull request to main.
      Acceptance: lint and test green; analyse green from the
      baselines.
- [ ] Cover the about tab (admin/about.php) with a stable marker once
      one is chosen on the rendered page.
      Acceptance: the smoke asserts it.

## Phase 1 - First instance tests

- [ ] test/phpunit with the platform bootstrap (TARGET_HTDOCS resolved
      to the htdocs of the CI instance, master.inc.php, user 1 with the
      module rights): an activation replay test first (module off,
      module on, pages still open), then one test file per behaviour.
      Acceptance: one process per file, everything touched restored in
      tearDown, no assertion on hardcoded rowids of the reference
      dataset.
      Done (first file, issue #6): test/phpunit/ThirdpartyTabTest.php
      bootstraps against the CI instance the way
      .ci/scripts/activate-module.php does (master.inc.php, user 1)
      and covers the thirdparty tab: present for the granted user,
      absent without the module right, and an activation replay
      refreshes the tab condition of llx_const that an older
      descriptor version left (Dolibarr never refreshes the row
      itself, which is how an upgraded instance lost its tab);
      the module init() drops its own _TABS_ rows before _init()
      replays insert_tabs().

## Phase 2 - Port backlog

- [ ] Lift the baselined findings by area (descriptor, class, pages,
      templates), regenerating the baselines as they shrink: the
      baseline size is the progress bar of the port.

## Phase 3 - Statement models and exports (issue #4)

- [ ] Research the common customer statement representations, keep the
      three most common as new models next to the classic layout
      (running balance, open invoices, aging) plus an "all" model.
      Done: the sources (QuickBooks statement types, Invoiced account
      statements, French balance agee pages) agree on those three;
      the models and the selector landed in FR-8.
- [ ] Model selector on the extract page and default model constant on
      the admin page, stored as EXTRAITCOMPTE_DEFAULT_MODEL.
      Done: card.php selects the model (GET, fallback to the constant,
      fallback to classic), admin/extraitcompte.php validates and saves
      it; the descriptor declares the constant. The descriptor right
      followed the pre-17 layout ([4] = module, [5] = perms), which
      Dolibarr 24 stores as the two-level right
      extraitcompte->extraitcompte->read; the page smoke proved it (the
      hasRight('extraitcompte', 'read') guard refused the granted
      user). The right is standardized to the single-level 'read'
      (key 4 of the 24 layout), the tab condition and the page guard
      both test hasRight('extraitcompte', 'read').
- [ ] PDF export on the core PDF structures with the "under all
      reserves" statement in the head of every page (FR-9).
      Done: class/ExtraitCompteExport.class.php streams the PDF through
      pdf_getInstance, pdf_pagefoot and the Dolibarr pdf_getFormat
      sizes; every model renders on its own page with the
      StatementUnderReserve line.
- [ ] XLSX export, one sheet per model (FR-10).
      Done: the same class streams the workbook through the core
      PhpSpreadsheet bootstrap (PHPEXCELNEW_PATH), one sheet per model,
      the reserve statement under each sheet title; the "all" model
      gives every report one after the other, in both exports.
- [ ] Analyse configuration: scan the core TCPDF, TCPDI and
      PhpSpreadsheet trees for the export symbols.
      Done: phpstan.neon.dist scanDirectories and .phan/config.php
      directory_list carry the four includes paths;
      .ci/dolibarr-runtime.php defines PHPEXCELNEW_PATH for the
      analysers.
      Phan follow-up: the released Phan (6.0.11) does not read
      @phpstan- annotations (that starts at 6.1.0), so the shared
      array-shape aliases are declared twice in the class doc
      comments, @phpstan-type for PHPStan and @phan-type for Phan
      (both single line, the Phan form with the = sign); the plain
      @param/@return annotations stay readable by either analyser.
      The same run lifted the two findings that were left:
      dolibarr/htdocs/user/class is now parsed for context (the User
      class behind the $user global of the page), and the matrix
      variables of getTableMatrix are initialized before the switch
      because no analyser proves the assignment on every path.

- [ ] Display polish of the statement tables, from the real PDF pages
      (issue #4 follow-up).
      Done: the classic matrix narrows the other columns so each
      payment and credit note fits on one line of the payments
      column; every displayed amount is rounded at the total
      precision of the instance (price2num 'MT'), so a fully paid
      invoice shows 0,00 instead of the 0,00000000 that price()
      produces from a float residue; the PDF header band measures
      its labels and grows when one wraps (Jours de retard), so a
      title never lands in the data rows; the row height estimates
      the wrapped lines of every cell segment.
- [ ] Running balance of the balanceforward model and classic column
      widths, from the real account of a client with credit notes
      (issue #4 follow-up).
      Done: the opening balance carries the part of the older invoices
      still unpaid at the start date, and their payments received in
      the period become movements of the period (the previous balance
      counted the remaining at the extraction date, which already
      included those payments: a double count on the reference
      account); a credit note of the period is carried by
      its own invoice row and the discount it consumes appears once,
      as the payment line of the target invoice (the dispatch of an
      avoir was counted up to three times: its invoice row, its
      credit event and its payment line); the closing balance now
      matches the classic, openitem and aging models (verified on a
      real client account, figures redacted). The classic
      report widens the reference and status columns (17 and 12 mm,
      the payments column narrows to 54 mm): an invoice reference
      and a status label never lose a character.

- [ ] Opening balance against abandoned invoices, from a second real
      extract inconsistency (follow-up of the running balance).
      Done: an invoice classified abandoned (Dolibarr status 3) is
      not due anymore, and the backtrack rule already skips it when
      it decides the start date, but the opening balance branch of
      the balanceforward model still counted its remaining at the
      start date and the payments it received in the period as
      movements: on the reference extract the closing balance was
      higher than the total due of the classic, openitem and aging
      models by exactly the abandoned part those payments had
      reduced. The opening balance branch now skips the abandoned
      invoices entirely (no balance contribution, no movement for
      their in-period payments), and
      test/phpunit/AbandonedOpeningBalanceTest.php seeds the
      regression account (a pre-period invoice abandoned after a
      partial in-period payment, a validated pre-period invoice
      still due, a partially paid invoice of the period) and asserts
      the opening balance free of the abandoned part, the movements
      free of its payment, and the closing balance equal to the
      classic total remaining due (NFR-6, SPECIFICATION 1.5).

- [ ] Currency of the amounts on every statement surface, from the
      same client reports (issue #4 follow-up).
      Done: getCurrencyLine() states the main currency of the instance
      with the label of the core dict translations and its ISO code
      (Montants en Euros (EUR)); the page prints it under the title,
      the head of every PDF page and the A5 row of every XLSX sheet
      carry it (FR-11).

- [ ] Instance test of the running balance amounts, from the same
      follow-up (issue #4).
      Done: test/phpunit/BalanceForwardAmountsTest.php seeds a third
      party through the core classes with the regression account of
      the balance fix (an older invoice paid inside the period, a
      settled older invoice, a partially paid invoice of the period,
      a credit note consumed as a discount) and asserts the opening
      balance, the movements counted once, the running balances
      cent-exact and the closing balance equal to the classic total
      remaining due (NFR-6); the fixture deletes everything it
      created. The statement is a financial document its reader
      relies on in court.

## Later / on demand

- A matrix leg on another Dolibarr series, if the module must support
  one.
- A test of the quarter-backtrack rule (FR-4) against seeded invoice
  dates, as a PHPUnit file with its own fixtures.
- Instance tests of the exports against the CI instance (the exports
  are exercised by the analyser paths first).
