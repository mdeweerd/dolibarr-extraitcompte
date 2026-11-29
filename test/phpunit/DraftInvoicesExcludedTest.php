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
 * \file    test/phpunit/DraftInvoicesExcludedTest.php
 * \brief   Instance test of the draft exclusion (FR-12): a draft
 *          invoice appears in no statement model and never triggers
 *          the backtrack rule of FR-4 nor the opening balance of the
 *          balanceforward model. The fixture seeds one validated
 *          invoice of the period and two draft invoices (one older
 *          than the start date, one inside the period); everything
 *          it creates is deleted in tearDownAfterClass.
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
	require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
	require_once DOL_DOCUMENT_ROOT.'/user/class/user.class.php';
}

class DraftInvoicesExcludedTest extends TestCase
{
	/** @var string Fixed start date of the statement under test */
	private const START = '2026-01-01';

	/** @var DoliDB Database handler of the CI instance */
	private static $db;

	/** @var int Thirdparty id seeded by the fixture */
	private static $socid = 0;

	/** @var array<int,int> Invoice ids created by the fixture */
	private static $invoice_ids = array();

	/** @var string Reference of the validated invoice of the period */
	private static $validated_ref = '';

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

	public function testDraftInvoicesNeverAppearInTheClassicModel(): void
	{
		$data = $this->statementData('classic');

		self::assertCount(1, $data['lines'], 'only the validated invoice of the period may be a line: the two draft invoices must be excluded');
		self::assertSame(self::$validated_ref, (string) $data['lines'][0]['ref'], 'the only line must be the validated invoice');
		self::assertEqualsWithDelta(100.0, (float) $data['total_ttc'], 0.001, 'the draft invoices must not contribute to the totals');
	}

	public function testDraftInvoiceDoesNotTriggerTheBacktrackRule(): void
	{
		$data = $this->statementData('classic');

		self::assertSame(self::START, (string) $data['start'], 'the older draft invoice is unpaid and predates the start date, but a draft must not backtrack the start date (FR-4, FR-12)');
	}

	public function testDraftInvoiceFeedsNoOpeningBalance(): void
	{
		$data = $this->statementData('balanceforward');

		self::assertEqualsWithDelta(0.0, (float) $data['opening_balance'], 0.001, 'the older draft invoice must not feed the opening balance');
		self::assertSame(0, (int) $data['opening_count'], 'no older invoice may count in the opening balance');
		self::assertCount(1, $data['lines'], 'only the validated invoice of the period may be a line of the running balance');
	}

	/**
	 * Build the fixture once for the whole class: a fresh thirdparty
	 * with one validated invoice inside the period and two draft
	 * invoices (one older than the start date, one inside the
	 * period), all dates in the past of today.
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
		$societe->name = 'ExtraitCompte Draft Test';
		$societe->client = 1;
		$module = getDolGlobalString('SOCIETE_CODECLIENT_ADDON');
		if ($module) {
			dol_include_once('/core/modules/societe/'.$module.'.php');
			$mod = new $module(self::$db);
			$next = $mod->getNextValue($societe, 0);
			if (is_string($next) && $next !== '') {
				$societe->code_client = $next;
			} elseif (getDolGlobalString('MAIN_COMPANY_CODE_ALWAYS_REQUIRED') || empty($mod->code_null)) {
				$societe->code_client = 'ECDRAFT';
			}
		}
		$result = $societe->create($user);
		self::assertGreaterThan(0, $result, 'cannot create the thirdparty: '.implode(', ', array_filter(array_merge(array((string) $societe->error), (array) $societe->errors))));
		self::$socid = (int) $result;

		// Validated invoice of the period: the only line expected.
		$validated = self::createInvoice($user, '2026-01-20', 100.0, 1.0, true);
		self::$validated_ref = (string) $validated->ref;

		// Draft invoice older than the start date, unpaid: it would
		// backtrack the start date and feed the opening balance if
		// drafts were not excluded.
		self::createInvoice($user, '2025-11-15', 500.0, 1.0, false);

		// Draft invoice inside the period: it would add a line if
		// drafts were not excluded.
		self::createInvoice($user, '2026-02-01', 50.0, 1.0, false);
	}

	/**
	 * Create an invoice with one free line on the seeded thirdparty,
	 * validated on demand; the id is recorded for the cleanup.
	 */
	private static function createInvoice(User $user, string $date, float $unitprice, float $qty, bool $validate): Facture
	{
		$facture = new Facture(self::$db);
		$facture->socid = self::$socid;
		$facture->type = Facture::TYPE_STANDARD;
		$facture->date = strtotime($date);
		$facture->date_lim_reglement = strtotime($date);
		$result = $facture->create($user);
		self::assertGreaterThan(0, $result, 'cannot create the invoice: '.implode(', ', array_filter(array_merge(array((string) $facture->error), (array) $facture->errors))));
		self::$invoice_ids[] = (int) $facture->id;

		$result = $facture->addline('Draft test line', $unitprice, $qty, 0);
		self::assertGreaterThan(0, $result, 'cannot add the invoice line: '.(string) $facture->error);

		if ($validate) {
			$result = $facture->validate($user, '', 0, 1);
			self::assertGreaterThan(
				0,
				$result,
				'cannot validate the invoice: '.implode(', ', array_filter(array_merge(array((string) $facture->error), (array) $facture->errors, array((string) self::$db->lasterror()))))
			);
		} else {
			self::assertSame(Facture::STATUS_DRAFT, (int) $facture->status, 'the fixture invoice must stay in draft status');
		}

		return $facture;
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
