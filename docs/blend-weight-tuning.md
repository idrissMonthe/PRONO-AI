# Réglage mesuré des poids du 1N2

Date : 2026-12-11.

Ce document mesure les constantes du 1N2 publié contre une sélection
chronologique. Aucune constante n'est activée : le modèle servi est inchangé.

## Constantes mesurées

Dans `ai-service/app/main.py`, `blend_published_1n2()` combine :

- 65 % Dixon-Coles (dont les spécialistes de marché pèsent 45 %) ;
- 25 % Elo ;
- 10 % forme ;
- puis 25 % de marché (60 % si l'historique d'une équipe est mince).

Ces valeurs n'avaient jamais été comparées à une alternative mesurée : le
payload d'entraînement ne contenait pas de cotes historiques.

## Ce qui a été ajouté

1. `oracle:export-xg-dataset` écrit maintenant les probabilités 1N2 du marché :
   `market_home`, `market_draw`, `market_away`, `market_odds_kind`. La règle par
   défaut est `prematch` : la dernière série complète strictement antérieure au
   coup d'envoi, quel que soit le drapeau `is_closing`. C'est la seule règle qui
   donne le même compte dans tous les rapports. `--market-odds=closing` garde la
   clôture ; `--market-odds=live` ne prend que les cotes marquées non-closing
   (diagnostic). La marge est retirée comme en production
   (`OddsService::proportionalProbabilities`).
2. `ai-service/scripts/tune_blend_weights.py` choisit les poids sur une fenêtre
   de validation chronologique, puis note une seule fois la fenêtre de test.
   `--mode blend` règle Dixon-Coles / Elo / forme / spécialistes / marché ;
   `--mode dc` règle `xi` et la régularisation L2 par compétition. `rho` est
   déjà estimé par le modèle, donc il n'est pas réglé.

## Résultats

Jeu de données : 6 000 matchs (2025-08-09 → 2026-12-09), 4 803 avec une cote
1N2 complète. Entraînement initial : 300 matchs ; validation : 2 850 ; test :
2 850. Réentraînement tous les 100 matchs.

### Mélange global

La référence de production applique bien la règle du service : 25 % de marché,
porté à 60 % quand une équipe a moins de 5 matchs.

| Choix | Structurel | Elo | Forme | Spécialistes | Marché | Log loss test |
| --- | --- | --- | --- | --- | --- | --- |
| Production (25 %, 60 % si historique mince) | 0,65 | 0,25 | 0,10 | 0,45 | 0,25 / 0,60 | 0,9946 |
| Sélection | 0,60 | 0,40 | 0,00 | 0,00 | 0,90 | 0,9818 |

Le gain est significatif (Δ −0,0128, Diebold-Mariano p < 0,001). La forme et
les spécialistes sont écartés. Mais le poids de marché choisi touche le plafond
de la grille : le gain vient surtout d'un report vers le marché, pas d'un
meilleur modèle.

### Par compétition

Les poids choisis par ligue touchent aussi le plafond de marché (0,8 ou 0,9)
partout. Trois ligues gagnent de façon significative contre les constantes :
PD (Δ −0,0220, p = 0,0045), PD2 (Δ −0,0156, p = 0,033) et ELC
(Δ −0,0122, p = 0,040). Les autres écarts ne sont pas significatifs.

### Hyperparamètres Dixon-Coles par compétition

| Compétition | Réglage choisi | Δ log loss test | p |
| --- | --- | --- | --- |
| BL2 | xi=0,001, L2=0,05 | −0,0015 | 0,64 |
| ELC | xi=0,0035, L2=0,05 | −0,0054 | 0,087 |
| PD | xi=0,001, L2=0,01 | +0,0036 | — |
| PD2 | xi=0,001, L2=0,05 | +0,0037 | 0,107 |
| PL | xi=0,0035, L2=0,05 | +0,0211 | — |
| SA | xi=0,001, L2=0,01 | +0,0000 | — |

