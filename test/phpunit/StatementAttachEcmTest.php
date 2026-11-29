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
 * \file    test/phpunit/StatementAttachEcmTest.php
 * \brief   Instance test of the send-by-email attachment (FR-13):
 *          ExtraitCompteExport::attachStatementPdf() generates the PDF
 *          of the statement, stores it in the thirdparty document
 *          directory and indexes it in the ECM (llx_ecm_files with
 *          src_object_type 'societe'), and its name starts with the
 *          day date and carries the ECM id just before the extension:
 *          {Y-m-d}_{base}_{ecm_id}.pdf. The fixture seeds one
 *          validated invoice of the period; everything it creates
 *          (file, ECM row, invoice, thirdparty) is deleted in
 *          tearDownAfterClass.
 *
 *          The negative path (a user without the send right is stopped
 *          by accessforbidden(), which terminates the PHP process)
 *          cannot run inside the test runner; it is covered by the
 *          page-level checks instead.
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
	require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
	require_once DOL_DOCUMENT_ROOT.'/user/class/user.class.php';
}

class StatementAttachEcmTest extends TestCase
{
	/** @var string Fixed start date of the statement under test */
	private const START = '2026-01-01';

	/** @var DoliDB Database handler of the CI instance */
	private static $db;

	/** @var int Thirdparty id seeded by the fixture */
	private static $socid = 0;

	/** @var array<int,int> Invoice ids created by the fixture */
	private static $invoice_ids = array();

	/** @var array<int,int> ECM file ids created by the test, rows and files deleted in tearDownAfterClass */
	private static $ecm_ids = array();

	/** @var array<int,string> Full paths of the attached files, deleted in tearDownAfterClass */
	private static $attached_paths = array();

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
		self::deleteRows('ecm_files', 'rowid', self::$ecm_ids);
		foreach (self::$attached_paths as $path) {
			if (is_file($path)) {
				unlink($path);
			}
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

	public function testTheGeneratedPdfIsAttachedToTheThirdpartyEcm(): void
	{
		self::ensureFixture();

		global $user, $conf;
		$user = self::$ciuser;

		dol_include_once('extraitcompte/class/ExtraitCompte.class.php');
		dol_include_once('extraitcompte/class/ExtraitCompteExport.class.php');
		self::assertTrue(class_exists('ExtraitCompteExport'), 'ExtraitCompteExport cannot be loaded from the deployed module');

		$extrait = new ExtraitCompte(self::$db);
		$data = $extrait->prepareExtraitCompte(self::$socid, self::START, false, 'classic');
		self::assertIsArray($data, 'prepareExtraitCompte returned no statement data for the seeded account');

		$societe = new Societe(self::$db);
		self::assertGreaterThan(0, $societe->fetch(self::$socid), 'cannot fetch the seeded thirdparty');

		$export = new ExtraitCompteExport(self::$db);
		$attached = $export->attachStatementPdf($data, 'classic', $societe);
		self::assertIsArray($attached, 'attachStatementPdf refused to attach the statement of the seeded account');

		self::$ecm_ids[] = (int) $attached['ecm_id'];
		self::$attached_paths[(int) $attached['ecm_id']] = (string) $attached['fullpath'];

		// Name rule (FR-13): day date first, ECM id just before the
		// extension, the rest is the export base name
		$expected_pattern = '/^'.date('Y-m-d').'_.+_[0-9]+\.pdf$/';
		self::assertMatchesRegularExpression($expected_pattern, $attached['filename'], 'the attached file name must be {Y-m-d}_{base}_{ecm_id}.pdf');
		self::assertStringEndsWith('_'.$attached['ecm_id'].'.pdf', $attached['filename'], 'the ECM id must sit just before the extension');

		// The file is a real PDF in the thirdparty document directory
		$dir = $conf->societe->multidir_output[$conf->entity].'/'.self::$socid;
		self::assertSame($dir.'/'.$attached['filename'], $attached['fullpath'], 'the attached file must land in the thirdparty document directory');
		self::assertFileExists($attached['fullpath'], 'the attached PDF is missing');
		self::assertSame('%PDF-', substr((string) file_get_contents($attached['fullpath']), 0, 5), 'the attached file is not a PDF');

		// The ECM index row points at the thirdparty and carries the
		// final file name
		$resql = self::$db->query(
			'SELECT filename, filepath, src_object_type, src_object_id, gen_or_uploaded FROM '.MAIN_DB_PREFIX.'ecm_files'
			.' WHERE rowid = '.((int) $attached['ecm_id'])
		);
		self::assertNotFalse($resql, 'cannot read llx_ecm_files: '.self::$db->lasterror());
		$obj = self::$db->fetch_object($resql);
		self::$db->free($resql);
		self::assertNotNull($obj, 'the attached PDF has no ECM index row');
		self::assertSame('societe', (string) $obj->src_object_type, 'the ECM row must be linked to the thirdparty (src_object_type societe)');
		self::assertSame(self::$socid, (int) $obj->src_object_id, 'the ECM row must reference the seeded thirdparty');
		self::assertSame($attached['filename'], (string) $obj->filename, 'the ECM row must carry the final file name with the ECM id');
		self::assertSame('generated', (string) $obj->gen_or_uploaded, 'the ECM row must be marked generated');
	}

	/**
	 * Build the fixture once for the whole class: a fresh thirdparty
	 * with one validated invoice inside the period, and the CI user
	 * holding the module read and send rights (attachStatementPdf
	 * enforces them itself).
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
		self::ensureUserRight($user, 'extraitcompte', 'read', '');
		self::ensureUserRight($user, 'extraitcompte', 'send', '');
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
		$societe->name = 'ExtraitCompte ECM Attach Test';
		$societe->client = 1;
		$module = getDolGlobalString('SOCIETE_CODECLIENT_ADDON');
		if ($module) {
			dol_include_once('/core/modules/societe/'.$module.'.php');
			$mod = new $module(self::$db);
			$next = $mod->getNextValue($societe, 0);
			if (is_string($next) && $next !== '') {
				$societe->code_client = $next;
			} elseif (getDolGlobalString('MAIN_COMPANY_CODE_ALWAYS_REQUIRED') || empty($mod->code_null)) {
				$societe->code_client = 'ECECM';
			}
		}
		$result = $societe->create($user);
		self::assertGreaterThan(0, $result, 'cannot create the thirdparty: '.implode(', ', array_filter(array_merge(array((string) $societe->error), (array) $societe->errors))));
		self::$socid = (int) $result;

		// One validated invoice of the period
		$facture = new Facture(self::$db);
		$facture->socid = self::$socid;
		$facture->type = Facture::TYPE_STANDARD;
		$facture->date = strtotime('2026-01-20');
		$facture->date_lim_reglement = strtotime('2026-01-20');
		$result = $facture->create($user);
		self::assertGreaterThan(0, $result, 'cannot create the invoice: '.(string) $facture->error);
		self::$invoice_ids[] = (int) $facture->id;
		$result = $facture->addline('ECM attach test line', 100.0, 1.0, 0);
		self::assertGreaterThan(0, $result, 'cannot add the invoice line: '.(string) $facture->error);
		$result = $facture->validate($user, '', 0, 1);
		self::assertGreaterThan(0, $result, 'cannot validate the invoice: '.(string) $facture->error);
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
