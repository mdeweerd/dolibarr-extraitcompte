<?php
/* Copyright (C) 2025-2026	MDW	<mdeweerd@users.noreply.github.com>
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
 * along with this program. If not, see <http://www.gnu.org/licenses/>.
 */

// Load Dolibarr environment
require_once __DIR__.'/../core/bootstrap.php';

// Libraries
require_once DOL_DOCUMENT_ROOT."/core/lib/admin.lib.php";

// Load module class
require_once '../core/modules/modExtraitCompte.class.php';

// Load the statement class for the model list
require_once __DIR__.'/../class/ExtraitCompte.class.php';

// Translations
$langs->loadLangs(array("admin", "extraitcompte@extraitcompte"));

// Access control
if (!$user->admin) accessforbidden();

// Parameters
$action = GETPOST('action', 'aZ09');
$modulename = 'extraitcompte';


/*
 * Actions
 */

if ($action == 'enable') {
    dolibarr_set_const($db, 'MAIN_MODULE_'.strtoupper($modulename), 1, 'chaine', 0, '', $conf->entity);
    $conf->modules[$modulename] = '1';
    setEventMessages($langs->trans('ModuleEnabled'), null, 'mesgs');
} elseif ($action == 'disable') {
    dolibarr_set_const($db, 'MAIN_MODULE_'.strtoupper($modulename), 0, 'chaine', 0, '', $conf->entity);
    $conf->modules[$modulename] = '0';
    setEventMessages($langs->trans('ModuleDisabled'), null, 'mesgs');
} elseif ($action == 'setmodel') {
    // Default statement model (FR-8)
    if (GETPOST('token', 'alpha') !== newToken()) {
        accessforbidden();
    }
    $extrait = new ExtraitCompte($db);
    $newmodel = GETPOST('default_model', 'aZ09');
    if ($extrait->isKnownModel($newmodel)) {
        dolibarr_set_const($db, 'EXTRAITCOMPTE_DEFAULT_MODEL', $newmodel, 'chaine', 0, '', $conf->entity);
        setEventMessages($langs->trans('SetupSaved'), null, 'mesgs');
    } else {
        setEventMessages($langs->trans('ErrorBadStatementModel'), null, 'errors');
    }
}


/*
 * View
 */

$title = $langs->trans("Module104201Name");
$picto = 'generic';

llxHeader('', $title);

// Prepare head array
$h = 0;
$head = array();

$head[$h][0] = $_SERVER["PHP_SELF"];
$head[$h][1] = $langs->trans("ModuleSetup");
$head[$h][2] = 'settings';
$h++;

$head[$h][0] = 'about.php';
$head[$h][1] = $langs->trans("About");
$head[$h][2] = 'about';
$h++;

print dol_get_fiche_head($head, 'settings', '', -1, $picto);

// Module title
$linkback = '<a href="'.DOL_URL_ROOT.'/admin/modules.php?restore_lastsearch_values=1">'.$langs->trans("BackToModuleList").'</a>';
print load_fiche_titre($langs->trans("Module104201Name"), $linkback, $picto);

// Configuration message
print '<div class="info">';
print $langs->trans("Module104201Desc");
print '</div>';
print '<br>';

// Module status and default statement model
$extraitcompte = new ExtraitCompte($db);
$models = $extraitcompte->getModels();
$currentmodel = getDolGlobalString('EXTRAITCOMPTE_DEFAULT_MODEL');
if (!isset($models[$currentmodel])) {
    $currentmodel = 'classic';
}

print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<td>'.$langs->trans("Parameters").'</td>';
print '<td>'.$langs->trans("Value").'</td>';
print '</tr>';

print '<tr class="oddeven">';
print '<td>'.$langs->trans("ModuleStatus").'</td>';
print '<td>';
if (isModEnabled($modulename)) {
    print '<a href="'.$_SERVER["PHP_SELF"].'?action=disable&token='.newToken().'">';
    print img_picto($langs->trans("Enabled"), 'switch_on');
    print '</a>';
} else {
    print '<a href="'.$_SERVER["PHP_SELF"].'?action=enable&token='.newToken().'">';
    print img_picto($langs->trans("Disabled"), 'switch_off');
    print '</a>';
}
print '</td>';
print '</tr>';

print '<tr class="oddeven">';
print '<td>'.$langs->trans("ModuleVersion").'</td>';
print '<td>';
if (isModEnabled($modulename)) {
    $module = new modExtraitCompte($db);
    print $module->version;
}
print '</td>';
print '</tr>';

print '<tr class="oddeven">';
print '<td>'.$langs->trans("DefaultModel").'</td>';
print '<td>';
print '<form method="POST" action="'.$_SERVER["PHP_SELF"].'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="setmodel">';
print '<select name="default_model" class="flat">';
foreach ($models as $model_code => $model_label) {
    print '<option value="'.$model_code.'"'.($currentmodel == $model_code ? ' selected' : '').'>'.dol_escape_htmltag($model_label).'</option>';
}
print '</select>';
print ' ';
print '<input type="submit" class="button" value="'.$langs->trans("Save").'">';
print '</form>';
print '</td>';
print '</tr>';

print '</table>';

print dol_get_fiche_end();

llxFooter();

$db->close();
