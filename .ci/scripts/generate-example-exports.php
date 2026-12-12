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
 * \file    .ci/scripts/generate-example-exports.php
 * \brief   Regenerates the example exports of docs/examples through the
 *          module code itself: seeds the fictitious account of "Client
 *          Exemple SARL" on the CI instance (the same objects and calls
 *          as the PHPUnit fixtures), prepares the "all" statement and
 *          captures what ExtraitCompteExport::streamPdf() and
 *          streamXlsx() send, then writes the two documents under the
 *          output directory passed as $argv[1] with the fixed example
 *          name of the README (no extraction date: the module streams
 *          Extrait_Compte_<client>_<model>_<Y-m-d>.pdf, the examples
 *          keep a stable name). Reads DOLIBARR_HTDOCS from the
 *          environment (see .github/workflows/example-exports.yml).
 */

if (PHP_SAPI !== 'cli') {
	echo "Error: this script must be run from the command line.\n";
	exit(1);
}

$htdocs = getenv('DOLIBARR_HTDOCS');
if (!$htdocs || !is_file($htdocs . '/master.inc.php')) {
	fwrite(STDERR, 'DOLIBARR_HTDOCS does not point at an htdocs directory (got "' . $htdocs . '")' . "\n");
	exit(2);
}

if ($argc < 2 || !is_dir($argv[1])) {
	fwrite(STDERR, "Usage: php generate-example-exports.php <output-directory>\n");
	fwrite(STDERR, "The output directory must exist (docs/examples of the checkout).\n");
	exit(2);
}
$outdir = rtrim($argv[1], '/');

global $conf, $db, $langs, $user, $mysoc;

require_once $htdocs . '/master.inc.php';
require_once DOL_DOCUMENT_ROOT . '/compta/facture/class/facture.class.php';
require_once DOL_DOCUMENT_ROOT . '/compta/paiement/class/paiement.class.php';
require_once DOL_DOCUMENT_ROOT . '/core/class/discount.class.php';
require_once DOL_DOCUMENT_ROOT . '/societe/class/societe.class.php';
require_once DOL_DOCUMENT_ROOT . '/user/class/user.class.php';

// Nothing may mix with the captured export bytes: the notices and
// warnings of the run go to the log, not to the output the captures
// collect (display_errors would print them to stdout, in the middle
// of the streamed documents).
ini_set('display_errors', '0');

/**
 * Stop with a message on STDERR: a wrong example is worse than none.
 *
 * @param string $message Failure description
 * @return never
 */
function fail($message)
{
	fwrite(STDERR, 'Error: ' . $message . "\n");
	exit(1);
}

/**
 * Check a fictitious figure of the scenario, with the cent tolerance
 * of the roundings. The scenario is a contract: when the real objects
 * disagree with it, the exports would show something other than the
 * stated example, so the run stops instead of committing them.
 *
 * @param string $what Checked figure
 * @param float $expected Expected value
 * @param float $actual Actual value
 * @return void
 */
function expectFigure($what, $expected, $actual)
{
	if (abs($expected - (float) $actual) > 0.005) {
		fail($what . ': expected ' . $expected . ', got ' . (float) $actual);
	}
}

/**
 * Grant a right to the CI user when it does not hold it yet (the same
 * list as the fixtures: validate() checks facture:creer and the
 * advanced validate right, liste_array() filters on societe:client:voir
 * for a user without it).
 *
 * @param string $module Rights module
 * @param string $perms Rights perms
 * @param string $subperms Rights subperms ('' when none)
 * @return void
 */
