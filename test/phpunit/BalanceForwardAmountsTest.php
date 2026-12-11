<?php
/* Copyright (C) 2026 MDW <mdeweerd@users.noreply.github.com>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 */
/**
 * \file    test/phpunit/BalanceForwardAmountsTest.php
 * \brief   Instance test of the running balance amounts of the
 *          balanceforward model (FR-4, FR-8): the statement is a
 *          financial document its reader relies on in court, so the
 *          balances are asserted cent-exact on a seeded account. The
 *          fixture reproduces the two dispatches the pre-fix code got
 *          wrong: a pre-period invoice paid inside the period (its
 *          payment is a movement of the period, never a part of the
 *          opening balance) and a credit note of the period consumed as
 *          a discount (carried once by its own invoice row, its
 *          discount shown once as the payment line of the target
 *          invoice).
 *
 *          The rows are written by the core classes themselves
 *          (Facture::create + addline + validate, Paiement::create,
 *          DiscountAbsolute), so they carry exactly the field values a
 *          production instance writes; everything the fixture creates
 *          is deleted in tearDownAfterClass, whatever the tests found.
 *
 *          Bootstraps against the Dolibarr instance of test.yml the
 *          way ThirdpartyTabTest does, at file scope so the handles
 *          master.inc.php assigns become globals.
 */

use PHPUnit\Framework\TestCase;

$htdocs = getenv('DOLIBARR_HTDOCS');
if ($htdocs && is_file($htdocs.'/master.inc.php')) {
	require_once $htdocs.'/master.inc.php';
	require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
	require_once DOL_DOCUMENT_ROOT.'/compta/paiement/class/paiement.class.php';
	require_once DOL_DOCUMENT_ROOT.'/core/class/discount.class.php';
	require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
	require_once DOL_DOCUMENT_ROOT.'/user/class/user.class.php';
}

class BalanceForwardAmountsTest extends TestCase
{
	/** @var string Fixed start date of the statement under test */
	private const START = '2026-01-01';

	/** @var DoliDB Database handler of the CI instance */
	private static $db;

	/** @var int Thirdparty id seeded by the fixture */
	private static $socid = 0;

	/** @var array<int,int> Invoice ids created by the fixture */
	private static $invoice_ids = array();

	/** @var array<int,int> Payment ids created by the fixture */
	private static $payment_ids = array();

	/** @var array<int,int> Discount ids created by the fixture */
	private static $discount_ids = array();

	/** @var array<int,int> rights_def ids granted to the CI user, revoked in tearDownAfterClass */
	private static $granted_rights = array();

	/** @var User|null CI user loaded with the rights the fixture needs */
	private static $ciuser;

	/** @var string|null Saved state of the blockedlog module of the instance, restored in tearDownAfterClass */
	private static $blockedlog_state = null;

	/** @var bool */
	private static $fixture_ready = false;

	public static function setUpBeforeClass(): void
	{
		if (empty($GLOBALS['db']) || !is_object($GLOBALS['db'])) {
			self::fail('DOLIBARR_HTDOCS must point at the htdocs of a Dolibarr instance (see .github/workflows/test.yml)');
		}
		self::$db = $GLOBALS['db'];
	}

	public static function tearDownAfterClass(): void
	{
		if (!isset(self::$db) || !is_object(self::$db)) {
			return;
		}
		// Dependency order, on the exact ids the fixture recorded, so
		// the cleanup runs whatever the tests above found.
		self::deleteRows('societe_remise_except', 'rowid', self::$discount_ids);
		self::deleteRows('paiement_facture', 'fk_paiement', self::$payment_ids);
		self::deleteRows('paiement', 'rowid', self::$payment_ids);
		self::deleteRows('facture_extrafields', 'fk_object', self::$invoice_ids);
		self::deleteRows('facturedet', 'fk_facture', self::$invoice_ids);
		self::deleteRows('facture', 'rowid', self::$invoice_ids);
		if (self::$socid > 0) {
			self::deleteRows('actioncomm', 'fk_soc', array(self::$socid));
			self::deleteRows('societe_extrafields', 'fk_object', array(self::$socid));
			self::deleteRows('societe', 'rowid', array(self::$socid));
		}
		if (!empty(self::$granted_rights)) {
			$user = new User(self::$db);
			$user->fetch(1);
			foreach (self::$granted_rights as $rightid) {
				$user->delrights($rightid, '', '', 0, 1);
			}
		}
		if (self::$blockedlog_state !== null) {
			global $conf;
			$conf->modules['blockedlog'] = self::$blockedlog_state;
			self::$blockedlog_state = null;
		}
	}

