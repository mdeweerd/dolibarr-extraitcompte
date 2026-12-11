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
 * \file    test/phpunit/SharedPaymentSingleLineTest.php
 * \brief   Instance test of the running balance model (balanceforward,
 *          "solde progressif"): one payment split over several invoices
 *          of the period appears as a single movement line, carrying
 *          the sum of its allocations, so the running balance stays
 *          exact and the statement never lists the same payment
 *          twice.
 *
 *          Dolibarr stores one paiement_facture row per allocation,
 *          and Facture::getListOfPayments() returns one row per
 *          allocation with the same payment reference: without the
 *          merge, the balanceforward matrix wrote one line per
 *          invoice the payment settles.
 *
 *          The rows are written by the core classes themselves
 *          (Facture::create + addline + validate, Paiement::create
 *          with several amounts), so they carry exactly the field
 *          values a production instance writes; everything the
 *          fixture creates is deleted in tearDownAfterClass, whatever
 *          the tests found.
 *
 *          Bootstraps against the Dolibarr instance of test.yml the
 *          way BalanceForwardAmountsTest does, at file scope so the
 *          handles master.inc.php assigns become globals.
 */

use PHPUnit\Framework\TestCase;

$htdocs = getenv('DOLIBARR_HTDOCS');
if ($htdocs && is_file($htdocs.'/master.inc.php')) {
	require_once $htdocs.'/master.inc.php';
	require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
	require_once DOL_DOCUMENT_ROOT.'/compta/paiement/class/paiement.class.php';
	require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
	require_once DOL_DOCUMENT_ROOT.'/user/class/user.class.php';
}

