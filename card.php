<?php
/* Copyright (C) 2025-2026	MDW	<mdeweerd@users.noreply.github.com>
 */
// Load Dolibarr environment
require_once __DIR__.'/core/bootstrap.php';

global $db, $langs, $user, $conf;

// Load translation files required by the page
$langs->loadLangs(array("companies", "bills", "payments", "extraitcompte@extraitcompte"));

$client_id = (int) GETPOST('id', 'int');
$start_date = GETPOST('start_date', 'alpha');
$all_dates = GETPOST('all_dates', 'alpha');
$model = GETPOST('model', 'aZ09');

$result = restrictedArea($user, 'societe', '', '');

// The tab condition and the page both enforce the module read right (FR-7)
if (empty($user->hasRight('extraitcompte', 'read'))) {
    accessforbidden();
}

// Load the ExtraitCompte class
require_once __DIR__.'/class/ExtraitCompte.class.php';
$extraitCompte = new ExtraitCompte($db);

// Statement model (FR-8): the selection of the page, else the default
// set on the admin page, else the classic model
if (!$extraitCompte->isKnownModel($model)) {
    $model = getDolGlobalString('EXTRAITCOMPTE_DEFAULT_MODEL');
    if (!$extraitCompte->isKnownModel($model)) {
        $model = 'classic';
    }
}

// Exports (FR-9, FR-10): stream the PDF or the XLSX of the selected
// model ('all' = every model), before any page output.
$export_pdf = GETPOST('export_pdf', 'alpha');
$export_xlsx = GETPOST('export_xlsx', 'alpha');
if ($export_pdf || $export_xlsx) {
    if (GETPOST('token', 'alpha') !== newToken()) {
        accessforbidden();
    }
    $data = $extraitCompte->prepareExtraitCompte($client_id, $start_date, $all_dates, $model);
    if ($data !== false) {
        require_once __DIR__.'/class/ExtraitCompteExport.class.php';
        $export = new ExtraitCompteExport($db);
        if ($export_pdf) {
            $export->streamPdf($data, $model);
        } else {
            $export->streamXlsx($data, $model);
        }
    }
    exit;
}

// Send by email (FR-13): generate the PDF of the selected model and
// attach it to the thirdparty documents (ECM index) first, so a copy
// stays on the card, then open the mail form of the thirdparty card
// with the file already attached. No mode=init on the redirect: it
// would clear the attached files of the form.
$send_email = GETPOST('send_email', 'alpha');
if ($send_email) {
    // FR-13: the send action needs the email right (send) on top of the
    // statement right (read) already enforced for the whole page, and
    // the CSRF token
    if (!$user->hasRight('extraitcompte', 'send')) {
        accessforbidden();
    }
    if (GETPOST('token', 'alpha') !== newToken()) {
        accessforbidden();
    }
    $data = $extraitCompte->prepareExtraitCompte($client_id, $start_date, $all_dates, $model);
    if ($data !== false) {
        $thirdparty_send = new Societe($db);
        $thirdparty_send->fetch($client_id);
        require_once __DIR__.'/class/ExtraitCompteExport.class.php';
        $export = new ExtraitCompteExport($db);
        $attached = $export->attachStatementPdf($data, $model, $thirdparty_send);
        if ($attached !== false) {
            require_once DOL_DOCUMENT_ROOT.'/core/class/html.formmail.class.php';
            $formmail = new FormMail($db);
            // Same track id as the mail form of the thirdparty card, so
            // the file shows up attached there
            $formmail->trackid = 'thi'.$client_id;
            $formmail->clear_attached_files();
            $formmail->add_attached_files($attached['fullpath'], $attached['filename'], dol_mimetype($attached['fullpath']));
            setEventMessages($langs->trans('StatementAttachedToThirdparty', $attached['filename']), null, 'mesgs');
            header('Location: '.DOL_URL_ROOT.'/societe/card.php?socid='.$client_id.'&action=presend#formmailbeforetitle');
            exit;
        }
        setEventMessages($langs->trans('ErrorStatementAttachFailed'), null, 'errors');
    }
}

// Include the library for dol_get_fiche_head
require_once DOL_DOCUMENT_ROOT.'/core/lib/company.lib.php';


$thirdparty = new Societe($db);
$thirdparty->id = $client_id;
$thirdparty->fetch($client_id);

$head = societe_prepare_head($thirdparty);
$title = $langs->trans("ThirdParty");
$picto = 'company';

// Display the header with the tab list
llxHeader('', $langs->trans('ExtraitCompte'));

  // $linkback = '<a href="'.DOL_URL_ROOT.'/comm/card.php?soc_id='.$client_id.'">'.$langs->trans("BackToList").'</a>';
  $linkback = '';

 print dol_get_fiche_head($head, 'extraitcompte', $langs->trans("ExtraitCompte"), -1, 'company');
    dol_banner_tab($thirdparty, 'socid', $linkback, ($user->socid ? 0 : 1), 'rowid', 'nom');