	/**
	 * Statement data of the balanceforward model on the seeded
	 * account, from the fixed start date.
	 */
	private function balanceForwardData(): array
	{
		self::ensureFixture();

		// Facture::liste_array() reads the rights of the global user
		// of the process: run as the CI user the fixture loaded.
		global $user;
		$user = self::$ciuser;

		dol_include_once('extraitcompte/class/ExtraitCompte.class.php');
		self::assertTrue(class_exists('ExtraitCompte'), 'ExtraitCompte cannot be loaded from the deployed module');

		$extrait = new ExtraitCompte(self::$db);
		$data = $extrait->prepareExtraitCompte(self::$socid, self::START, false, 'balanceforward');
		self::assertIsArray($data, 'prepareExtraitCompte returned no statement data for the seeded account');
		self::assertSame(self::START, (string) $data['start'], 'the balanceforward model must keep the requested start date (FR-4 exception)');

		return $data;
	}

	public function testOpeningBalanceCarriesThePartStillDueAtTheStartDate(): void
	{
		$data = $this->balanceForwardData();

		self::assertEqualsWithDelta(
			1000.0,
			(float) $data['opening_balance'],
			0.001,
			'the opening balance must carry the part of the pre-period invoices still due at the start date (their in-period payments are movements of the period, never a part of the balance at the start)'
		);
		self::assertSame(1, (int) $data['opening_count'], 'only the invoice still due at the start date feeds the opening balance: the one paid before the start date is settled and adds nothing');
		self::assertCount(1, $data['opening_events'], 'exactly one movement must come from the older invoices: their payment received in the period');
		self::assertEqualsWithDelta(-400.0, (float) $data['opening_events'][0]['amount'], 0.001, 'the movement of an older invoice must be its in-period payment, counted once');
	}

	public function testTheCreditNoteOfThePeriodIsCarriedOnce(): void
	{
		$data = $this->balanceForwardData();

		self::assertCount(2, $data['lines'], 'the period holds the invoice and the credit note only: the pre-period invoices live in the opening balance');

		$creditnote_line = null;
		$target_line = null;
		foreach ($data['lines'] as $line) {
			if ((float) $line['total_ttc'] < 0.0) {
				$creditnote_line = $line;
			} elseif ((float) $line['total_ttc'] > 0.0) {
				$target_line = $line;
			}
		}
		self::assertNotNull($creditnote_line, 'the credit note of the period must be carried by its own invoice row');
		self::assertNotNull($target_line, 'the invoice of the period must be carried by its own invoice row');
		self::assertEqualsWithDelta(-100.0, (float) $creditnote_line['total_ttc'], 0.001, 'the credit note row must carry the amount of the credit note, stored negative by Dolibarr');

		// The discount consumed on the invoice of the period appears
		// once, as the payment line of the target invoice: Dolibarr
		// lists the consumed discount with the credit note as its
		// reference, and a second movement here was the second count
		// of the pre-fix code.
		$from_creditnote = 0;
		foreach ($target_line['payments'] as $payment) {
			if ((string) $payment['ref'] === (string) $creditnote_line['ref']) {
				$from_creditnote++;
			}
		}
		self::assertSame(1, $from_creditnote, 'the discount consumed must appear exactly once, as the payment line of the target invoice');
	}