function ensureUserRight($module, $perms, $subperms)
{
	global $conf, $db, $user;

	if ($user->hasRight($module, $perms, $subperms)) {
		return;
	}

	$sql = 'SELECT id FROM ' . MAIN_DB_PREFIX . 'rights_def'
		. " WHERE module = '" . $db->escape($module) . "'"
		. " AND perms = '" . $db->escape($perms) . "'";
	if ($subperms !== '') {
		$sql .= " AND subperms = '" . $db->escape($subperms) . "'";
	} else {
		$sql .= " AND (subperms IS NULL OR subperms = '')";
	}
	$sql .= ' AND entity = ' . (int) $conf->entity . ' ORDER BY id LIMIT 1';
	$resql = $db->query($sql);
	if (!$resql) {
		fail('cannot read llx_rights_def: ' . $db->lasterror());
	}
	$obj = $db->fetch_object($resql);
	$db->free($resql);
	if (!$obj) {
		fail('the ' . $module . ':' . $perms . ':' . $subperms . ' right is absent from llx_rights_def');
	}

	$user->addrights((int) $obj->id, '', '', (int) $conf->entity);
	$user->clearrights();
	$user->loadRights();
	if (!$user->hasRight($module, $perms, $subperms)) {
		fail('granting ' . $module . ':' . $perms . ':' . $subperms . ' to the CI user failed');
	}
}

/**
 * Point the emitter at the fictitious company: the core builds $mysoc
 * from the llx_const values and the llx_societe row behind it, so
 * both are written, and $mysoc is rebuilt from what they hold now.
 * Without a logo, the PDF head prints the emitter name, like the
 * statement snapshots of the README.
 *
 * @param string $name Emitter name
 * @param string $address Emitter street address
 * @param string $zip Emitter zip
 * @param string $town Emitter town
 * @return void
 */
function setEmitter($name, $address, $zip, $town)
{
	global $conf, $db, $mysoc;

	$consts = array(
		'MAIN_INFO_SOCIETE_NOM' => $name,
		'MAIN_INFO_SOCIETE_ADDRESS' => $address,
		'MAIN_INFO_SOCIETE_ZIP' => $zip,
		'MAIN_INFO_SOCIETE_TOWN' => $town,
		'MAIN_INFO_SOCIETE_LOGO' => '',
		'MAIN_INFO_SOCIETE_LOGO_SMALL' => '',
		'MAIN_INFO_SOCIETE_LOGO_MINI' => '',
	);
	foreach ($consts as $constname => $value) {
		$sql = 'UPDATE ' . MAIN_DB_PREFIX . "const SET value = '" . $db->escape($value) . "'"
			. " WHERE name = '" . $db->escape($constname) . "'";
		if (!$db->query($sql)) {
			fail('cannot update ' . $constname . ': ' . $db->lasterror());
		}
		if (property_exists($conf->global, $constname)) {
			$conf->global->$constname = $value;
		}
	}

	$sql = 'UPDATE ' . MAIN_DB_PREFIX . "societe SET nom = '" . $db->escape($name) . "'"
		. ", address = '" . $db->escape($address) . "'"
		. ", zip = '" . $db->escape($zip) . "'"
		. ", town = '" . $db->escape($town) . "'"
		. ", logo = ''"
		. ' WHERE rowid = ' . (int) $mysoc->id;
	if ($mysoc->id > 0 && !$db->query($sql)) {
		fail('cannot update the company row of the emitter: ' . $db->lasterror());
	}

	$mysoc = new Societe($db);
	$mysoc->setMysoc($conf);
}

/**
 * Create a validated invoice of the fictitious scenario with one free
 * line at 20% VAT, on the fictitious thirdparty: HT the given unit
 * price, TTC 1.2 x HT, due at the invoice date plus the given days.
 * Credit notes are stored negative by Dolibarr (the fixtures assert
 * it), so the caller passes a positive unit price for them too.
 *
 * @param int $socid Thirdparty id
 * @param int $type Facture::TYPE_STANDARD or Facture::TYPE_CREDIT_NOTE
 * @param string $date Invoice date (YYYY-MM-DD)
 * @param float $unitprice Unit price HT of the single line
 * @param int $due_days Days between the invoice date and the due date
 * @return Facture Validated invoice
 */
