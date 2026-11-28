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

        $this->tabs = array();
        $r = 0;

        // $this->tabs[$r] = 'thirdparty:+extraitcompte:ExtraitCompte:$user->rights->extraitcompte->read:/custom/extraitcompte/card.php?id=__ID__';
        // Module directory name (two parents up from this file), e.g. "extraitcompte"
        $moduledir = basename(dirname(__DIR__, 2));
        $taburl = '/'.$moduledir.'/card.php?id=__ID__';
        $this->tabs[$r] = array('data' => 'thirdparty:+extraitcompte:ExtraitCompte:extraitcompte@extraitcompte:$user->hasRight("extraitcompte", "read"):'.$taburl, 'entity' => 0);
    }

    public function init($options = '')
    {
        $sql = array();

        return $this->_init($sql, $options);
    }

    public function remove($options = '')
    {
        $sql = array();

        return $this->_remove($sql, $options);
    }
}