	public function testTheRunningBalanceRowsSumToTheClosingBalance(): void
	{
		$data = $this->balanceForwardData();

		$extrait = new ExtraitCompte(self::$db);
		$matrix = $extrait->getTableMatrix($data, 'balanceforward');

		// One opening row plus four movements, in chronological order:
		// the invoice of the period (+500), the in-period payment of
		// the older invoice (-400), the payment of the invoice of the
		// period (-200) and the credit note (-100). A double count of
		// the older payment or of the discount adds a row, and a wrong
		// dispatch shifts every balance after it: the exact shape is
		// part of the contract.
		self::assertCount(5, $matrix['rows'], 'the matrix must hold the opening row and exactly four movement rows');
		$expected_balances = array(1000.0, 1500.0, 1100.0, 900.0, 800.0);
		foreach ($matrix['rows'] as $index => $row) {
			self::assertSame(
				self::amountCell($expected_balances[$index]),
				(string) $row[4],
				'the running balance of matrix row '.(int) $index.' is wrong'
			);
		}
		// The opening balance (1000) sits in the debit column of the
		// first line, so debit - credit = balance holds on every row;
		// the first line is marked italic to tell it from the movements.
		self::assertSame(self::amountCell(1000.0), (string) $matrix['rows'][0][2], 'the opening balance must sit in the debit column of the first line');
		self::assertSame('', (string) $matrix['rows'][0][3], 'the credit column of the first line stays empty when the opening balance is a debit');
		self::assertSame('I', (string) ($matrix['row_styles'][0] ?? ''), 'the opening line must be marked italic');
		self::assertSame(self::amountCell(1500.0), (string) $matrix['total'][2], 'the debit total must carry the opening balance (1000) plus the movements of the period (500)');
		self::assertSame(self::amountCell(700.0), (string) $matrix['total'][3], 'the credit total of the period is wrong');
		self::assertSame(self::amountCell(800.0), (string) $matrix['total'][4], 'the closing balance of the period is wrong');
	}

	public function testTheClosingBalanceAgreesWithTheClassicModel(): void
	{
		$data = $this->balanceForwardData();

		$extrait = new ExtraitCompte(self::$db);
		$matrix = $extrait->getTableMatrix($data, 'balanceforward');

		// The classic model backtracks to the oldest unpaid invoice
		// (FR-4), so its total remaining due covers the same account
		// as the closing balance of the running balance: the two
		// models must agree to the cent on the seeded account.
		$classic = $extrait->prepareExtraitCompte(self::$socid, self::START, false, 'classic');
		self::assertIsArray($classic, 'prepareExtraitCompte returned no statement data for the classic model');
		self::assertEqualsWithDelta(
			800.0,
			(float) $classic['total_remaining'],
			0.001,
			'the classic total remaining due of the seeded account is wrong'
		);
		self::assertSame(
			self::amountCell(800.0),
			(string) $matrix['total'][4],
			'the closing balance of the running balance must equal the total remaining due of the classic model'
		);
	}

	/**
	 * The expected rendering of an amount cell: the module formats
	 * through price() after rounding at the total precision of the
	 * instance, so the test computes its expectation the same way,
	 * whatever the language or the currency of the instance.
	 */
	private static function amountCell(float $amount): string
	{
		return price((float) price2num($amount, 'MT'));
	}

