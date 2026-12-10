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
 * \file    test/phpunit/CreditNoteBacktrackTest.php
 * \brief   Instance test of the backtrack rule (FR-4) against
 *          invoices that are settled without a payment row: an old
 *          invoice fully covered by a consumed credit note (avoir)
 *          and an old deposit invoice both paid and consumed on a
 *          later invoice. Neither is unpaid, so neither may move the
 *          start date back. Regression of a real extract: the start
 *          date 2024 was shown as "since 2013" because
 *          getSommePaiement() counts only llx_paiement_facture and
 *          misses the credit notes and deposits consumed on the
 *          invoice; the rule now uses Facture::getRemainToPay().
 *
 *          The fixture seeds one validated invoice inside the
 *          period (the only expected line) plus the two settled
 *          pre-period documents; everything it creates is deleted
 *          in tearDownAfterClass.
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
	require_once DOL_DOCUMENT_ROOT.'/core/class/discount.class.php';
	require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
	require_once DOL_DOCUMENT_ROOT.'/user/class/user.class.php';
}

class CreditNoteBacktrackTest extends TestCase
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

	/** @var string Reference of the validated invoice of the period */
	private static $current_ref = '';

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
		self::deleteRows('societe_remise_except', 'rowid', self::$discount_ids);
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
	 * Statement data on the seeded account, from the fixed start
	 * date, run as the CI user whose rights Facture::liste_array()
	 * reads through the global $user.
	 */
	private function statementData(string $model): array
	{
		self::ensureFixture();

		global $user;
		$user = self::$ciuser;

		dol_include_once('extraitcompte/class/ExtraitCompte.class.php');
		self::assertTrue(class_exists('ExtraitCompte'), 'ExtraitCompte cannot be loaded from the deployed module');

		$extrait = new ExtraitCompte(self::$db);
		$data = $extrait->prepareExtraitCompte(self::$socid, self::START, false, $model);
		self::assertIsArray($data, 'prepareExtraitCompte returned no statement data for the seeded account');

		return $data;
	}

	public function testCreditNoteSettledInvoiceDoesNotBacktrackTheStartDate(): void
	{
		$data = $this->statementData('classic');

		self::assertSame(self::START, (string) $data['start'], 'the pre-period invoice settled by a consumed credit note is not unpaid: it must not backtrack the start date (FR-4)');
	}

	public function testPaidAndConsumedDepositDoesNotBacktrackTheStartDate(): void
	{
		$data = $this->statementData('classic');

		self::assertSame(self::START, (string) $data['start'], 'the pre-period deposit both paid and consumed on a later invoice has a zero remain to pay: it must not backtrack the start date (FR-4)');
	}

	public function testOnlyTheInvoiceOfThePeriodIsALine(): void
	{
		$data = $this->statementData('classic');

		self::assertCount(1, $data['lines'], 'only the validated invoice of the period may be a line: the settled pre-period documents predate the start date');
		self::assertSame(self::$current_ref, (string) $data['lines'][0]['ref'], 'the only line must be the invoice of the period');
	}

	/**
	 * Build the fixture once for the whole class: a fresh thirdparty
	 * with one validated invoice inside the period, one pre-period
	 * invoice fully settled by a consumed credit note, and one
	 * pre-period deposit invoice both paid and consumed on the
	 * invoice of the period.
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

		// Same rights as BalanceForwardAmountsTest: validate() checks
		// facture:creer (and the advanced validate right on an instance
		// with MAIN_USE_ADVANCED_PERMS), liste_array() filters on
		// societe:client:voir for a user without it.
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
		$societe->name = 'ExtraitCompte CreditNote Test';
		$societe->client = 1;
		$module = getDolGlobalString('SOCIETE_CODECLIENT_ADDON');
		if ($module) {
			dol_include_once('/core/modules/societe/'.$module.'.php');
			$mod = new $module(self::$db);
			$next = $mod->getNextValue($societe, 0);
			if (is_string($next) && $next !== '') {
				$societe->code_client = $next;
			} elseif (getDolGlobalString('MAIN_COMPANY_CODE_ALWAYS_REQUIRED') || empty($mod->code_null)) {
				$societe->code_client = 'ECCREDIT';
			}
		}
		$result = $societe->create($user);
		self::assertGreaterThan(0, $result, 'cannot create the thirdparty: '.implode(', ', array_filter(array_merge(array((string) $societe->error), (array) $societe->errors))));
		self::$socid = (int) $result;

		// Validated invoice of the period: the only line expected.
		$current = self::createInvoice($user, Facture::TYPE_STANDARD, '2026-01-20', 100.0, 1.0);
		self::$current_ref = (string) $current->ref;

		// Pre-period invoice, no payment row, fully settled by a
		// credit note consumed on it: getSommePaiement() alone would
		// read it as unpaid and backtrack the start date to its date.
		$settled = self::createInvoice($user, Facture::TYPE_STANDARD, '2025-11-15', 50.0, 10.0);
		$creditnote = self::createInvoice($user, Facture::TYPE_CREDIT_NOTE, '2025-12-05', 50.0, 10.0);
		self::assertEqualsWithDelta(-500.0, (float) $creditnote->total_ttc, 0.001, 'the credit note total is not stored negative: Dolibarr negates the lines of a credit note');
		self::linkCreditNote($user, $creditnote, $settled);

		// Pre-period deposit invoice, paid AND consumed as a deposit
		// on the invoice of the period (the live regression): the
		// consumed amount must not make it look unpaid either.
		$deposit = self::createInvoice($user, Facture::TYPE_DEPOSIT, '2025-12-01', 30.0, 10.0);
		self::createPayment($user, $deposit, '2025-12-10', 300.0);
		self::linkCreditNote($user, $deposit, $current);
	}

	/**
	 * Consume a credit note (or a deposit) on a target invoice: the
	 * remise_except row the statement and getRemainToPay() read.
	 */
	private static function linkCreditNote(User $user, Facture $source, Facture $target): void
	{
		$discount = new DiscountAbsolute(self::$db);
		$discount->socid = self::$socid;
		$discount->description = 'ExtraitCompte creditnote test';
		$discount->datec = strtotime('2025-12-05');
		$discount->amount_ht = abs((float) $source->total_ht);
		$discount->amount_tva = abs((float) $source->total_tva);
		$discount->amount_ttc = abs((float) $source->total_ttc);
		$discount->tva_tx = 0.0;
		$discount->fk_facture_source = (int) $source->id;
		$result = $discount->create($user);
		self::assertGreaterThan(0, $result, 'cannot create the discount: '.(string) $discount->error);
		self::$discount_ids[] = (int) $result;
		$result = $discount->link_to_invoice(0, (int) $target->id);
		self::assertGreaterThan(0, $result, 'cannot link the discount to the target invoice: '.(string) $discount->error);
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

		$result = $facture->addline('Creditnote test line', $unitprice, $qty, 0);
		self::assertGreaterThan(0, $result, 'cannot add the invoice line: '.(string) $facture->error);

		// validate() runs with its documented notrigger argument, like
		// BalanceForwardAmountsTest: the rows the statement reads are
		// all written before the trigger calls.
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
