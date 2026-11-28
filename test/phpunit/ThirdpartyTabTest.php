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
 * \file    test/phpunit/ThirdpartyTabTest.php
 * \brief   Instance test of the module tab on the thirdparty card
 *          (FR-1, FR-7): a user holding the module right sees the
 *          tab, a user without it does not, and an activation replay
 *          refreshes a tab condition left in llx_const by an older
 *          version of the descriptor (issue #6: Dolibarr itself never
 *          refreshes the row - insert_tabs() tolerates a duplicate
 *          and delete_tabs() removes only the rows of the current
 *          entity - so the module drops and rewrites its own tab
 *          constants at every init()).
 *
 *          Bootstraps against the Dolibarr instance of test.yml the
 *          way .ci/scripts/activate-module.php does, at file scope
 *          so the handles master.inc.php assigns become globals (see
 *          the comment before the class): DOLIBARR_HTDOCS points at
 *          htdocs, and user 1 holds the module right after the
 *          activation script granted it.
 */

use PHPUnit\Framework\TestCase;

// Bootstrap at file scope, before the class declaration: PHPUnit loads a
// test file in the global scope, and master.inc.php assigns its handles
// ($db, $conf, $langs, $user, ...) with plain assignments in the scope of
// the include. Required from inside a method like setUpBeforeClass, those
// handles stay local to that method while the core helpers read them back
// through "global $xxx"; at file scope they become real globals.
$htdocs = getenv('DOLIBARR_HTDOCS');
if ($htdocs && is_file($htdocs.'/master.inc.php')) {
	require_once $htdocs.'/master.inc.php';
	require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
	require_once DOL_DOCUMENT_ROOT.'/core/lib/company.lib.php';
}

class ThirdpartyTabTest extends TestCase
{
	/** @var DoliDB Database handler of the CI instance */
	private static $db;

	/** @var int id of the extraitcompte read right in llx_rights_def */
	private static $rightid = 0;

	public static function setUpBeforeClass(): void
	{
		if (empty($GLOBALS['db']) || !is_object($GLOBALS['db'])) {
			self::fail('DOLIBARR_HTDOCS must point at the htdocs of a Dolibarr instance (see .github/workflows/test.yml)');
		}
		self::$db = $GLOBALS['db'];
	}

	protected function setUp(): void
	{
		global $conf;

		$resql = self::$db->query(
			'SELECT id FROM '.MAIN_DB_PREFIX."rights_def"
			." WHERE module = 'extraitcompte' AND entity = ".((int) $conf->entity)
		);
		self::assertNotFalse($resql, 'cannot read the extraitcompte rights: '.self::$db->lasterror());
		$obj = self::$db->fetch_object($resql);
		self::$db->free($resql);
		self::assertNotNull($obj, 'the extraitcompte right is absent from llx_rights_def: is the module activated?');
		self::$rightid = (int) $obj->id;
	}

	protected function tearDown(): void
	{
		// Everything the tests touch is restored: the module right of
		// the CI user is granted again whatever happened above.
		global $conf;

		$user = new User(self::$db);
		self::assertGreaterThan(0, $user->fetch(1));
		$user->loadRights();
		if (!$user->hasRight('extraitcompte', 'read')) {
			$user->addrights(self::$rightid, '', '', (int) $conf->entity, 1);
			$user->clearrights();
			$user->loadRights();
		}
	}

	/**
	 * Why a hasRight() check failed: the core returns false for a
	 * disabled module, an absent grant row or an entity mismatch, so
	 * the failure message carries the facts instead of a bare boolean.
	 */
	private function rightsDebug(User $user): string
	{
		global $conf;

		$rows = array();
		$resql = self::$db->query(
			'SELECT r.id, r.entity, r.perms, r.subperms, ur.entity AS urentity'
			.' FROM '.MAIN_DB_PREFIX.'rights_def AS r'
			.' LEFT JOIN '.MAIN_DB_PREFIX.'user_rights AS ur'
			.' ON ur.fk_id = r.id AND ur.fk_user = '.((int) $user->id)
			." WHERE r.module = 'extraitcompte'"
		);
		if ($resql) {
			while ($obj = self::$db->fetch_object($resql)) {
				$rows[] = 'rights_def id='.(int) $obj->id.' entity='.(int) $obj->entity
					.' perms='.$obj->perms.' subperms='.$obj->subperms
					.' grant_entity='.($obj->urentity !== null ? (int) $obj->urentity : 'none');
			}
			self::$db->free($resql);
		} else {
			$rows[] = 'rights_def query failed: '.self::$db->lasterror();
		}

		return 'conf->entity='.(int) $conf->entity
			.' user->admin='.(int) $user->admin
			.' isModEnabled='.(isModEnabled('extraitcompte') ? 'yes' : 'no')
			.' rights->extraitcompte='.(isset($user->rights->extraitcompte) ? json_encode($user->rights->extraitcompte) : 'unset')
			.'; '.implode(';', $rows);
	}

	/**
	 * The CI user (rowid 1, the one the pages are read as), with fresh
	 * rights.
	 */
	private function ciUser(): User
	{
		$user = new User(self::$db);
		self::assertGreaterThan(0, $user->fetch(1));
		$user->loadRights();
		return $user;
	}