class SharedPaymentSingleLineTest extends TestCase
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

	/** @var string|null Reference of the payment split over the two invoices */
	private static $shared_payment_ref = null;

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
	 * The running balance matrix of the seeded account, from the fixed
	 * start date.
	 */
	private function balanceForwardMatrix(): array
	{
		self::ensureFixture();

		// Facture::liste_array() reads the rights of the global user
		// of the process: run as the CI user the fixture loaded.
		global $user, $langs;
		$user = self::$ciuser;

		// The web page loads the module lang domain (the movement
		// labels are translated there); the phpunit process does not,
		// and a missing key renders as the bare key, without its %s
		// parameter: load it so the labels carry the payment ref.
		$langs->load('extraitcompte@extraitcompte');

		dol_include_once('extraitcompte/class/ExtraitCompte.class.php');
		self::assertTrue(class_exists('ExtraitCompte'), 'ExtraitCompte cannot be loaded from the deployed module');

		$extrait = new ExtraitCompte(self::$db);
		$data = $extrait->prepareExtraitCompte(self::$socid, self::START, false, 'balanceforward');
		self::assertIsArray($data, 'prepareExtraitCompte returned no statement data for the seeded account');

		return $extrait->getTableMatrix($data, 'balanceforward');
	}

	public function testTheSharedPaymentIsASingleMovementLine(): void
	{
		$matrix = $this->balanceForwardMatrix();

		self::assertNotNull(self::$shared_payment_ref, 'the fixture must record the reference of the shared payment');

		// One opening row, one row per invoice of the period and ONE
		// row for the payment, whatever the number of invoices it
		// settles: the pre-fix code wrote one line per allocation.
		self::assertCount(4, $matrix['rows'], 'the matrix must hold the opening row, the two invoice rows and a single row for the shared payment');

		$payment_rows = array();
		foreach ($matrix['rows'] as $row) {
			if (strpos((string) $row[1], (string) self::$shared_payment_ref) !== false) {
				$payment_rows[] = $row;
			}
		}
		self::assertCount(1, $payment_rows, 'the same payment must appear as a single line of the running balance');
		self::assertSame('', (string) $payment_rows[0][2], 'a payment line carries no debit');
		self::assertSame(
			self::amountCell(200.0),
			(string) $payment_rows[0][3],
			'the single payment line must carry the sum of its allocations (60 + 140), not one part only'
		);
	}

	public function testTheRunningBalanceStaysExactWithTheSinglePaymentLine(): void
	{
		$matrix = $this->balanceForwardMatrix();

		// Opening 0, +100 (invoice A), +200 (invoice B), -200 (the
		// shared payment as one line): the closing balance equals the
		// 100 still due, the same total as the classic model.
		// A zero opening balance fills neither the debit nor the
		// credit of the first line.
		self::assertSame('', (string) $matrix['rows'][0][2], 'a zero opening balance fills no debit on the first line');
		self::assertSame('', (string) $matrix['rows'][0][3], 'a zero opening balance fills no credit on the first line');
		$expected_balances = array(0.0, 100.0, 300.0, 100.0);
		foreach ($matrix['rows'] as $index => $row) {
			self::assertSame(
				self::amountCell($expected_balances[$index]),
				(string) $row[4],
				'the running balance of matrix row '.(int) $index.' is wrong'
			);
		}
		self::assertSame(self::amountCell(300.0), (string) $matrix['total'][2], 'the debit total of the period is wrong');
		self::assertSame(self::amountCell(200.0), (string) $matrix['total'][3], 'the credit total of the period is wrong');
		self::assertSame(self::amountCell(100.0), (string) $matrix['total'][4], 'the closing balance of the period is wrong');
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
	 * with two invoices of the period settled by ONE payment split
	 * over both (60 on the first, 140 on the second).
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
		$societe->name = 'ExtraitCompte Shared Payment Test';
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
				$societe->code_client = 'ECSHARED';
			}
		}
		$result = $societe->create($user);
		self::assertGreaterThan(0, $result, 'cannot create the thirdparty: '.implode(', ', array_filter(array_merge(array((string) $societe->error), (array) $societe->errors))));
		self::$socid = (int) $result;

		// Two invoices of the period.
		$first = self::createInvoice($user, '2026-01-10', 100.0);
		$second = self::createInvoice($user, '2026-01-15', 200.0);

		// ONE payment of 200, split over both invoices: 60 settles the
		// first, 140 the second. getListOfPayments() then lists the
		// same payment reference once per invoice.
		self::createSharedPayment($user, array((int) $first->id => 60.0, (int) $second->id => 140.0), '2026-02-01');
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
	private static function createInvoice(User $user, string $date, float $unitprice): Facture
	{
		$facture = new Facture(self::$db);
		$facture->socid = self::$socid;
		$facture->type = Facture::TYPE_STANDARD;
		$facture->date = strtotime($date);
		$facture->date_lim_reglement = strtotime($date);
		$result = $facture->create($user);
		self::assertGreaterThan(0, $result, 'cannot create the invoice: '.implode(', ', array_filter(array_merge(array((string) $facture->error), (array) $facture->errors))));
		self::$invoice_ids[] = (int) $facture->id;

		$result = $facture->addline('Shared payment test line', $unitprice, 1, 0);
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
	 * Create ONE payment split over several invoices (one amount per
	 * invoice id, the way the payment form allocates a single bank
	 * payment), without a bank line (the statement reads llx_paiement
	 * only); the id is recorded for the cleanup and the payment
	 * reference for the assertions.
	 */
	private static function createSharedPayment(User $user, array $amounts_by_invoice, string $date): void
	{
		$paiement = new Paiement(self::$db);
		$paiement->amounts = $amounts_by_invoice;
		$paiement->datepaye = strtotime($date);
		$paiement->paiementid = self::paymentModeId();
		$paiement->num_payment = 'ExtraitCompte shared test';
		$result = $paiement->create($user);
		self::assertGreaterThan(
			0,
			$result,
			'cannot create the shared payment: '.implode(', ', array_filter(array_merge(array((string) $paiement->error), (array) $paiement->errors, array((string) self::$db->lasterror()))))
		);
		self::$payment_ids[] = (int) $paiement->id;
		self::$shared_payment_ref = (string) $paiement->ref;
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