function createInvoice($socid, $type, $date, $unitprice, $due_days)
{
	global $db, $user;

	$facture = new Facture($db);
	$facture->socid = $socid;
	$facture->type = $type;
	$facture->date = strtotime($date);
	$facture->date_lim_reglement = strtotime($date) + $due_days * 86400;
	if ($facture->create($user) <= 0) {
		fail('cannot create the invoice dated ' . $date . ': ' . (string) $facture->error);
	}
	if ($facture->addline('Prestation exemple', $unitprice, 1.0, 20.0) <= 0) {
		fail('cannot add the line of the invoice dated ' . $date . ': ' . (string) $facture->error);
	}
	// validate() runs with its documented notrigger argument, like the
	// fixtures: every row the statement reads is written before the
	// trigger calls.
	if ($facture->validate($user, '', 0, 1) <= 0) {
		fail('cannot validate the invoice dated ' . $date . ': ' . (string) $facture->error);
	}

	return $facture;
}

/**
 * Record a payment on an invoice, without a bank line (the statement
 * reads llx_paiement only), like the fixtures do.
 *
 * @param Facture $invoice Invoice the payment settles
 * @param string $date Payment date (YYYY-MM-DD)
 * @param float $amount Payment amount
 * @return void
 */
function createPayment($invoice, $date, $amount)
{
	global $db, $user;

	$resql = $db->query('SELECT id FROM ' . MAIN_DB_PREFIX . 'c_paiement WHERE active = 1 ORDER BY id LIMIT 1');
	if (!$resql) {
		fail('cannot read llx_c_paiement: ' . $db->lasterror());
	}
	$obj = $db->fetch_object($resql);
	$db->free($resql);
	if (!$obj) {
		fail('the instance holds no active payment mode');
	}

	$paiement = new Paiement($db);
	$paiement->amounts = array((int) $invoice->id => $amount);
	$paiement->datepaye = strtotime($date);
	$paiement->paiementid = (int) $obj->id;
	$paiement->num_payment = 'Exemple';
	if ($paiement->create($user) <= 0) {
		fail('cannot create the payment dated ' . $date . ': ' . (string) $paiement->error);
	}
}

/**
 * Consume a credit note on a target invoice: the remise_except row the
 * statement and getRemainToPay() read, backdated at the consumption
 * date of the scenario.
 *
 * @param Facture $creditnote Credit note consumed
 * @param Facture $target Invoice the credit note settles
 * @param string $date Consumption date (YYYY-MM-DD)
 * @return void
 */
function consumeCreditNote($creditnote, $target, $date)
{
	global $db, $user;

	$discount = new DiscountAbsolute($db);
	$discount->socid = (int) $target->socid;
	$discount->description = 'Exemple';
	$discount->datec = strtotime($date);
	$discount->amount_ht = abs((float) $creditnote->total_ht);
	$discount->amount_tva = abs((float) $creditnote->total_tva);
	$discount->amount_ttc = abs((float) $creditnote->total_ttc);
	$discount->tva_tx = 0.0;
	$discount->fk_facture_source = (int) $creditnote->id;
	if ($discount->create($user) <= 0) {
		fail('cannot create the discount of the credit note: ' . (string) $discount->error);
	}
	if ($discount->link_to_invoice(0, (int) $target->id) <= 0) {
		fail('cannot consume the credit note on the target invoice: ' . (string) $discount->error);
	}
}

/**
 * Run a streaming export and return the bytes it sent: the exports
 * stream what the page would download (TCPDF 'D', readfile of the
 * temporary XLSX), so the output buffer collects the document.
 *
 * @param callable $export Export that streams the document
 * @return string Document bytes
 */
function captureOutput($export)
{
	ob_start();
	$export();
	return (string) ob_get_clean();
}

// The instance tests run as user 1 of the demo database: an
// administrator promoted by .ci/scripts/setup-test-instance.sh, who
// receives the module rights from .ci/scripts/activate-module.php.
$user = new User($db);
if ($user->fetch(1) <= 0) {
	fail('user 1 of the CI instance cannot be fetched');
}
$user->loadRights();
ensureUserRight('facture', 'creer', '');
ensureUserRight('facture', 'invoice_advance', 'validate');
ensureUserRight('societe', 'client', 'voir');

