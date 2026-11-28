# Verifying module tabs/pages against a local instance (no web server)

Method used to reproduce and check the thirdparty tab (issue #6) against
the CI MariaDB without standing up Apache. All credentials come from the
environment / test.yml; none are stored here.

## Setup (once per machine)

1. Deploy the module as a real copy (never a symlink — module pages
   include main.inc.php relatively):

   ```
   mkdir -p dolibarr/htdocs/custom/extraitcompte
   tar -C . --exclude=.git --exclude=./dolibarr --exclude=./dolibarr.tar.gz -cf - . \
     | tar -C dolibarr/htdocs/custom/extraitcompte -xf -
   ```

2. Write `dolibarr/htdocs/conf/conf.php` (mysqli, `forceuser` with the
   first demo user as `dolibarr_auto_user`, DB host/port/name/user/pass
   pointing at the CI MariaDB), create `dolibarr/documents/admin/temp`
   and `touch dolibarr/documents/install.lock`.
3. Promote the CI user: `UPDATE llx_user SET admin = 1 WHERE rowid = 1;`

## Activation

```
DOLIBARR_HTDOCS=$PWD/dolibarr/htdocs DOLIBARR_DOCUMENTS_ROOT=$PWD/dolibarr/documents \
MODULE_CLASS=modExtraitCompte RIGHTS_CLASS=extraitcompte \
php .ci/scripts/activate-module.php
```

Then inspect the rows the tab depends on:

- `llx_const` `MAIN_MODULE_EXTRAITCOMPTE_TABS_0` (value = the tab
  declaration, entity 0),
- `llx_rights_def` `module='extraitcompte'` (perms=`read`),
- `llx_user_rights` grant rows for the admin user(s).

## Checking the rendered tab (CLI, per-request semantics)

One PHP process per step — `$conf->modules_parts['tabs']` and `$user`
are loaded per request, so never check a tab in the same process that
ran `init()`/`remove()` after mutating `$conf`:

```php
require_once $htdocs.'/master.inc.php';
require_once DOL_DOCUMENT_ROOT.'/user/class/user.class.php';
require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/company.lib.php';
$u = new User($db); $u->fetch(1); $u->loadRights();
$GLOBALS['user'] = $u;                       // verifCond() evals against the global $user
$object = new Societe($db); $object->fetch(1);
foreach (societe_prepare_head($object) as $h) { /* $h[2] === 'extraitcompte' => tab present */ }
```

Gotcha: reloading `$conf` with `new Conf($db)` in the same process loses
`$conf->dol_document_root` and breaks `dol_include_once()`; use a fresh
process instead.

## Activation cycle

Deactivation is `$module->remove()`, reactivation is
`$module->init()` (what Home - Setup - Modules calls). Run each in its
own process, then run the tab check in a third fresh process:
remove() leaves the entity-0 `*_TABS_*` row (core `delete_tabs()` only
removes current-entity rows); init() drops the module's own `*_TABS_*`
rows before `_init()` replays `insert_tabs()`, so the stored condition
always matches the current descriptor.

## PHPUnit

```
DOLIBARR_HTDOCS=$PWD/dolibarr/htdocs DOLIBARR_DOCUMENTS_ROOT=$PWD/dolibarr/documents \
php phpunit-9.6.29.phar test/phpunit/ThirdpartyTabTest.php
```

The test file bootstraps master.inc.php at file scope (so the handles
become real globals) and covers: tab present for the granted user, tab
absent without the module right, activation replay refreshing a stale
tab condition left by an older descriptor.
