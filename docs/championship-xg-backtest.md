# Championship : couverture xG et backtest (10/12/2026)

Rapport produit par `php artisan oracle:data-coverage` et
`ai-service/scripts/backtest_championship_xg.py`. Aucun modèle actif n'a été
remplacé.

> **Mise à jour du 10/12/2026** : le xG de football-data.co.uk est interdit
> pour l'entraînement d'un modèle d'IA. Il est désormais exclu par
> `TeamMatchStat::trainingXg()`. Les chiffres xG de ce rapport qui venaient de
> cette source ne sont donc plus utilisables par un nouvel entraînement ; les
> autres champs de la source restent utilisés pour les autres marchés. Voir
> `docs/data-sources.md`, section « Décision ».

## 1. Couverture avant / après rapprochement des identités

| Mesure | Avant | Après |
| --- | --- | --- |
| Matchs du jeu de données | 9 301 | 8 885 |
| Matchs Championship (ELC) | 1 247 | 831 |
| Matchs ELC avec xG complet | 228 | 228 |
| Couverture xG ELC | 18,28 % | 27,44 % |
| Identités d'équipe en double | 12 paires | 0 |
| Affiches dupliquées | 416 | 0 |

Le rapprochement ne crée aucune donnée : il renomme 500 matchs vers l'identité
canonique (`Birmingham` → `Birmingham City`, `QPR` → `Queens Park Rangers`, …)
puis supprime 416 affiches identiques. Les 12 paires sont prouvées par un alias
explicite (table `team_aliases` ou `config/imports.php`), jamais par la seule
ressemblance des noms ; la commande `oracle:data-coverage` produit le fichier
`ai-service/scripts/championship-team-aliases.json`.

## 2. Ce qui bloque encore le xG en Championnat

- **ELC 2025-26 : 0 match avec xG** (552 matchs). Les fichiers
  football-data.co.uk de cette saison ne contiennent pas `HxG`/`AxG`, et
  11footy n'expose pas de xG par tir pour cette saison importée.
- Le xG ELC n'existe que depuis 2026-08. Une équipe n'a donc pas encore trois
  matchs mesurés au début de la fenêtre de validation.
- Conséquence mesurée : **13 ajustements xG applicables** en validation, contre
  un seuil de 30. Le poids xG est donc fixé à **0**.

## 3. Protocole

| Étape | Avant | Après |
| --- | --- | --- |
| Entraînement | 5 968 | 5 705 |
| Validation | 1 475 (début 2026-03-02) | 1 419 (début 2026-03-01) |
| Holdout | 1 858 (2026-08-25 → 2026-12-09) | 1 761 (2026-08-24 → 2026-12-09) |
| Matchs ELC en validation | 259 | 175 |
| Matchs ELC en holdout | 310 | 204 |

Séparation par date complète, réentraînement par fenêtre, xG strictement
antérieur, poids choisi uniquement sur la validation.

## 4. Validation ELC (sélection du poids)

| Poids xG | Ajustements | Log loss (avant) | Log loss (après) |
| --- | --- | --- | --- |
| 0,00 | 0 | 1,0705 | 1,0895 |
| 0,10 | 13 | 1,0702 | 1,0891 |
| 0,25 | 13 | 1,0699 | 1,0886 |
| 0,50 | 13 | 1,0701 | 1,0888 |
| 1,00 | 13 | 1,0702 | 1,0890 |

Aucun poids non nul n'atteint 30 ajustements : **poids retenu 0,00** dans les
deux cas. Les écarts observés ne sont pas retenus, faute d'échantillon.

## 5. Holdout ELC (jeu rapproché, poids 0)

| Variante | Log loss | Brier | RPS | ECE | Préc. 1N2 | Préc. DC | O/U 2,5 | BTTS | IC 95 % |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| Dixon-Coles seul | 1,0921 | 0,6604 | 0,2330 | 0,0951 | 42,6 % | 67,6 % | 0,7533 | 0,6990 | 1,0517–1,1325 |
| Hybride actuel | 1,0743 | 0,6493 | 0,2282 | 0,0818 | 44,1 % | 72,1 % | 0,7432 | 0,6952 | 1,0377–1,1110 |
| Elo seul | 1,0650 | 0,6437 | 0,2255 | 0,0634 | 43,6 % | 76,0 % | 0,6877 | 0,6835 | 1,0141–1,1159 |
| Baseline globale | 1,0680 | 0,6455 | 0,2278 | 0,0090 | 45,1 % | 74,5 % | 0,6877 | 0,6835 | 1,0363–1,0997 |
| Baseline Championship | 1,0713 | 0,6479 | 0,2288 | 0,0287 | 45,1 % | 74,5 % | 0,6901 | 0,6809 | 1,0485–1,0941 |
| Hybride + xG 1,00 (non retenu) | 1,0655 | 0,6434 | 0,2257 | 0,0797 | 46,6 % | 76,5 % | 0,7203 | 0,6879 | 1,0299–1,1011 |

Score global correspondant (14 compétitions) : hybride 1,0149 ; xG 0,25 1,0128 ;
xG 1,00 1,0111 ; Elo seul 1,0127 ; Dixon-Coles 1,0239.

Par saison (holdout ELC) : 2026-2027 seulement, 204 matchs, hybride 1,0743.

## 6. Décision

- **Poids xG retenu : 0,00.** Couverture insuffisante en validation (13 < 30).
- **Aucune promotion.** Le modèle servi reste `dixon_coles_model.json`.
- Le signal du holdout (xG 1,00 → −0,0088 de log loss par match) est noté mais
  ne doit pas servir à choisir un poids.
- L'hybride actuel est battu en ELC par Elo seul et par la baseline globale :
  sujet distinct du xG, à traiter séparément.

## 7. Prochaine action recommandée

1. Acquérir un xG vérifié pour la Championship 2025-26 (Understat ou Opta,
   licence à confirmer) et importer cette saison avant toute nouvelle
   évaluation.
2. Faire appliquer en base le rapprochement vérifié (12 paires, 416 affiches)
   avec `oracle:merge-duplicate-teams`, après sauvegarde.
3. Réexécuter le backtest une fois la saison 2025-26 couverte : la fenêtre de
   validation devrait alors dépasser 30 ajustements xG.
