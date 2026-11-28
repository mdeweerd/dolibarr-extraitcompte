# TODO

Steps in progress only - completed work lives in the git history and in
the action log. Anything not yet actionable belongs to PLAN.md or to an
issue, not here.

- [ ] Merge the pull request of the branch balanceforward-balance-fix
      (running balance of the balanceforward model, classic reference
      and status columns): the workflows must be green on the head
      (php-lint, pre-commit, phpstan, phan, phpunit-smoke); the merge
      is the maintainer's decision.
- [ ] Merge the pull request of the branch statement-currency (the
      currency of the amounts on the page, the PDF heads and the XLSX
      sheets), stacked on balanceforward-balance-fix: merge it after
      that one; the workflows must be green on its head.
- [ ] Merge the pull request of the branch statement-amount-tests
      (instance test of the running balance amounts), stacked on
      statement-currency: merge it after that one; the workflows must
      be green on its head.