Aucun gain significatif, et la Premier League perd nettement. Les paramètres
globaux restent donc justifiés.

### Cotes pré-match, règle par défaut

Même comparaison, sans nouvelle sélection : les poids restent 0,60 / 0,40 /
0 / 0 / 0,90. Seule la source des cotes change : dernière série complète avant
le coup d'envoi (`--market-odds=prematch`), sur tous les matchs terminés.

| Cotes pré-match, 304 prédictions | Log loss |
| --- | --- |
| Production (25 %, 60 % si historique mince) | 0,9884 |
| Poids 0,60 / 0,40 / 0 / 0 / 0,90 | 0,9680 |

Écart −0,0204, Diebold-Mariano p = 0,0036. Le gain tient avec les cotes réelles
du produit, pas seulement avec la clôture.

La sélection pré-match ci-dessous tranche ce plafond.

### Sélection sur les cotes pré-match

Même mode `blend`, même grille et même protocole que la mesure sur la clôture,
mais sur le jeu de données pré-match : 6 000 matchs, 297 avec une cote 1N2.

Ces cotes sont récentes : la première date du 5 décembre 2025, et 214 des 297
arrivent après novembre 2026. Avec la découpe standard (300 / 2 850 / 2 850),
la validation ne contient qu'un seul match coté. Aucune sélection n'est donc
possible ainsi ; la fenêtre a été déplacée. Validation : les 139 premières
prédictions pré-match (indices 1 500 → 5 800). Test : les 158 suivantes.

| Sélection | DC | Elo | Forme | Spécialistes | Marché | Log loss test |
| --- | --- | --- | --- | --- | --- | --- |
| Cotes de clôture (2 411 matchs) | 0,60 | 0,40 | 0,00 | 0,00 | 0,90 | 0,9818 |
| Cotes pré-match (158 matchs) | 1,00 | 0,00 | 0,00 | 0,60 | 0,90 | 1,0181 |

Les poids retenus changent : l'Elo tombe à zéro, les spécialistes passent de 0
to 0,60 et Dixon-Coles de 0,60 à 1,00. Le marché reste au plafond 0,90 dans
les deux cas.

Le gain sur la fenêtre de test pré-match est de −0,0078 de log loss, avec
p = 0,41 : il n'est pas significatif. La sélection n'a porté que sur 139 matchs,
donc elle est instable.

Sur les 297 prédictions pré-match notées avec ces poids fixes, le gain redevient
significatif : 0,9737 contre 0,9935 pour la production, Δ −0,0198, p = 0,0072.

Conclusion : les deux mesures pré-match donnent un gain significatif sur
l'ensemble des cotes pré-match, mais pas sur la petite fenêtre de test. Aucun
poids n'est activé.

### Grille de marché étendue au-delà de 0,9

Même découpe (139 prédictions de validation, 158 de test), grille de marché
étendue de 0,4 à 1,0 par pas fins. L'option `--market-curve` du tuner note
chaque poids : le meilleur mélange est choisi sur la validation, puis noté sur
le test. Aucun second script.

| Poids marché | Log loss validation | Log loss test | Δ vs production | p |
| --- | --- | --- | --- | --- |
| 0,80 | 0,9271 | 1,0190 | −0,0069 | 0,41 |
| 0,90 | 0,9233 | 1,0181 | −0,0078 | 0,41 |
| 0,925 | 0,9225 | 1,0179 | −0,0079 | 0,41 |
| 0,95 | 0,9216 | 1,0178 | −0,0080 | 0,42 |
| 0,975 | 0,9208 | 1,0177 | −0,0081 | 0,43 |
| 1,00 | 0,9200 | 1,0176 | −0,0082 | 0,44 |

La courbe descend encore après 0,9 : l'optimum est le marché seul, à 1,00.
Il n'y a pas de maximum intérieur. La sélection précédente touchait le plafond
parce que le plafond était la borne de la grille.

