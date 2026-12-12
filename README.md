# ExtraitCompte

[![lint](https://github.com/mdeweerd/dolibarr-extraitcompte/actions/workflows/lint.yml/badge.svg)](https://github.com/mdeweerd/dolibarr-extraitcompte/actions/workflows/lint.yml)
[![analyse](https://github.com/mdeweerd/dolibarr-extraitcompte/actions/workflows/analyse.yml/badge.svg)](https://github.com/mdeweerd/dolibarr-extraitcompte/actions/workflows/analyse.yml)
[![test](https://github.com/mdeweerd/dolibarr-extraitcompte/actions/workflows/test.yml/badge.svg)](https://github.com/mdeweerd/dolibarr-extraitcompte/actions/workflows/test.yml)

English | [Français](README.fr.md)

ExtraitCompte adds an account statement tab ("Extrait Compte") to every
third party card of [Dolibarr](https://www.dolibarr.org): the invoices and
payments of a client from a start date, presented as one of five statement
models, with copy/print support and PDF and XLSX exports. It is a standard
Dolibarr module (no core file modification), deployed as
`htdocs/custom/extraitcompte`.

The module is aimed at French bookkeeping and legal use: amounts in the
main currency of the instance, a "sous toutes réserves" mention on every
page, an opening/running balance that agrees cent-exact with the total
remaining due, and an "état de dettes" model in the format French courts
ask a creditor to produce to prove a debt (requête en injonction de payer,
déclaration de créance).

## Statement models

| Code | Label (en) | Label (fr) | Content |
| --- | --- | --- | --- |
| `classic` | Classic | Classique | Per-invoice detail: HT/TVA/TTC, paid, remaining due, status, one payment per line, total row |
| `balanceforward` | Running balance | Solde progressif | Opening balance, one movement line per event, running balance, closing balance |
| `openitem` | Open Item | Postes ouverts | Unpaid invoices with due date and days late |
| `aging` | Aging report | Balance âgée | Remaining due bucketed by days past due: not due, 1-30, 31-60, 61-90, over 90 |
| `debtstatement` | Debt statement | État de dettes | Every document of the period with date, reference, due date, TTC, paid, remaining due and the solde dû |
| `all` | All models | Tous les modèles | Every model one after the other (one page per model in the PDF, one sheet per model in the XLSX) |

The start date defaults to the first day of the previous quarter. When an
unpaid invoice predates the requested start date, the extract starts at
that invoice date instead (backtrack rule); the running balance model
keeps the requested start date and carries the older unpaid as its opening
balance. Draft invoices appear in no model; abandoned invoices are not due
anymore and feed neither the opening balance nor any movement.

## Screenshots

Vector snapshots of the five statement models of the example exports below
(fictitious data, French instance, EUR), each about one fifth of the page
width so they all show on a single row:

<table>
	<tr>
		<th>Classic</th>
		<th>Running balance</th>
		<th>Open Item</th>
		<th>Aging report</th>
		<th>Debt statement</th>
	</tr>
	<tr>
		<td><img src="docs/examples/snapshots/classic.svg" alt="Extrait Compte - Classic" width="100%"></td>
		<td><img src="docs/examples/snapshots/balanceforward.svg" alt="Extrait Compte - Running balance" width="100%"></td>
		<td><img src="docs/examples/snapshots/openitem.svg" alt="Extrait Compte - Open Item" width="100%"></td>
		<td><img src="docs/examples/snapshots/aging.svg" alt="Extrait Compte - Aging report" width="100%"></td>
		<td><img src="docs/examples/snapshots/debtstatement.svg" alt="Extrait Compte - Debt statement" width="100%"></td>
	</tr>
</table>

## Example exports

Both exports of the "all" model for a fictitious client ("Client Exemple
SARL", statement from 2026-07-01, fictitious figures, 20% VAT):

- [Extrait_Compte_Client_Exemple_SARL_all.pdf](docs/examples/Extrait_Compte_Client_Exemple_SARL_all.pdf) - one statement model per page
- [Extrait_Compte_Client_Exemple_SARL_all.xlsx](docs/examples/Extrait_Compte_Client_Exemple_SARL_all.xlsx) - one sheet per model

The examples are generated, not hand-made: the [example-exports
workflow](https://github.com/mdeweerd/dolibarr-extraitcompte/actions/workflows/example-exports.yml)
runs the module code itself (the real TCPDF and PhpSpreadsheet exports)
against a Dolibarr 24.0.4 instance, from the fictitious account that
`.ci/scripts/generate-example-exports.php` seeds there: an old invoice
still open at the start date and paid in the period (the opening balance
of the running model), a fully paid invoice, an invoice settled by a
payment and a consumed credit note, and an unpaid one past its due date.
The workflow runs on manual dispatch from the Actions tab or when the
generator script changes, and commits what it produced. The exports the
module streams are named
`Extrait_Compte_<client>_<model>_<Y-m-d>.pdf` (and `.xlsx`); the examples
keep a fixed name without the extraction date, which is the day the
workflow last ran.

The PDF uses the core TCPDF instance and footer, the XLSX the core
PhpSpreadsheet: no bundled library, the same structures as the Dolibarr
document templates.

## Requirements

- Dolibarr 24.x (the CI analyses against 24.0 and runs the instance tests
  against 24.0.4).
- PHP 8.3 (the version every CI job runs).

## Installation

1. Copy the module to `htdocs/custom/extraitcompte` of your Dolibarr
   instance (e.g. `git clone` into `custom/`).
2. Home → Setup → Modules: enable "Extrait Compte" (module 104201). The
   activation replays idempotently and rewrites its tab condition, so an
   instance upgraded from an older version keeps its tab.
3. Grant the rights: "Lire les extraits de compte" (read) gates the tab,
   the page and the exports; "Envoyer l'extrait de compte par courriel"
   (send) additionally gates the send-by-email action.
4. Optional: Home → Setup → Modules → Extrait Compte → settings to choose
   the default statement model (`EXTRAITCOMPTE_DEFAULT_MODEL`).

## Usage

1. Open a third party card and click the "Extrait Compte" tab.
2. Pick the statement model, choose a start date (or all dates) and
   refresh; copy the table or print it.
3. Export the statement as PDF or XLSX, or send it by email: the PDF of
   the selected model is attached to the third party documents (ECM) and
   the third party mail form opens with the statement already attached.

## Development

- `docs/SPECIFICATION.md` is the single source of truth (numbered FR/NFR);
  `PLAN.md` the phasing, `TODO.md` the steps in progress.
- Working conventions: `.agents/skill/extraitcompte/SKILL.md`.
- CI (lint, phpstan/phan from committed baselines, instance PHPUnit tests
  and page smoke against a real Dolibarr 24.0.4, regeneration of the
  example exports): `.github/workflows/`.