// The unalterable log of the CI demo instance cannot sign anything on
// the runner, so the scenario disables the module in memory for its
// own writes only (same as the fixtures).
if (!empty($conf->modules['blockedlog'])) {
	unset($conf->modules['blockedlog']);
}

// The examples state amounts in Euros.
if ((string) $conf->currency !== 'EUR') {
	fail('the instance currency is not EUR: ' . (string) $conf->currency);
}

setEmitter('Société Émettrice SAS', "12 rue de l'Industrie", '75011', 'Paris');

// The fictitious account: a French client, so the exports are issued in
// French whatever the language of the instance.
$societe = new Societe($db);
$societe->name = 'Client Exemple SARL';
$societe->address = '25 avenue des Exemples';
$societe->zip = '92230';
$societe->town = 'Gennevilliers';
$societe->client = 1;
$societe->default_lang = 'fr_FR';
$module = getDolGlobalString('SOCIETE_CODECLIENT_ADDON');
if ($module) {
	dol_include_once('/core/modules/societe/' . $module . '.php');
	$mod = new $module($db);
	$next = $mod->getNextValue($societe, 0);
	if (is_string($next) && $next !== '') {
		$societe->code_client = $next;
	} elseif (getDolGlobalString('MAIN_COMPANY_CODE_ALWAYS_REQUIRED') || empty($mod->code_null)) {
		$societe->code_client = 'ECEXEMPLE';
	}
}
$socid = (int) $societe->create($user);
if ($socid <= 0) {
	fail('cannot create the fictitious thirdparty: ' . (string) $societe->error);
}

// The exports are issued in the language of the thirdparty: the field
// is written directly when the create() of this version does not
// carry it (the statement refetches the thirdparty from the row).
$check = new Societe($db);
if ($check->fetch($socid) <= 0 || (string) $check->default_lang !== 'fr_FR') {
	$sql = 'UPDATE ' . MAIN_DB_PREFIX . "societe SET default_lang = 'fr_FR' WHERE rowid = " . $socid;
	if (!$db->query($sql)) {
		fail('cannot set the language of the fictitious thirdparty: ' . $db->lasterror());
	}
}

// The fictitious scenario, statement from 2026-07-01:
// - an old invoice (2 400,00 TTC, due 2026-06-11) still open at the
//   start date and paid in the period: the opening balance of the
//   running balance model and one of its movements;
// - FA of 2026-07-15 (1 200,00 TTC, due 2026-08-14), paid in full:
//   status Payée;
// - FB of 2026-09-02 (2 496,00 TTC, due 2026-10-02), settled by a
//   payment of 996,00 on 2026-10-15 and a credit note of 600,00
//   consumed on it on 2026-09-22: 900,00 remain due, past due;
// - the credit note AV of 2026-09-20 (600,00 TTC), consumed on FB;
// - FC of 2026-11-18 (3 600,00 TTC, due 2026-12-18), unpaid, not due.
$old = createInvoice($socid, Facture::TYPE_STANDARD, '2026-05-12', 2000.0, 30);
$fa = createInvoice($socid, Facture::TYPE_STANDARD, '2026-07-15', 1000.0, 30);
$fb = createInvoice($socid, Facture::TYPE_STANDARD, '2026-09-02', 2080.0, 30);
$av = createInvoice($socid, Facture::TYPE_CREDIT_NOTE, '2026-09-20', 500.0, 0);
$fc = createInvoice($socid, Facture::TYPE_STANDARD, '2026-11-18', 3000.0, 30);

createPayment($fa, '2026-08-20', 1200.0);
createPayment($fb, '2026-10-15', 996.0);
createPayment($old, '2026-11-05', 2400.0);
consumeCreditNote($av, $fb, '2026-09-22');

// The payment card closes a fully paid invoice: the way it does.
if ($fa->setPaid($user) <= 0) {
	fail('cannot close the paid invoice: ' . (string) $fa->error);
}
if ($old->setPaid($user) <= 0) {
	fail('cannot close the paid old invoice: ' . (string) $old->error);
}

