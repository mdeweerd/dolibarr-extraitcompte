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
 * \file    test/phpunit/DebtStatementTest.php
 * \brief   Instance test of the debt statement model (FR-14), the
 *          état de dettes French courts ask a creditor to produce:
 *          every document of the period is listed - the paid one too
 *          - with date, reference, due date, TTC amount, paid amount
 *          and remaining due, and the total row carries the solde dû.
 *          The fixture seeds one unpaid and one fully paid invoice of
 *          the period; everything it creates is deleted in
 *          tearDownAfterClass.
 *
 *          Bootstraps against the Dolibarr instance of test.yml the
 *          way DraftInvoicesExcludedTest does, at file scope so the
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

class DebtStatementTest extends TestCase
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

	public function testTheDebtStatementIsAKnownModel(): void
	{
		self::ensureFixture();

		dol_include_once('extraitcompte/class/ExtraitCompte.class.php');
		$extrait = new ExtraitCompte(self::$db);

		self::assertTrue($extrait->isKnownModel('debtstatement'), 'debtstatement must be a known statement model');
		self::assertArrayHasKey('debtstatement', $extrait->getModels(), 'the model selector must offer the debt statement');
	}

	public function testTheDebtStatementListsEveryDocumentAndCarriesTheSoldeDu(): void
	{
		self::ensureFixture();

		global $user;
		$user = self::$ciuser;

		dol_include_once('extraitcompte/class/ExtraitCompte.class.php');
		$extrait = new ExtraitCompte(self::$db);
		$data = $extrait->prepareExtraitCompte(self::$socid, self::START, false, 'debtstatement');
		self::assertIsArray($data, 'prepareExtraitCompte returned no statement data for the seeded account');

		$matrix = $extrait->getTableMatrix($data, 'debtstatement');

		// Date, reference, due date, TTC, paid, remaining due
		self::assertCount(6, $matrix['columns'], 'the debt statement must hold the six court columns');

		// The paid invoice stays listed: the court reads the whole account
		self::assertCount(2, $matrix['rows'], 'every document of the period must be listed, the paid one included');
		foreach ($matrix['rows'] as $row) {
			self::assertCount(6, $row, 'each row must hold the six columns');
			self::assertNotSame('', $row[2], 'each row must carry the due date');
		}

		// The total row is the solde dû of the account
		self::assertSame(self::amountCell(150.0), (string) $matrix['total'][3], 'the TTC total of the account is wrong');
		self::assertSame(self::amountCell(50.0), (string) $matrix['total'][4], 'the paid total of the account is wrong');
		self::assertSame(self::amountCell(100.0), (string) $matrix['total'][5], 'the remaining due total (solde dû) is wrong');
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
	 * with one unpaid invoice of the period (100 TTC) and one fully
	 * paid invoice of the period (50 TTC, 50 paid).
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

		self::ensureUserRight($user, 'facture', 'creer', '');
		self::ensureUserRight($user, 'facture', 'invoice_advance', 'validate');
		self::ensureUserRight($user, 'societe', 'client', 'voir');
		self::$ciuser = $user;

		// See BalanceForwardAmountsTest: the unalterable log of the CI
		// demo instance cannot sign anything on the runner, so the
		// fixture disables the module in memory for its own writes only.
		global $conf;
		if (!empty($conf->modules['blockedlog'])) {
			self::$blockedlog_state = $conf->modules['blockedlog'];
			unset($conf->modules['blockedlog']);
		}

		$societe = new Societe(self::$db);
		$societe->name = 'ExtraitCompte Debt Statement Test';
		$societe->client = 1;
		$module = getDolGlobalString('SOCIETE_CODECLIENT_ADDON');
		if ($module) {
			dol_include_once('/core/modules/societe/'.$module.'.php');
			$mod = new $module(self::$db);
			$next = $mod->getNextValue($societe, 0);
			if (is_string($next) && $next !== '') {
				$societe->code_client = $next;
			} elseif (getDolGlobalString('MAIN_COMPANY_CODE_ALWAYS_REQUIRED') || empty($mod->code_null)) {
				$societe->code_client = 'ECDEBT';
			}
		}
		$result = $societe->create($user);
		self::assertGreaterThan(0, $result, 'cannot create the thirdparty: '.implode(', ', array_filter(array_merge(array((string) $societe->error), (array) $societe->errors))));
		self::$socid = (int) $result;

		// Unpaid invoice of the period: 100 TTC, no payment
		self::createInvoice($user, '2026-01-20', 100.0, 1.0, null);

		// Fully paid invoice of the period: 50 TTC, 50 paid
		self::createInvoice($user, '2026-01-25', 50.0, 1.0, '2026-02-01', 50.0);
	}

	/**
	 * Create a validated invoice with one free line on the seeded
	 * thirdparty, optionally with a payment; the ids are recorded for
	 * the cleanup.
	 */
	private static function createInvoice(User $user, string $date, float $unitprice, float $qty, ?string $pay_date, float $pay_amount = 0.0): Facture
	{
		$facture = new Facture(self::$db);
		$facture->socid = self::$socid;
		$facture->type = Facture::TYPE_STANDARD;
		$facture->date = strtotime($date);
		$facture->date_lim_reglement = strtotime($date);
		$result = $facture->create($user);
		self::assertGreaterThan(0, $result, 'cannot create the invoice: '.(string) $facture->error);
		self::$invoice_ids[] = (int) $facture->id;
		$result = $facture->addline('Debt statement test line', $unitprice, $qty, 0);
		self::assertGreaterThan(0, $result, 'cannot add the invoice line: '.(string) $facture->error);
		$result = $facture->validate($user, '', 0, 1);
		self::assertGreaterThan(0, $result, 'cannot validate the invoice: '.(string) $facture->error);

		if ($pay_date !== null) {
			$paiement = new Paiement(self::$db);
			$paiement->amounts = array((int) $facture->id => $pay_amount);
			$paiement->datepaye = strtotime($pay_date);
			$paiement->paiementid = self::paymentModeId();
			$paiement->num_payment = 'ExtraitCompte debt test';
			$result = $paiement->create($user);
			self::assertGreaterThan(0, $result, 'cannot create the payment: '.(string) $paiement->error);
			self::$payment_ids[] = (int) $paiement->id;
		}

		return $facture;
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