	/**
	 * Build the fixture once for the whole class: a fresh thirdparty
	 * with the account of the regression case, all dates in the past
	 * of the fixed start date and of today.
	 */
	private static function ensureFixture(): void
	{
		if (self::$fixture_ready) {
			return;
		}
		self::$fixture_ready = true;

		$user = new User(self::$db);
		self::assertGreaterThan(0, $user->fetch(1), 'user 1 of the CI instance cannot be fetched');
		$user->loadRights();

		// Facture::validate() checks facture:creer, and the advanced
		// right facture:invoice_advance:validate when the instance
		// runs with MAIN_USE_ADVANCED_PERMS (the demo data of the CI
		// does); Facture::liste_array() filters on societe:client:voir
		// for a user without it; an admin does not hold a right
		// implicitly. Grant what is missing and revoke in
		// tearDownAfterClass.
		self::ensureUserRight($user, 'facture', 'creer', '');
		self::ensureUserRight($user, 'facture', 'invoice_advance', 'validate');
		self::ensureUserRight($user, 'societe', 'client', 'voir');
		self::$ciuser = $user;

		// The unalterable log of the CI demo instance cannot sign
		// anything: its HMAC key is crypted with the instance-unique
		// key of the machine that built the dump, and its decryption
		// fails on the runner, so every tracked trigger of the module
		// fails there (the payment creation below is one). The trigger
		// runner skips the triggers of a module its isModEnabled()
		// does not see, so the fixture disables the module in memory
		// for its own writes only and restores it in
		// tearDownAfterClass: no row the statement reads comes from
		// the blocked log anyway.
		global $conf;
		if (!empty($conf->modules['blockedlog'])) {
			self::$blockedlog_state = $conf->modules['blockedlog'];
			unset($conf->modules['blockedlog']);
		}

		$societe = new Societe(self::$db);
		$societe->name = 'ExtraitCompte Amounts Test';
		$societe->client = 1;
		// The customer code check of Societe::create() runs through the
		// numbering module of the instance (SOCIETE_CODECLIENT_ADDON),
		// and an instance that requires a customer code
		// (MAIN_COMPANY_CODE_ALWAYS_REQUIRED, the demo data of the CI
		// does) rejects a customer without one: build it the way
		// societe/card.php fills the creation form.
		$module = getDolGlobalString('SOCIETE_CODECLIENT_ADDON');
		if ($module) {
			dol_include_once('/core/modules/societe/'.$module.'.php');
			$mod = new $module(self::$db);
			$next = $mod->getNextValue($societe, 0);
			if (is_string($next) && $next !== '') {
				$societe->code_client = $next;
			} elseif (getDolGlobalString('MAIN_COMPANY_CODE_ALWAYS_REQUIRED') || empty($mod->code_null)) {
				$societe->code_client = 'ECAMOUNTS';
			}
		}
		$result = $societe->create($user);
		self::assertGreaterThan(0, $result, 'cannot create the thirdparty: '.implode(', ', array_filter(array_merge(array((string) $societe->error), (array) $societe->errors))));
		self::$socid = (int) $result;

		// Pre-period invoice still due at the start date, paid inside
		// the period: 1000 due at the start, 400 received later.
		$older = self::createInvoice($user, Facture::TYPE_STANDARD, '2025-11-15', 100.0, 10.0);
		self::createPayment($user, $older, '2026-02-10', 400.0);

		// Pre-period invoice paid before the start date: it feeds no
		// opening balance and no movement at all.
		$paid_old = self::createInvoice($user, Facture::TYPE_STANDARD, '2025-12-01', 100.0, 3.0);
		self::createPayment($user, $paid_old, '2025-12-20', 300.0);

		// Invoice of the period, partially paid in the period.
		$current = self::createInvoice($user, Facture::TYPE_STANDARD, '2026-01-20', 100.0, 5.0);
		self::createPayment($user, $current, '2026-02-15', 200.0);

		// Credit note of the period, consumed as a discount on the
		// invoice above.
		$creditnote = self::createInvoice($user, Facture::TYPE_CREDIT_NOTE, '2026-03-01', 10.0, 10.0);
		self::assertEqualsWithDelta(-100.0, (float) $creditnote->total_ttc, 0.001, 'the credit note total is not stored negative: Dolibarr negates the lines of a credit note');

		$discount = new DiscountAbsolute(self::$db);
		$discount->socid = self::$socid;
		$discount->description = 'ExtraitCompte amounts test discount';
		$discount->datec = strtotime('2026-03-01');
		$discount->amount_ht = 100.0;
		$discount->amount_tva = 0.0;
		$discount->amount_ttc = 100.0;
		$discount->tva_tx = 0.0;
		$discount->fk_facture_source = (int) $creditnote->id;
		$result = $discount->create($user);
		self::assertGreaterThan(0, $result, 'cannot create the discount: '.(string) $discount->error);
		self::$discount_ids[] = (int) $result;
		$result = $discount->link_to_invoice(0, (int) $current->id);
		self::assertGreaterThan(0, $result, 'cannot link the discount to the target invoice: '.(string) $discount->error);
	}

	/**
	 * Grant a right to the CI user when it does not hold it yet; the
	 * rights_def id is recorded for the revoke in tearDownAfterClass.
	 */
	private static function ensureUserRight(User $user, string $module, string $perms, string $subperms): void
	{
		if ((bool) $user->hasRight($module, $perms, $subperms)) {
			return;
		}

		global $conf;

		$sql = 'SELECT id FROM '.MAIN_DB_PREFIX.'rights_def'
			.' WHERE module = \''.self::$db->escape($module).'\''
			.' AND perms = \''.self::$db->escape($perms).'\'';
		if ($subperms !== '') {
			$sql .= ' AND subperms = \''.self::$db->escape($subperms).'\'';
		} else {
			$sql .= ' AND (subperms IS NULL OR subperms = \'\')';
		}
		$sql .= ' AND entity = '.((int) $conf->entity)
			.' ORDER BY id LIMIT 1';
		$resql = self::$db->query($sql);
		self::assertNotFalse($resql, 'cannot read llx_rights_def: '.self::$db->lasterror());
		$obj = self::$db->fetch_object($resql);
		self::$db->free($resql);
		self::assertNotNull($obj, 'the '.$module.':'.$perms.':'.$subperms.' right is absent from llx_rights_def');

		self::$granted_rights[] = (int) $obj->id;
		$user->addrights((int) $obj->id, '', '', (int) $conf->entity, 1);
		$user->clearrights();
		$user->loadRights();
		self::assertTrue((bool) $user->hasRight($module, $perms, $subperms), 'granting '.$module.':'.$perms.':'.$subperms.' to the CI user failed');
	}

