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
 * \file    test/phpunit/XlsxPaymentsWrapTest.php
 * \brief   Instance test of the line breaks of the payments column in
 *          the XLSX export (FR-10): the classic model joins the
 *          payments of an invoice with "\n" in one cell, and Excel
 *          shows those breaks only when the cell style has wrapText.
 *          The fixture seeds one invoice with two payments, captures
 *          the streamed XLSX, reloads it with PhpSpreadsheet and
 *          asserts the multi-line cell carries wrapText. Everything
 *          the fixture creates is deleted in tearDownAfterClass.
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

class XlsxPaymentsWrapTest extends TestCase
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

	public function testTheMultiLinePaymentsCellOfTheXlsxHasWrapText(): void
	{
		// The XLSX writer needs the php zip extension, absent from some
		// local CLI builds; the CI runner has it.
		if (!class_exists('ZipArchive')) {
			self::markTestSkipped('the php zip extension is not available on this build');
		}

		self::ensureFixture();

		global $user;
		$user = self::$ciuser;

		dol_include_once('extraitcompte/class/ExtraitCompte.class.php');
		dol_include_once('extraitcompte/class/ExtraitCompteExport.class.php');
		self::assertTrue(class_exists('ExtraitCompteExport'), 'ExtraitCompteExport cannot be loaded from the deployed module');

		$extrait = new ExtraitCompte(self::$db);
		$data = $extrait->prepareExtraitCompte(self::$socid, self::START, false, 'classic');
		self::assertIsArray($data, 'prepareExtraitCompte returned no statement data for the seeded account');

		// The invoice of the fixture has two payments: its payments
		// cell holds two lines joined by "\n"
		self::assertSame(1, count($data['lines']), 'the fixture must hold exactly one invoice');
		self::assertCount(2, $data['lines'][0]['payments'], 'the fixture invoice must have two payments');

		$export = new ExtraitCompteExport(self::$db);
		ob_start();
		$export->streamXlsx($data, 'classic');
		$xlsx = (string) ob_get_clean();
		self::assertNotSame('', $xlsx, 'the XLSX export streamed nothing');
		self::assertStringStartsWith('PK', $xlsx, 'the streamed export is not a XLSX (zip) file');

		$tmp = tempnam(sys_get_temp_dir(), 'xlsxwrap');
		self::assertIsString($tmp);
		file_put_contents($tmp, $xlsx);

		require_once DOL_DOCUMENT_ROOT.'/includes/phpoffice/phpspreadsheet/src/autoloader.php';
		require_once DOL_DOCUMENT_ROOT.'/includes/Psr/autoloader.php';
		require_once PHPEXCELNEW_PATH.'Spreadsheet.php';
		$spreadsheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($tmp);
		unlink($tmp);

		$sheet = $spreadsheet->getSheet(0);
		$multiline = array();
		foreach ($sheet->getRowIterator() as $row) {
			foreach ($row->getCellIterator() as $cell) {
				if (strpos((string) $cell->getValue(), "\n") !== false) {
					$multiline[$cell->getCoordinate()] = $cell;
				}
			}
		}

		self::assertNotEmpty($multiline, 'the XLSX holds no multi-line cell: the payments column of the fixture invoice lost its line breaks');
		foreach ($multiline as $coordinate => $cell) {
			self::assertTrue(
				(bool) $cell->getStyle()->getAlignment()->getWrapText(),
				'cell '.$coordinate.' holds several lines but has no wrapText: Excel shows them on one line'
			);
		}
	}

	/**
	 * Assert a cell holds the expected formula, recalculates to the
	 * expected amount, already stores that computed value in the xlsx
	 * (the writer pre-calculates the formulas), and carries the amount
	 * number format of the export.
	 *
	 * @param \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet Sheet of the export
	 * @param string $coordinate Cell coordinate
	 * @param string $formula Expected formula
	 * @param float $expected Expected recalculated and stored value
	 * @return void
	 */
	private static function assertFormula($sheet, string $coordinate, string $formula, float $expected): void
	{
		$cell = $sheet->getCell($coordinate);
		self::assertSame('f', $cell->getDataType(), $coordinate.' must hold a formula');
		self::assertSame($formula, $cell->getValue(), $coordinate.' formula');
		self::assertEqualsWithDelta($expected, (float) $cell->getCalculatedValue(), 0.00001, $coordinate.' recalculated value');
		self::assertEqualsWithDelta($expected, (float) $cell->getOldCalculatedValue(), 0.00001, $coordinate.' value already stored in the xlsx');
		self::assertSame('#,##0.00', $cell->getStyle()->getNumberFormat()->getFormatCode(), $coordinate.' number format');
	}

	public function testTheXlsxAmountCellsAreNumbersComputedByFormulas(): void
	{
		if (!class_exists('ZipArchive')) {
			self::markTestSkipped('the php zip extension is not available on this build');
		}

		self::ensureFixture();

		global $user;
		$user = self::$ciuser;

		dol_include_once('extraitcompte/class/ExtraitCompte.class.php');
		dol_include_once('extraitcompte/class/ExtraitCompteExport.class.php');

		$extrait = new ExtraitCompte(self::$db);
		$export = new ExtraitCompteExport(self::$db);

		foreach (array('classic', 'balanceforward', 'debtstatement', 'openitem') as $model) {
			$data = $extrait->prepareExtraitCompte(self::$socid, self::START, false, $model);
			self::assertIsArray($data, 'prepareExtraitCompte returned no statement data for the '.$model.' model');

			ob_start();
			$export->streamXlsx($data, $model);
			$xlsx = (string) ob_get_clean();
			self::assertStringStartsWith('PK', $xlsx, 'the '.$model.' export is not a XLSX (zip) file');

			$tmp = tempnam(sys_get_temp_dir(), 'xlsxformulas');
			self::assertIsString($tmp);
			file_put_contents($tmp, $xlsx);

			require_once DOL_DOCUMENT_ROOT.'/includes/phpoffice/phpspreadsheet/src/autoloader.php';
			require_once DOL_DOCUMENT_ROOT.'/includes/Psr/autoloader.php';
			require_once PHPEXCELNEW_PATH.'Spreadsheet.php';
			$spreadsheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($tmp);
			unlink($tmp);

			$sheet = $spreadsheet->getSheet(0);

			switch ($model) {
				case 'classic':
					// One invoice of 100 TTC paid in full: the input
					// amounts are numbers, every computed cell a formula
					self::assertSame('n', $sheet->getCell('C7')->getDataType());
					self::assertEqualsWithDelta(100.0, (float) $sheet->getCell('C7')->getValue(), 0.00001);
					self::assertEqualsWithDelta(0.0, (float) $sheet->getCell('D7')->getValue(), 0.00001);
					self::assertEqualsWithDelta(100.0, (float) $sheet->getCell('F7')->getValue(), 0.00001);
					self::assertSame('#,##0.00', $sheet->getCell('C7')->getStyle()->getNumberFormat()->getFormatCode());
					self::assertFormula($sheet, 'E7', '=C7+D7', 100.0);
					self::assertFormula($sheet, 'G7', '=E7-F7', 0.0);
					self::assertFormula($sheet, 'C8', '=SUM(MontantHT)', 100.0);
					self::assertFormula($sheet, 'D8', '=SUM(MontantTVA)', 0.0);
					self::assertFormula($sheet, 'E8', '=SUM(MontantTTC)', 100.0);
					self::assertFormula($sheet, 'F8', '=SUM(MontantPaye)', 100.0);
					self::assertFormula($sheet, 'G8', '=SUM(ResteAPayer)', 0.0);
					$named = $spreadsheet->getNamedRange('MontantHT', $sheet);
					self::assertNotNull($named, 'the MontantHT named range must be local to the classic sheet');
					self::assertSame('C7:C7', str_replace('$', '', $named->getRange()));
					break;
				case 'balanceforward':
					// Opening line, invoice line, then one line per
					// payment: the two fixture payments carry distinct
					// references, so they stay two lines (only the
					// allocations of a single payment merge). The
					// balance runs from the previous line and the
					// totals follow on the next row.
					self::assertFormula($sheet, 'E7', '=C7-D7', 0.0);
					self::assertFormula($sheet, 'E8', '=E7+C8-D8', 100.0);
					self::assertFormula($sheet, 'E9', '=E8+C9-D9', 40.0);
					self::assertFormula($sheet, 'E10', '=E9+C10-D10', 0.0);
					self::assertFormula($sheet, 'C11', '=SUM(Debit)', 100.0);
					self::assertFormula($sheet, 'D11', '=SUM(Credit)', 100.0);
					self::assertFormula($sheet, 'E11', '=C11-D11', 0.0);
					break;
				case 'debtstatement':
					self::assertEqualsWithDelta(100.0, (float) $sheet->getCell('D7')->getValue(), 0.00001);
					self::assertEqualsWithDelta(100.0, (float) $sheet->getCell('E7')->getValue(), 0.00001);
					self::assertFormula($sheet, 'F7', '=D7-E7', 0.0);
					self::assertFormula($sheet, 'D8', '=SUM(MontantTTC)', 100.0);
					self::assertFormula($sheet, 'E8', '=SUM(MontantPaye)', 100.0);
					self::assertFormula($sheet, 'F8', '=D8-E8', 0.0);
					break;
				case 'openitem':
					// The invoice is fully paid: no data row, the total
					// stays a raw number instead of a SUM over nothing
					self::assertSame('n', $sheet->getCell('F7')->getDataType());
					self::assertEqualsWithDelta(0.0, (float) $sheet->getCell('F7')->getValue(), 0.00001);
					self::assertCount(0, $spreadsheet->getNamedRanges());
					break;
			}
		}
	}

	/**
	 * Build the fixture once for the whole class: a fresh thirdparty
	 * with one validated invoice of the period paid by two payments.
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
		$societe->name = 'ExtraitCompte XLSX Wrap Test';
		$societe->client = 1;
		$module = getDolGlobalString('SOCIETE_CODECLIENT_ADDON');
		if ($module) {
			dol_include_once('/core/modules/societe/'.$module.'.php');
			$mod = new $module(self::$db);
			$next = $mod->getNextValue($societe, 0);
			if (is_string($next) && $next !== '') {
				$societe->code_client = $next;
			} elseif (getDolGlobalString('MAIN_COMPANY_CODE_ALWAYS_REQUIRED') || empty($mod->code_null)) {
				$societe->code_client = 'ECXLSX';
			}
		}
		$result = $societe->create($user);
		self::assertGreaterThan(0, $result, 'cannot create the thirdparty: '.implode(', ', array_filter(array_merge(array((string) $societe->error), (array) $societe->errors))));
		self::$socid = (int) $result;

		// One validated invoice of the period, 100 TTC, paid in two payments
		$facture = new Facture(self::$db);
		$facture->socid = self::$socid;
		$facture->type = Facture::TYPE_STANDARD;
		$facture->date = strtotime('2026-01-20');
		$facture->date_lim_reglement = strtotime('2026-01-20');
		$result = $facture->create($user);
		self::assertGreaterThan(0, $result, 'cannot create the invoice: '.(string) $facture->error);
		self::$invoice_ids[] = (int) $facture->id;
		$result = $facture->addline('XLSX wrap test line', 100.0, 1.0, 0);
		self::assertGreaterThan(0, $result, 'cannot add the invoice line: '.(string) $facture->error);
		$result = $facture->validate($user, '', 0, 1);
		self::assertGreaterThan(0, $result, 'cannot validate the invoice: '.(string) $facture->error);

		self::createPayment($user, $facture, '2026-02-01', 60.0);
		self::createPayment($user, $facture, '2026-02-10', 40.0);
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
		$paiement->num_payment = 'ExtraitCompte xlsx test';
		$result = $paiement->create($user);
		self::assertGreaterThan(0, $result, 'cannot create the payment: '.(string) $paiement->error);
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