dol_include_once('extraitcompte/class/ExtraitCompte.class.php');
dol_include_once('extraitcompte/class/ExtraitCompteExport.class.php');
if (!class_exists('ExtraitCompte') || !class_exists('ExtraitCompteExport')) {
	fail('the module classes cannot be loaded from the deployed module');
}

$extrait = new ExtraitCompte($db);
$data = $extrait->prepareExtraitCompte($socid, '2026-07-01', false, 'all');
if (!is_array($data)) {
	fail('prepareExtraitCompte returned no statement data');
}

// The contract of the scenario, checked on the prepared statement: the
// four documents of the period, the old invoice as the opening
// balance, the credit note settled by its consumed discount, and the
// cent-exact total remaining due the README states.
if (count($data['lines']) !== 4) {
	fail('the statement holds ' . count($data['lines']) . ' lines instead of the 4 documents of the period');
}
expectFigure('opening balance', 2400.0, $data['opening_balance']);
if ((int) $data['opening_count'] !== 1) {
	fail('the opening balance is not carried by exactly one old invoice');
}
expectFigure('total HT of the period', 5580.0, $data['total_ht']);
expectFigure('total TTC of the period', 6696.0, $data['total_ttc']);
expectFigure('total paid of the period', 2196.0, $data['total_paid']);
expectFigure('total remaining due', 4500.0, $data['total_remaining']);
// The lines are checked by amount, not by reference: the numbering of
// the instance decides the references.
$creditnote_settled = false;
$fb_remaining = null;
$fc_due = false;
foreach ($data['lines'] as $line) {
	$total_ttc = (float) $line['total_ttc'];
	$remaining = (float) $line['remaining'];
	if (abs($total_ttc + 600.0) < 0.005) {
		if (abs($remaining) > 0.005) {
			fail('the credit note of 600,00 TTC is not settled by its consumed discount: remaining ' . $remaining);
		}
		$creditnote_settled = true;
	} elseif (abs($total_ttc - 2496.0) < 0.005) {
		$fb_remaining = $remaining;
	} elseif (abs($total_ttc - 3600.0) < 0.005 && $remaining > 0.005) {
		$fc_due = true;
	}
}
if (!$creditnote_settled) {
	fail('the credit note of 600,00 TTC is not in the statement');
}
if ($fb_remaining === null) {
	fail('the invoice of 2 496,00 TTC is not in the statement');
}
if (!$fc_due) {
	fail('the unpaid invoice of 3 600,00 TTC is not in the statement with its amount due');
}
expectFigure('remaining due of the invoice of 2 496,00 TTC', 900.0, $fb_remaining);

$export = new ExtraitCompteExport($db);

$pdf = captureOutput(function () use ($export, $data) {
	$export->streamPdf($data, 'all');
});
if (strncmp($pdf, '%PDF-', 5) !== 0) {
	fail('the captured PDF export does not start with the %PDF- marker');
}

$xlsx = captureOutput(function () use ($export, $data) {
	$export->streamXlsx($data, 'all');
});
if (strncmp($xlsx, "PK\x03\x04", 4) !== 0) {
	fail('the captured XLSX export does not start with the ZIP local file header');
}

$base = 'Extrait_Compte_Client_Exemple_SARL_all';
if (file_put_contents($outdir . '/' . $base . '.pdf', $pdf) === false) {
	fail('cannot write ' . $outdir . '/' . $base . '.pdf');
}
if (file_put_contents($outdir . '/' . $base . '.xlsx', $xlsx) === false) {
	fail('cannot write ' . $outdir . '/' . $base . '.xlsx');
}

echo 'Example exports regenerated through the module code:' . "\n";
echo '  ' . $base . '.pdf  ' . strlen($pdf) . " bytes\n";
echo '  ' . $base . '.xlsx  ' . strlen($xlsx) . " bytes\n";