Sur les 297 prédictions pré-match avec le marché seul : 0,9719 contre 0,9935,
Δ −0,0216, p = 0,0097. Le gain est un peu plus fort qu'avec 0,90 de marché
(0,9737, p = 0,0072), mais il ne reste pas significatif sur la fenêtre de test
de 158 matchs (p = 0,44).

À 1,00 de marché, le mélange ne sert plus à rien : la prédiction publiée est
la cote. Le gain mesure donc l'écart entre le marché et le modèle, pas un
apport du modèle. Aucun poids n'est activé.

## Décision

Je garde le mélange tel quel et je documente le renoncement au marché seul.
Aucun nouveau poids n'est activé.

1. **Le gain n'est pas significatif là où il faudrait.** Le seul test
   chronologique disponible porte sur 158 prédictions pré-match, avec p = 0,44.
   Le gain significatif (p = 0,0097) vient de l'ensemble des 297 prédictions,
   pas d'une fenêtre de test tenue à l'écart.
2. **L'optimum au bord signifie que le modèle ne sert plus.** À 1,00, la
   prédiction publiée est la cote du bookmaker. Le produit perd son apport et
   ne peut plus se distinguer du marché.
3. **Plafonner le marché ne demande aucune mesure nouvelle.** Le service est
   déjà plafonné : 25 % de marché, 60 % si une équipe a moins de 5 matchs. Il
   n'y a rien à changer tant qu'un poids plus haut n'a pas gagné sur un test
   chronologique.

Ce qui rouvrirait le choix : au moins 500 prédictions pré-match dans une
fenêtre de test tenue à l'écart, un optimum intérieur (poids de marché sous
0,90) et p < 0,05. Alors un poids plus haut deviendrait défendable.

Une limite reste non chiffrée : le mélange est noté avant
`project_lambdas_to_dixon_coles`. L'écart attendu est faible, mais il n'est pas
mesuré.

## Échantillon pré-match

Les cotes sont déjà archivées par `oracle:sync-odds` et
`oracle:sync-football-data-uk-fixtures`. La commande `oracle:odds-sample`
compte les prédictions qui respectent la règle de sélection unique et suit la
cible de 500.

```bash
docker compose exec -T web php artisan oracle:odds-sample
```

État au 12 décembre 2026 : **304 / 500**, il reste 196. Les cotes pré-match ne
commencent qu'en novembre 2026 (161 ce mois-là, 143 en décembre). La tâche est
planifiée chaque jour à 23:30 et écrit `storage/app/backtest/odds-sample.json`.

## Reproduire

```bash
docker compose exec web php artisan oracle:export-xg-dataset \
  --market-odds=prematch \
  --output=storage/app/backtest/tuning-dataset.json --limit=6000
docker compose cp storage/app/backtest/tuning-dataset.json ai-service:/app/data/tuning-dataset.json
docker compose cp ai-service/scripts/tune_blend_weights.py ai-service:/app/scripts/
MSYS2_ARG_CONV_EXCL='*' docker compose exec -T ai-service \
  python -m scripts.tune_blend_weights \
  --dataset /app/data/tuning-dataset.json --mode blend \
  --output-json /app/data/blend-tuning.json --output-md /app/data/blend-tuning.md

# Courbe du poids de marché (même découpe, aucun poids activé)
MSYS2_ARG_CONV_EXCL='*' docker compose exec -T ai-service \
  python -m scripts.tune_blend_weights \
  --dataset /app/data/tuning-dataset.json --mode blend --market-curve \
  --output-json /app/data/blend-curve.json --output-md /app/data/blend-curve.md
```

Rapports détaillés : [blend-weight-tuning.md](backtests/blend-weight-tuning.md),
[prematch-weight-comparison.md](backtests/prematch-weight-comparison.md),
[blend-prematch-selection.md](backtests/blend-prematch-selection.md),
[blend-prematch-selected-weights.md](backtests/blend-prematch-selected-weights.md),
[prematch-market-curve.md](backtests/prematch-market-curve.md),
[dc-hyperparameter-tuning.md](backtests/dc-hyperparameter-tuning.md).