// Display start date filter form and statement model selection
print '<div class="fichecenter">';
print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'?id='.$client_id.'" class="form-inline">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<div class="div-table-responsive-no-min">';
print '<table class="noborder" width="100%">';
print '<tr class="liste_titre">';
print '<td>'.$langs->trans("StartDate").'</td>';
print '<td>'.$langs->trans("ModelSelection").'</td>';
print '<td></td>';
print '</tr>';
print '<tr>';
print '<td>';
print '<input type="date" name="start_date" class="flat" value="'.($start_date ? $start_date : '').'">';
print '</td>';
print '<td>';
print '<select name="model" class="flat">';
foreach ($extraitCompte->getModels() as $model_code => $model_label) {
    print '<option value="'.$model_code.'"'.($model == $model_code ? ' selected' : '').'>'.dol_escape_htmltag($model_label).'</option>';
}
print '</select>';
print '</td>';
print '<td>';
print '<input type="submit" class="button" value="'.$langs->trans("Refresh").'">';
print '<input type="submit" name="all_dates" class="button" value="'.$langs->trans("All").'">';
print '<input type="submit" name="export_pdf" class="button" value="'.$langs->trans("ExportPdf").'">';
print '<input type="submit" name="export_xlsx" class="button" value="'.$langs->trans("ExportXlsx").'">';
if ($user->hasRight('extraitcompte', 'send')) {
    print '<input type="submit" name="send_email" class="button" value="'.$langs->trans("SendByEmail").'">';
}
print '<button type="button" class="button" onclick="copyTableToClipboard()">'.$langs->trans("Copy").'</button>';
print '</td>';
print '</tr>';
print '</table>';
print '</div>';
print '</form>';
print '</div>';

// Print styles - only show the extract content when printing
print '<style type="text/css" media="print">';
print '  html, body { background: white !important; color: black !important; }';
print '  #id-container > .side-nav, header, nav, footer, .tabs, .fichecenter, .fichehead, .ficheend, .footpart, .menubar, .topmenu, .leftmenu, #tmenu_tooltip, #dialogforpopup, #page_y, .arearef, .underrefbanner, br { display: none !important; }';
print '  #extraitcompte-tab-content { margin: 0 !important; padding: 10px !important; width: 167% !important; transform: scale(0.6); transform-origin: top left; }';
print '  #extraitcompte-tab-content h1 { margin: 0 0 10px 0 !important; }';
print '  #extraitcompte-tab-content table { border-collapse: collapse !important; }';
print '  #extraitcompte-tab-content tr { page-break-inside: avoid; }';
print '</style>';

print '<br>';



//    print dol_get_fiche_head($head, 'extraitcompte', $langs->trans("VATPayment"), -1, 'company', 0, '', '', 0, '', 1);


// Display the extract
$extraitCompte->displayExtraitCompte($client_id, $start_date, $all_dates, $model);

// Display the footer with the tab list
print dol_get_fiche_end();

// Copy to clipboard JavaScript with CSV escaping for line breaks in cells
print '<script>';
print 'function escapeCsvField(text) {';
print '  var dq = String.fromCharCode(34);';
print '  text = text.replace(new RegExp(dq, "g"), dq + dq);';
print '  if (text.indexOf("\\n") >= 0 || text.indexOf("\\t") >= 0 || text.indexOf(dq) >= 0) {';
print '    return dq + text + dq;';
print '  }';
print '  return text;';
print '}';
print '';
print 'function copyTableToClipboard() {';
print '  var contentDiv = document.getElementById("extraitcompte-tab-content");';
print '  if (contentDiv) {';
print '    var tables = contentDiv.querySelectorAll("table");';
print '    var text = "";';
print '    var title = contentDiv.querySelector("h1");';
print '    if (title) {';
print '      text = escapeCsvField(title.textContent.trim());';
print '    }';
print '    tables.forEach(function(table) {';
print '      var rows = table.querySelectorAll("tr");';
print '      rows.forEach(function(row) {';
print '        var cells = row.querySelectorAll("td, th");';
print '        if (cells.length) {';
print '          var rowText = Array.from(cells).map(function(cell) {';
print '            return escapeCsvField(cell.textContent.trim());';
print '          }).join("\\t");';
print '          if (text) text += "\\n";';
print '          text += rowText;';
print '        }';
print '      });';
print '    });';
print '    if (text) {';
print '      navigator.clipboard.writeText(text).then(function() {';
print '        alert("'.$langs->trans("CopiedToClipboard").'");';
print '      });';
print '    }';
print '  }';
print '}';
print '</script>';

llxFooter();

$db->close();
