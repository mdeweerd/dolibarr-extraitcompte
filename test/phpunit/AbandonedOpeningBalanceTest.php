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
 * \file    test/phpunit/AbandonedOpeningBalanceTest.php
 * \brief   Instance test of the opening balance of the balanceforward
 *          model against abandoned invoices (FR-4, FR-8, NFR-6): the
 *          statement is a financial document its reader relies on in
 *          court, so the closing balance must equal the total due of
 *          the other models. The fixture reproduces the regression
 *          case of a real extract: an invoice dated before the start
 *          date, classified abandoned by Dolibarr (status 3), that
 *          still receives a payment inside the period. The pre-fix
 *          opening balance counted the abandoned part as still due at
 *          the start date and the payment as a movement of the period,
 *          which left the closing balance higher than the total due
 *          of the classic, openitem and aging models by exactly the
 *          abandoned part that payment had reduced. The backtrack rule
 *          (findEarliestUnpaidInvoiceDate) already skips such an
 *          invoice, so the running balance must skip it too: no
 *          opening balance contribution, no movement for its
 *          in-period payment.
 *
 *          The fixture also keeps one validated pre-period invoice
 *          still due at the start date, the legitimate opening
 *          balance the fix must not drop.
 *
 *          The rows are written by the core classes themselves
 *          (Facture::create + addline + validate, Paiement::create,
 *          Facture::setCanceled), so they carry exactly the field
 *          values a production instance writes; everything the
 *          fixture creates is deleted in tearDownAfterClass, whatever
 *          the tests found.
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

class AbandonedOpeningBalanceTest extends TestCase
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

	public function testTheAbandonedPreperiodInvoiceFeedsNeitherTheOpeningBalanceNorTheMovements(): void
	{
		$data = $this->balanceForwardData();

		// Only the validated pre-period invoice still due at the start
		// date feeds the opening balance: the abandoned one is not due
		// anymore, and the payment it received in the period is no
		// movement of the account.
		self::assertEqualsWithDelta(
			500.0,
			(float) $data['opening_balance'],
			0.001,
			'the opening balance must carry only the validated pre-period invoice still due at the start date, never the part of an abandoned invoice'
		);
		self::assertSame(1, (int) $data['opening_count'], 'only the validated pre-period invoice still due feeds the opening balance');
		self::assertCount(0, $data['opening_events'], 'the payment received in the period by the abandoned invoice must not be a movement: the debt it reduces was never counted');
		self::assertCount(1, $data['lines'], 'the period holds the invoice of the period only: the pre-period invoices live in the opening balance, the abandoned one nowhere');
	}

	public function testTheRunningBalanceRowsSumToTheClosingBalance(): void
	{
		$data = $this->balanceForwardData();

		$extrait = new ExtraitCompte(self::$db);
		$matrix = $extrait->getTableMatrix($data, 'balanceforward');

		// One opening row plus two movements, in chronological order:
		// the invoice of the period (+1000) then its payment (-400).
		// The abandoned pre-period invoice adds no row at all: a
		// movement for its payment, or an opening balance above the
		// validated part, was the pre-fix double count.
		self::assertCount(3, $matrix['rows'], 'the matrix must hold the opening row and exactly two movement rows');
		$expected_balances = array(500.0, 1500.0, 1100.0);
		foreach ($matrix['rows'] as $index => $row) {
			self::assertSame(
				self::amountCell($expected_balances[$index]),
				(string) $row[4],
				'the running balance of matrix row '.(int) $index.' is wrong'
			);
		}
		self::assertSame(self::amountCell(1500.0), (string) $matrix['total'][2], 'the debit total must carry the opening balance (500) plus the movements of the period (1000)');
		self::assertSame(self::amountCell(400.0), (string) $matrix['total'][3], 'the credit total of the period is wrong');
		self::assertSame(self::amountCell(1100.0), (string) $matrix['total'][4], 'the closing balance of the period is wrong');
	}

	public function testTheClosingBalanceAgreesWithTheClassicModel(): void
	{
		$data = $this->balanceForwardData();

		$extrait = new ExtraitCompte(self::$db);
		$matrix = $extrait->getTableMatrix($data, 'balanceforward');

		// The classic model backtracks to the oldest unpaid invoice
		// (FR-4) and skips the abandoned one, so its total remaining
		// due must equal the closing balance of the running balance to
		// the cent: the pre-fix extract closed 200 higher, exactly the
		// abandoned part its in-period payment had reduced.
		$classic = $extrait->prepareExtraitCompte(self::$socid, self::START, false, 'classic');
		self::assertIsArray($classic, 'prepareExtraitCompte returned no statement data for the classic model');
		self::assertSame('2025-12-05', (string) $classic['start'], 'the classic model must backtrack past the abandoned invoice, to the validated unpaid one');
		self::assertCount(2, $classic['lines'], 'the classic model must hold the backtracked validated invoice and the invoice of the period, never the abandoned one');
		self::assertEqualsWithDelta(
			1100.0,
			(float) $classic['total_remaining'],
			0.001,
			'the classic total remaining due of the seeded account is wrong'
		);
		self::assertSame(
			self::amountCell(1100.0),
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
		// anything (see BalanceForwardAmountsTest): the fixture
		// disables the module in memory for its own writes only -
		// the payment and the BILL_CANCEL trigger of the abandonment
		// below are two of the tracked calls - and restores it in
		// tearDownAfterClass.
		global $conf;
		if (!empty($conf->modules['blockedlog'])) {
			self::$blockedlog_state = $conf->modules['blockedlog'];
			unset($conf->modules['blockedlog']);
		}

		$societe = new Societe(self::$db);
		$societe->name = 'ExtraitCompte Abandoned Test';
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
				$societe->code_client = 'ECABANDONED';
			}
		}
		$result = $societe->create($user);
		self::assertGreaterThan(0, $result, 'cannot create the thirdparty: '.implode(', ', array_filter(array_merge(array((string) $societe->error), (array) $societe->errors))));
		self::$socid = (int) $result;

		// Pre-period invoice the client partially paid inside the
		// period, then classified abandoned the way the card page
		// does (Facture::setCanceled): status 3, close_code abandon.
		// The pre-fix code counted its remaining 200 as due at the
		// start date and its in-period payment as a movement.
		$abandoned = self::createInvoice($user, Facture::TYPE_STANDARD, '2025-11-10', 100.0, 3.0);
		self::createPayment($user, $abandoned, '2026-02-20', 100.0);
		$result = $abandoned->setCanceled($user, 'abandon', 'ExtraitCompte abandoned test');
		self::assertGreaterThan(0, $result, 'cannot abandon the pre-period invoice: '.implode(', ', array_filter(array_merge(array((string) $abandoned->error), (array) $abandoned->errors, array((string) self::$db->lasterror())))));

		// Pre-period invoice still due at the start date, unpaid: the
		// legitimate opening balance the fix must keep.
		self::createInvoice($user, Facture::TYPE_STANDARD, '2025-12-05', 100.0, 5.0);

		// Invoice of the period, partially paid in the period.
		$current = self::createInvoice($user, Facture::TYPE_STANDARD, '2026-01-15', 100.0, 10.0);
		self::createPayment($user, $current, '2026-02-10', 400.0);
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

		$result = $facture->addline('Abandoned test line', $unitprice, $qty, 0);
		self::assertGreaterThan(0, $result, 'cannot add the invoice line: '.(string) $facture->error);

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