	/**
	 * Create a validated invoice with one free line, on the seeded
	 * thirdparty; the id is recorded for the cleanup.
	 */
	private static function createInvoice(User $user, int $type, string $date, float $unitprice, float $qty): Facture
	{
		$facture = new Facture(self::$db);
		$facture->socid = self::$socid;
		$facture->type = $type;
		$facture->date = strtotime($date);
		$facture->date_lim_reglement = strtotime($date);
		$result = $facture->create($user);
		self::assertGreaterThan(0, $result, 'cannot create the invoice: '.implode(', ', array_filter(array_merge(array((string) $facture->error), (array) $facture->errors))));
		self::$invoice_ids[] = (int) $facture->id;

		$result = $facture->addline('Amount test line', $unitprice, $qty, 0);
		self::assertGreaterThan(0, $result, 'cannot add the invoice line: '.(string) $facture->error);

		// validate() runs with its documented notrigger argument: the
		// rows the statement reads (reference, status, lines, amounts)
		// are all written before the trigger calls, and the trigger
		// chain of the CI instance on BILL_VALIDATE (unalterable log of
		// the demo data, agenda events) only fills side tables the
		// statement never reads.
		$result = $facture->validate($user, '', 0, 1);
		self::assertGreaterThan(
			0,
			$result,
			'cannot validate the invoice: '.implode(', ', array_filter(array_merge(array((string) $facture->error), (array) $facture->errors, array((string) self::$db->lasterror()))))
		);

		return $facture;
	}

	/**
	 * Create a payment on an invoice, without a bank line (the
	 * statement reads llx_paiement only); the id is recorded for the
	 * cleanup.
	 */
	private static function createPayment(User $user, Facture $invoice, string $date, float $amount): void
	{
		$paiement = new Paiement(self::$db);
		$paiement->amounts = array((int) $invoice->id => $amount);
		$paiement->datepaye = strtotime($date);
		$paiement->paiementid = self::paymentModeId();
		$paiement->num_payment = 'ExtraitCompte test';
		$result = $paiement->create($user);
		self::assertGreaterThan(
			0,
			$result,
			'cannot create the payment: '.implode(', ', array_filter(array_merge(array((string) $paiement->error), (array) $paiement->errors, array((string) self::$db->lasterror()))))
		);
		self::$payment_ids[] = (int) $paiement->id;
	}

	/**
	 * Id of any active payment mode of the instance: llx_paiement.fk_paiement
	 * must reference llx_c_paiement for the payment list join.
	 */
	private static function paymentModeId(): int
	{
		$resql = self::$db->query('SELECT id FROM '.MAIN_DB_PREFIX.'c_paiement WHERE active = 1 ORDER BY id LIMIT 1');
		self::assertNotFalse($resql, 'cannot read llx_c_paiement: '.self::$db->lasterror());
		$obj = self::$db->fetch_object($resql);
		self::$db->free($resql);
		self::assertNotNull($obj, 'the instance holds no active payment mode');
		return (int) $obj->id;
	}

	/**
	 * Delete rows by id on a table that exists, and report a missing
	 * table or a failed delete on STDERR: a cleanup must not mask the
	 * result of the tests, but it must not fail silently either.
	 */
	private static function deleteRows(string $table, string $column, array $ids): void
	{
		if (empty($ids)) {
			return;
		}
		$prefixed = MAIN_DB_PREFIX.$table;
		$resql = self::$db->query('SHOW TABLES LIKE \''.$prefixed.'\'');
		if (!$resql) {
			fwrite(STDERR, 'cleanup: table lookup failed on '.$prefixed.': '.self::$db->lasterror()."\n");
			return;
		}
		if (self::$db->num_rows($resql) === 0) {
			self::$db->free($resql);
			fwrite(STDERR, 'cleanup: table '.$prefixed.' does not exist'."\n");
			return;
		}
		self::$db->free($resql);

		$ids = array_map('intval', $ids);
		$sql = 'DELETE FROM '.$prefixed.' WHERE '.$column.' IN ('.implode(',', $ids).')';
		if (!self::$db->query($sql)) {
			fwrite(STDERR, 'cleanup: delete failed on '.$prefixed.': '.self::$db->lasterror()."\n");
		}
	}
}
