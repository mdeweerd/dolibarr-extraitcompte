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
 * \file    test/phpunit/LangFallbackTest.php
 * \brief   The module ships only en_US and fr_FR lang files: a user on
 *          another English variant (en_IN, en_GB, ...) must still get
 *          translated strings, through the core fallback chain
 *          xx_YY -> xx_XX -> en_US of Translate::load(). The export pages
 *          of the module run before llxHeader() builds the tab head (the
 *          head is what loads the module domain on the HTML page), so
 *          card.php must load "extraitcompte@extraitcompte" itself;
 *          this test pins both the fallback and the domain load.
 *
 *          Bootstraps against the htdocs of the CI instance the way
 *          test/phpunit/ThirdpartyTabTest.php does (DOLIBARR_HTDOCS).
 */

use PHPUnit\Framework\TestCase;

$htdocs = getenv('DOLIBARR_HTDOCS');
if ($htdocs && is_file($htdocs.'/master.inc.php')) {
	require_once $htdocs.'/master.inc.php';
}

class LangFallbackTest extends TestCase
{
	public static function setUpBeforeClass(): void
	{
		if (empty($GLOBALS['langs']) || !is_object($GLOBALS['langs'])) {
			self::fail('DOLIBARR_HTDOCS must point at the htdocs of a Dolibarr instance (see .github/workflows/test.yml)');
		}
	}

	/**
	 * Keys the PDF/XLSX export headers are built from: raw keys in the
	 * export mean the module domain was not loaded (the reported bug).
	 */
	private function exportHeaderKeys(): array
	{
		return array('ColDate', 'ColReference', 'ColAmountHT', 'ColAmountTVA', 'ColAmountTTC', 'ColAmountPaid', 'ColAmountRemaining', 'ColStatus', 'ColPayments');
	}

	public function testEnUsTranslatesTheExportHeaderKeys(): void
	{
		global $langs;

		$langs->setDefaultLang('en_US');
		$langs->loadLangs(array('extraitcompte@extraitcompte'));
		foreach ($this->exportHeaderKeys() as $key) {
			self::assertNotSame($key, $langs->trans($key), "en_US does not translate $key");
		}
	}

	public function testEnInFallsBackToEnUsForTheModuleKeys(): void
	{
		global $langs;

		// The module ships no en_IN lang file: the core fallback chain
		// (xx_YY -> xx_XX -> en_US) must resolve the keys from en_US.
		$langs->setDefaultLang('en_IN');
		$langs->loadLangs(array('extraitcompte@extraitcompte'));
		foreach ($this->exportHeaderKeys() as $key) {
			self::assertNotSame($key, $langs->trans($key), "en_IN shows the raw key $key: the fallback to en_US is broken");
		}
		self::assertSame('Date', $langs->trans('ColDate'));
	}

	public function testEnInFallsBackToEnUsForTheDocumentMentionKeys(): void
	{
		global $langs;

		// The period range and the extraction date printed in every page
		// head and every sheet head of the exports.
		$langs->setDefaultLang('en_IN');
		$langs->loadLangs(array('extraitcompte@extraitcompte'));
		foreach (array('ReportPeriodInfo', 'ExtractionDate', 'StatementUnderReserve') as $key) {
			self::assertNotSame($key, $langs->trans($key), "en_IN shows the raw key $key: the fallback to en_US is broken");
		}
		self::assertStringContainsString('Issued on', $langs->trans('ExtractionDate'));
	}

	public function testFrFrHeaderKeysCarryNoHtmlEntities(): void
	{
		global $langs;

		// The PDF/XLSX exports consume the matrix labels raw: trans()
		// returns HTML entities (R&eacute;f&eacute;rence) which the PDF
		// prints literally, so the labels must come from transnoentities().
		$langs->setDefaultLang('fr_FR');
		$langs->loadLangs(array('extraitcompte@extraitcompte'));
		foreach (array_merge($this->exportHeaderKeys(), array('ColDueDate', 'ColDaysLate', 'ColLabel')) as $key) {
			$label = $langs->transnoentities($key);
			self::assertStringNotContainsString('&', $label, "fr_FR $key still carries HTML entities: the PDF would print them literally");
		}
	}

	public function testModelLabelsAreProperNames(): void
	{
		global $langs;

		// The raw model codes (classic, openitem, ...) must never surface
		// as labels: the XLSX sheet tabs and the PDF head use them.
		$langs->setDefaultLang('en_US');
		$langs->loadLangs(array('extraitcompte@extraitcompte'));
		self::assertSame('Classic', $langs->transnoentities('ModelClassic'));
		self::assertSame('Open Item', $langs->transnoentities('ModelOpenitem'));
	}

	public function testExportsUseTheThirdpartyLanguage(): void
	{
		// The PDF/XLSX are documents of the thirdparty: they must be issued
		// in its default_lang, while the screen keeps the user language.
		$export = file_get_contents(__DIR__.'/../../class/ExtraitCompteExport.class.php');
		self::assertIsString($export);
		self::assertSame(2, substr_count($export, "setDefaultLang(\$data['client']->default_lang)"), 'streamPdf/streamXlsx do not switch to the thirdparty language');
	}

	public function testCardPageLoadsTheModuleLangDomain(): void
	{
		// card.php streams the exports before llxHeader(), so it must
		// load "extraitcompte@extraitcompte" itself; otherwise the export
		// headers are the raw keys. Pin the loadLangs() call of the page.
		$card = file_get_contents(__DIR__.'/../../card.php');
		self::assertIsString($card);
		self::assertStringContainsString('extraitcompte@extraitcompte', $card, 'card.php does not load its own lang domain: the export headers would be raw keys');
	}
}
