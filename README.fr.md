# ExtraitCompte

[![lint](https://github.com/mdeweerd/dolibarr-extraitcompte/actions/workflows/lint.yml/badge.svg)](https://github.com/mdeweerd/dolibarr-extraitcompte/actions/workflows/lint.yml)
[![analyse](https://github.com/mdeweerd/dolibarr-extraitcompte/actions/workflows/analyse.yml/badge.svg)](https://github.com/mdeweerd/dolibarr-extraitcompte/actions/workflows/analyse.yml)
[![test](https://github.com/mdeweerd/dolibarr-extraitcompte/actions/workflows/test.yml/badge.svg)](https://github.com/mdeweerd/dolibarr-extraitcompte/actions/workflows/test.yml)

[English](README.md) | Français

ExtraitCompte ajoute un onglet d'extrait de compte (« Extrait Compte ») à
chaque fiche de tiers de [Dolibarr](https://www.dolibarr.org) : les
factures et les paiements d'un client depuis une date de départ, présentés
selon l'un des cinq modèles d'extrait, avec copie/impression et exports
PDF et XLSX. C'est un module Dolibarr standard (aucune modification du
cœur), déployé dans `htdocs/custom/extraitcompte`.

Le module vise la comptabilité et les usages légaux français : montants
dans la devise principale de l'instance, mention « sous toutes réserves »
sur chaque page, un solde d'ouverture et un solde progressif exacts au
centime avec le total restant dû, et un modèle « état de dettes » au
format que les tribunaux français demandent à un créancier pour prouver
une créance (requête en injonction de payer, déclaration de créance).

## Modèles d'extrait

| Code | Libellé | Contenu |
| --- | --- | --- |
| `classic` | Classique | Détail par facture : HT/TVA/TTC, payé, restant dû, statut, un paiement par ligne, ligne de total |
| `balanceforward` | Solde progressif | Solde d'ouverture, une ligne de mouvement par événement, solde progressif, solde de clôture |
| `openitem` | Postes ouverts | Factures impayées avec date d'échéance et jours de retard |
| `aging` | Balance âgée | Restant dû réparti par jours de retard : non échu, 1-30, 31-60, 61-90, plus de 90 |
| `debtstatement` | État de dettes | Chaque document de la période avec date, référence, échéance, TTC, payé, restant dû et le solde dû |
| `all` | Tous les modèles | Tous les modèles à la suite (une page par modèle dans le PDF, une feuille par modèle dans le XLSX) |

La date de départ est par défaut le premier jour du trimestre précédent.
Quand une facture impayée est antérieure à la date de départ demandée,
l'extrait démarre à la date de cette facture (règle de retour arrière) ;
le modèle à solde progressif garde la date demandée et porte l'impayé
antérieur dans son solde d'ouverture. Les brouillons n'apparaissent dans
aucun modèle ; les factures abandonnées ne sont plus dues et
n'alimentent ni le solde d'ouverture ni aucun mouvement.

## Captures d'écran

Instantanés vectoriels des cinq modèles d'extrait des exports d'exemple
ci-dessous (données fictives, instance française, EUR), chacun sur
environ un cinquième de la largeur de page afin de les montrer tous sur
une seule ligne :

<table>
	<tr>
		<th>Classique</th>
		<th>Solde progressif</th>
		<th>Postes ouverts</th>
		<th>Balance âgée</th>
		<th>État de dettes</th>
	</tr>
	<tr>
		<td><img src="docs/examples/snapshots/classic.svg" alt="Extrait Compte - Classique" width="100%"></td>
		<td><img src="docs/examples/snapshots/balanceforward.svg" alt="Extrait Compte - Solde progressif" width="100%"></td>
		<td><img src="docs/examples/snapshots/openitem.svg" alt="Extrait Compte - Postes ouverts" width="100%"></td>
		<td><img src="docs/examples/snapshots/aging.svg" alt="Extrait Compte - Balance âgée" width="100%"></td>
		<td><img src="docs/examples/snapshots/debtstatement.svg" alt="Extrait Compte - État de dettes" width="100%"></td>
	</tr>
</table>

## Exports d'exemple

Les deux exports du modèle « all » pour un client fictif (« Client
Exemple SARL », extrait au 2026-07-01, chiffres fictifs, TVA 20 %) :

- [Extrait_Compte_Client_Exemple_SARL_all.pdf](docs/examples/Extrait_Compte_Client_Exemple_SARL_all.pdf) - un modèle d'extrait par page
- [Extrait_Compte_Client_Exemple_SARL_all.xlsx](docs/examples/Extrait_Compte_Client_Exemple_SARL_all.xlsx) - une feuille par modèle

Les exemples sont générés, pas faits à la main : le [workflow
example-exports](https://github.com/mdeweerd/dolibarr-extraitcompte/actions/workflows/example-exports.yml)
exécute le code du module lui-même (les vrais exports TCPDF et
PhpSpreadsheet) sur une instance Dolibarr 24.0.4, à partir du compte
fictif que `.ci/scripts/generate-example-exports.php` y installe : une
ancienne facture encore ouverte à la date de départ et payée dans la
période (le solde d'ouverture du modèle progressif), une facture
entièrement payée, une facture réglée par un paiement et un avoir
consommé, et une facture impayée en retard d'échéance. Le workflow se
déclenche manuellement depuis l'onglet Actions ou quand le script
générateur change, et commite ce qu'il a produit. Les exports que le
module diffuse sont nommés `Extrait_Compte_<client>_<modele>_<Y-m-d>.pdf`
(et `.xlsx`) ; les exemples gardent un nom fixe sans la date d'extraction,
qui est le jour du dernier run du workflow.

Le PDF utilise l'instance TCPDF du cœur et son pied de page, le XLSX le
PhpSpreadsheet du cœur : aucune bibliothèque embarquée, les mêmes
structures que les modèles de documents Dolibarr.

## Prérequis

- Dolibarr 24.x (la CI analyse la 24.0 et exécute les tests d'instance
  sur la 24.0.4).
- PHP 8.3 (la version exécutée par chaque job de la CI).

## Installation

1. Copiez le module dans `htdocs/custom/extraitcompte` de votre instance
   Dolibarr (par exemple `git clone` dans `custom/`).
2. Accueil → Configuration → Modules : activez « Extrait Compte » (module
   104201). L'activation se rejoue de façon idempotente et réécrit sa
   condition d'onglet, donc une instance mise à jour depuis une version
   antérieure garde son onglet.
3. Accordez les droits : « Lire les extraits de compte » (lecture)
   conditionne l'onglet, la page et les exports ; « Envoyer l'extrait de
   compte par courriel » (envoi) conditionne en plus l'action d'envoi par
   courriel.
4. Optionnel : Accueil → Configuration → Modules → Extrait Compte →
   réglages pour choisir le modèle d'extrait par défaut
   (`EXTRAITCOMPTE_DEFAULT_MODEL`).

## Utilisation

1. Ouvrez une fiche de tiers et cliquez sur l'onglet « Extrait Compte ».
2. Choisissez le modèle d'extrait, une date de départ (ou toutes les
   dates) et rafraîchissez ; copiez le tableau ou imprimez-le.
3. Exportez l'extrait en PDF ou XLSX, ou envoyez-le par courriel : le PDF
   du modèle sélectionné est joint aux documents du tiers (ECM) et le
   formulaire de courriel du tiers s'ouvre avec l'extrait déjà joint.

## Développement

- `docs/SPECIFICATION.md` est la source unique de vérité (FR/NFR
  numérotés) ; `PLAN.md` le phasage, `TODO.md` les étapes en cours.
- Conventions de travail : `.agents/skill/extraitcompte/SKILL.md`.
- CI (lint, phpstan/phan depuis les bases commises, tests PHPUnit
  d'instance et fumigation de page sur un vrai Dolibarr 24.0.4,
  regénération des exports d'exemple) : `.github/workflows/`.
