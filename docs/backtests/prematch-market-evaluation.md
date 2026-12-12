# Évaluation du modèle avec les cotes pré-match

Date : 2026-12-11.

## Objectif et protocole

Comparer le mélange 1N2 actuel à des références de marché en n'utilisant que
la dernière série complète de cotes 1N2 horodatée **strictement avant** le
coup d'envoi. Les probabilités du bookmaker sont normalisées en retirant la
marge. Une cote capturée à l'heure du match ou après est exclue.

Le backtest est chronologique : les probabilités sont recalculées au fil du
temps avec au moins 300 matchs d'historique, puis réajustées tous les 100 matchs.
Les trois scénarios sont évalués sur les mêmes 297 rencontres.

## Dernier point de contrôle : 297 matchs

| Scénario | Log loss (297 matchs) | Écart à la production |
| --- | ---: | ---: |
| Mélange actuellement servi | **0,9935** | — |
| Structure 60 % / Elo 40 % / marché 90 % | **0,9736** | −0,0199 |
| Marché seul | **0,9719** | −0,0216 |
| Sans marché (structure 60 % / Elo 40 %) | **1,0062** | +0,0127 |

Les deux scénarios qui utilisent le marché battent la production sur cet
échantillon : test Diebold–Mariano contre la production, p = 0,0063 pour le
mélange et p = 0,0097 pour le marché seul. Le marché seul fait légèrement
mieux (0,0017 de log loss), mais aucun test pair-à-pair entre ces deux
scénarios n'a été calculé. Le contrôle sans marché fait moins bien que la
production (p = 0,0011).

Les résultats indiquent que les cotes pré-match apportent un signal fort dans
ce jeu de données. Ils ne prouvent pas encore que les poids candidats
améliorent durablement le système ni qu'ils conviennent à chaque ligue. En
particulier, le réglage à 90 % avait été sélectionné au cours d'une analyse
antérieure sur des cotes de clôture, et non sur un jeu de validation totalement
indépendant. Le scénario « sans marché » est un contrôle diagnostique.

## Règle de sélection unique

Les rapports doivent compter les mêmes matchs. La règle retenue est **prematch**,
désormais la valeur par défaut de `--market-odds` :

- dernier relevé complet de 1N2, même bookmaker et même horodatage ;
- horodatage **strictement antérieur** au coup d'envoi ;
- le drapeau `is_closing` est ignoré.

Cette règle donne **304 matchs** au 12 décembre 2026, sur 8 954 terminés. Le
rapport du 11 décembre en comptait 297 : la règle était la même, 7 matchs se
sont terminés depuis.

Les autres comptes viennent de règles différentes, à ne pas comparer :

| Règle | Matchs | Usage |
| --- | ---: | --- |
| `prematch` (par défaut) | 304 | Toutes les mesures de poids |
| `live` (drapeau `is_closing = false`) | 319 | Diagnostic seulement |
| `live`, limité aux 6 000 derniers matchs | 235 | Ancienne mesure, remplacée |
| `closing` | 4 906 | Référence de clôture |

`live` compte 15 séries horodatées au coup d'envoi ou après, que `prematch`
rejette, et ignore les séries antérieures déjà marquées comme clôture.

## Collecte en cours et couverture

L'export contient 8 954 matchs terminés, dont **304** possèdent une série
complète de trois cotes pré-match. Les 297 rencontres du calcul du 11 décembre
se répartissaient ainsi :

| Ligue | Matchs évaluables | Ligue | Matchs évaluables |
| --- | ---: | --- | ---: |
| Premier League (PL) | 49 | La Liga (PD) | 39 |
| Bundesliga (BL1) | 33 | Ligue 1 (FL1) | 32 |
| Serie A (SA) | 31 | Championship (ELC) | 18 |
| Segunda División (PD2) | 14 | Belgique (OF-BE1) | 8 |
| Pays-Bas (OF-NL1) | 16 | Portugal (OF-PT1) | 17 |
| Turquie (OF-TR1) | 15 | Grèce (OF-GR1) | 13 |
| Ligue des champions (CL) | 5 | 2. Bundesliga (BL2) | 7 |

Le planificateur Docker est actif. La synchronisation gratuite
`oracle:sync-football-data-uk-fixtures` passe deux fois par jour ; le dernier
relevé observé dans la base est du 11 décembre 2026 à 13:07 UTC. À cet instant,
la base contenait des cotes 1N2 non-closing pour 339 matchs distincts de cette
source, dont 297 déjà terminés et exportables. L'API payante The Odds API est
désactivée. La collecte gratuite progresse donc sans consommer son quota.

Les 297 matchs représentent 5,0 % des 6 000 terminés. Les compétitions restent
déséquilibrées et leurs sous-échantillons ne suffisent pas à décider de poids
par ligue. L'export comporte aussi zéro match avec xG exploitable : cette
expérience évalue le 1N2 et les cotes, pas l'apport du xG.

Football-Data.co.uk met à jour `fixtures.csv` principalement deux fois par
semaine. Le connecteur conserve son en-tête `Last-Modified` comme horodatage ;
il n'invente pas l'heure d'exécution comme heure de changement de cote. Les
cotes de clôture historiques, timestampées exactement au coup d'envoi, sont
volontairement rejetées. Pour une heure de changement bookmaker plus précise,
il faudra une source qui publie ces timestamps ou un fournisseur de cotes avec
une collecte compatible avec le budget.

## Décision

Aucun poids de production n'a été changé. La collecte actuelle est active et
l'échantillon a grandi de 253 à 297 matchs depuis le premier calcul. Il faut
la laisser s'accumuler, puis réserver une période future indépendante au test,
sans réutiliser cette période pour choisir les poids. Il faudra aussi vérifier
la calibration et les résultats séparément par ligue avant toute activation.

## Reproduction

L'exporteur accepte `--market-odds=prematch` :

```bash
docker compose exec -T web php artisan oracle:export-xg-dataset \
  --limit=20000 \
  --output=storage/app/backtest/prematch-dataset.json
```

`--market-odds=prematch` est la valeur par défaut depuis le 12 décembre 2026.

Comparaison à poids fixes sur ces cotes :

```bash
docker compose cp storage/app/backtest/prematch-dataset.json ai-service:/app/data/prematch-dataset.json
docker compose cp ai-service/scripts/tune_blend_weights.py ai-service:/app/scripts/
MSYS2_ARG_CONV_EXCL='*' docker compose exec -T ai-service \
  python -m scripts.tune_blend_weights --dataset /app/data/prematch-dataset.json \
  --mode compare --weights "0.6,0.4,0,0,0.9" \
  --output-json /app/data/blend-prematch-compare.json \
  --output-md /app/data/blend-prematch-compare.md
```

Les rapports numériques générés sont `ai-service/data/prematch-prod-vs-market-heavy.json`,
`ai-service/data/prematch-market-only.json` et
`ai-service/data/prematch-no-market.json` (artefacts locaux ignorés par Git).
