# TODO

Steps in progress only - completed work lives in the git history and in
the action log. Anything not yet actionable belongs in PLAN.md or an
issue, not here.

- [ ] Merge the pull request of the branch balanceforward-abandoned-fix
      (opening balance skips the abandoned pre-period invoices, seeded
      regression test): the workflows must be green on the head
      (php-lint, pre-commit, phpstan, phan, phpunit-smoke); the merge
      is the maintainer's decision.
- [ ] Phan plugins of ultimateimmo loaded (.phan/plugins/
      ParamMatchRegexPlugin.php and SqlInjectionPlugin.php, copies of
      the Dolibarr core plugins, plus the matching plugin config keys
      and the module name in the name regex): watch the analyse
      workflow on this commit and fix in the code every new finding
      the two plugins raise (the baseline never grows for them);
      purge this entry once the workflow is green.
