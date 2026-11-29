<?php
/* Copyright (C) 2025-2026	MDW	<mdeweerd@users.noreply.github.com>
 */
include_once DOL_DOCUMENT_ROOT.'/core/modules/DolibarrModules.class.php';

class modExtraitCompte extends DolibarrModules
{
    public function __construct($db)
    {
        global $langs, $conf;

        $this->db = $db;
        $this->numero = 104201;
        $this->rights_class = 'extraitcompte';
        $this->family = "financial";
        $this->module_position = '500';
        $this->name = preg_replace('/^mod/i', '', get_class($this));
        $this->description = "Module to generate account extract for a client";
        $this->descriptionlong = "This module allows you to generate an account extract for a client in Dolibarr.";
        $this->editor_name = 'Your Company';
        $this->editor_url = 'http://www.example.com';
        $this->version = '1.1';
        $this->const_name = 'MAIN_MODULE_' . strtoupper($this->name);
        $this->picto = 'generic';

        $this->dirs = array("/extraitcompte/temp");

        $this->config_page_url = array("extraitcompte.php@extraitcompte");

        $this->langfiles = array("extraitcompte@extraitcompte");

        $this->depends = array();
        $this->requiredby = array();
        $this->conflictwith = array();
        $this->need_dolibarr_version = array(3, 0);
        $this->phpmin = array(5, 2);
        $this->need_javascript_ajax = 0;

        // Constants added at activation (idempotent guarded inserts)
        // FR-8: default statement model of the extract page
        $this->const = array(
            0 => array('EXTRAITCOMPTE_DEFAULT_MODEL', 'chaine', 'classic', 'Default statement model', 0)
        );

        $this->tabs = array();
        $this->dictionaries = array();

        $this->boxes = array();
        $this->cronjobs = array();

        $this->rights = array();
        $this->rights_class = 'extraitcompte';
        $r = 0;

        $this->rights[$r][0] = $this->numero . sprintf("%02d", $r + 1);
        $this->rights[$r][1] = 'Lire les extraits de compte';
        //$this->rights[$r][2] = 'r';
        //$this->rights[$r][3] = 0;
        // Dolibarr 24 rights layout: key 4 is the first level (perms),
        // key 5 the second (subperms), the module comes from
        // rights_class. The single-level 'read' right lives in
        // $user->rights->extraitcompte->read:
        // hasRight('extraitcompte', 'read').
        $this->rights[$r][4] = 'read';
        $r++;

        // Sending the statement by email is a distinct permission
        // (FR-13): the single-level 'send' right lives in
        // $user->rights->extraitcompte->send:
        // hasRight('extraitcompte', 'send').
        $this->rights[$r][0] = $this->numero . sprintf("%02d", $r + 1);
        $this->rights[$r][1] = 'Envoyer l\'extrait de compte par courriel';
        $this->rights[$r][4] = 'send';
        $r++;

        $this->tabs = array();
        $r = 0;

        // $this->tabs[$r] = 'thirdparty:+extraitcompte:ExtraitCompte:$user->rights->extraitcompte->read:/custom/extraitcompte/card.php?id=__ID__';
        // The module directory name is fixed ("extraitcompte", as in
        // rights_class and langfiles): deriving it from the real path of
        // this file breaks when the module is deployed through a symlink
        // whose name differs from the repository directory.
        $this->tabs[$r] = array('data' => 'thirdparty:+extraitcompte:ExtraitCompte:extraitcompte@extraitcompte:$user->hasRight("extraitcompte", "read"):/extraitcompte/card.php?id=__ID__', 'entity' => 0);
    }

    public function init($options = '')
    {
        // Dolibarr never refreshes an existing tab row of llx_const:
        // insert_tabs() tolerates a duplicate row and delete_tabs()
        // removes only the rows of the current entity, so the tab
        // declared with 'entity' => 0 keeps the condition of the
        // version that was first activated forever (issue #6: an
        // instance upgraded from the pre-17 right layout kept
        // hasRight("extraitcompte", "extraitcompte", "read") and lost
        // its tab although the current right was granted). The module
        // owns its tab constants: it drops them before _init() replays
        // insert_tabs(), so every activation writes the condition of
        // the current descriptor.
        $err = 0;
        $sql = "DELETE FROM ".MAIN_DB_PREFIX."const"
            ." WHERE name LIKE '".$this->db->escape($this->const_name)."_TABS%'";
        $resql = $this->db->query($sql);
        if (!$resql) {
            $this->error = $this->db->lasterror();
            $err++;
        }

        return $this->_init(array(), $options) + $err;
    }

    public function remove($options = '')
    {
        $sql = array();

        return $this->_remove($sql, $options);
    }
}