	/**
	 * Any thirdparty of the dataset: the tests never assert on a
	 * hardcoded rowid of the reference dataset.
	 */
	private function anyThirdpartyId(): int
	{
		$resql = self::$db->query('SELECT rowid FROM '.MAIN_DB_PREFIX.'societe ORDER BY rowid LIMIT 1');
		self::assertNotFalse($resql, 'cannot read llx_societe: '.self::$db->lasterror());
		$obj = self::$db->fetch_object($resql);
		self::$db->free($resql);
		self::assertNotNull($obj, 'the dataset holds no thirdparty');
		return (int) $obj->rowid;
	}

	public function testGrantedUserSeesTheAccountStatementTab(): void
	{
		global $user;

		// hasRight() returns the raw stored value (int 1), not a bool,
		// so the PHPUnit assertions cast it before comparing to true.
		$user = $this->ciUser();
		self::assertTrue((bool) $user->hasRight('extraitcompte', 'read'), 'the CI user does not hold the module right (.ci/scripts/activate-module.php grants it): '.$this->rightsDebug($user));

		$socid = $this->anyThirdpartyId();
		$object = new Societe(self::$db);
		self::assertGreaterThan(0, $object->fetch($socid));

		$head = societe_prepare_head($object);
		$tab = null;
		foreach ($head as $entry) {
			if ((string) ($entry[2] ?? '') === 'extraitcompte') {
				$tab = $entry;
			}
		}
		self::assertNotNull($tab, 'the account statement tab is missing from the thirdparty card although the user holds the module right');
		self::assertStringContainsString('extraitcompte/card.php?id='.$socid, (string) $tab[0], 'the account statement tab does not point at the extract page of the thirdparty');
	}

	public function testUserWithoutTheModuleRightHasNoAccountStatementTab(): void
	{
		global $user;

		$user = $this->ciUser();
		self::assertTrue((bool) $user->hasRight('extraitcompte', 'read'), 'the CI user does not hold the module right to revoke: '.$this->rightsDebug($user));
		$user->delrights(self::$rightid, '', '', 0, 1);
		$user->clearrights();
		$user->loadRights();
		self::assertFalse((bool) $user->hasRight('extraitcompte', 'read'), 'revoking the module right failed');

		$socid = $this->anyThirdpartyId();
		$object = new Societe(self::$db);
		self::assertGreaterThan(0, $object->fetch($socid));

		$head = societe_prepare_head($object);
		foreach ($head as $entry) {
			self::assertNotSame('extraitcompte', (string) ($entry[2] ?? ''), 'the account statement tab is shown to a user without the module right');
		}
	}

	public function testActivationReplayRefreshesTheTabConditionOfAnOlderVersion(): void
	{
		global $user;

		$constname = 'MAIN_MODULE_EXTRAITCOMPTE_TABS_0';
		// The tab row an instance first activated under the 1.0
		// descriptor keeps: its condition tests the two-level right of
		// the pre-17 rights layout, false under Dolibarr 24, which hides
		// the tab although the current right is granted.
		$oldvalue = 'thirdparty:+extraitcompte:ExtraitCompte:extraitcompte@extraitcompte:$user->hasRight("extraitcompte", "extraitcompte", "read"):/extraitcompte/card.php?id=__ID__';

		// Plant the stale row the way an old install holds it.
		$resql = self::$db->query(
			'UPDATE '.MAIN_DB_PREFIX.'const SET value = \''.self::$db->escape($oldvalue)."'"
			." WHERE name = '".$constname."'"
		);
		self::assertNotFalse($resql, 'cannot plant the stale tab condition: '.self::$db->lasterror());

		// Precondition, the symptom of issue #6: the stale condition
		// evaluates false for the granted user, and Dolibarr never
		// refreshes the row on its own.
		$user = $this->ciUser();
		self::assertTrue((bool) $user->hasRight('extraitcompte', 'read'), $this->rightsDebug($user));
		$oldparts = explode(':', $oldvalue);
		self::assertFalse((bool) verifCond($oldparts[4], '2'), 'the precondition is wrong: the old condition evaluates true for the granted user');

		// Replay the activation the way Home - Setup - Modules does.
		dol_include_once('extraitcompte/core/modules/modExtraitCompte.class.php');
		self::assertTrue(class_exists('modExtraitCompte'), 'modExtraitCompte cannot be loaded from the deployed module');
		$module = new modExtraitCompte(self::$db);
		// DolibarrModules::_init() returns 1 on success, 0 on error.
		self::assertSame(1, $module->init(), 'the activation replay failed: '.(string) $module->error);

		// The activation wrote the condition of the current descriptor,
		// and it evaluates true for the granted user.
		$resql = self::$db->query("SELECT value FROM ".MAIN_DB_PREFIX."const WHERE name = '".$constname."'");
		self::assertNotFalse($resql, 'cannot read the tab condition back: '.self::$db->lasterror());
		$row = self::$db->fetch_object($resql);
		self::$db->free($resql);
		self::assertNotNull($row, 'the activation replay wrote no '.$constname.' row');
		$newparts = explode(':', (string) $row->value);
		self::assertMatchesRegularExpression(
			'/hasRight\("extraitcompte", "read"\)/',
			(string) $newparts[4],
			'the activation replay kept the tab condition of an older version instead of the current one'
		);
		self::assertTrue((bool) verifCond((string) $newparts[4], '2'), 'the refreshed tab condition evaluates false for the granted user');
		// The tab URL uses the canonical module directory ("extraitcompte"):
		// a path derived from the deployed location breaks when the module
		// is installed through a symlink named differently from the repo.
		self::assertSame('/extraitcompte/card.php?id=__ID__', (string) $newparts[5], 'the refreshed tab URL does not use the canonical module directory');
	}
}
