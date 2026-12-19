# PRONO-IA — Performance de l'entraînement

## 1. Symptôme initial

Sur la base complète (534 rencontres, 114 équipes), `oracle:train-model` échouait :

```
Dixon-Coles optimization failed: STOP: TOTAL NO. OF F/G EVALUATIONS EXCEEDS LIMIT
```

et, lorsqu'il n'échouait pas, dépassait dix minutes. Seul `--limit=30` aboutissait.

## 2. Diagnostic

Le goulot n'était ni le réseau, ni la base, ni le budget d'itérations. Trois causes cumulées :

1. **Vraisemblance en boucle Python.** `nll()` parcourait les 534 rencontres une par une, avec des accès dictionnaire et des appels `np.exp` scalaires.
2. **Gradient par différences finies.** `minimize` était appelé sans `jac` : L-BFGS-B approxime le gradient en `2 × paramètres + 1` évaluations. Sur ~400 paramètres, cela représente environ 800 évaluations de la vraisemblance **par itération**.
3. **Budget d'évaluations sous-dimensionné**, conséquence directe du point 2 : le budget était consommé avant toute convergence.

Le nombre de paramètres croît en `2 × (équipes − 1) + 3` : passer de 30 à 534 rencontres multiplie les paramètres, donc le coût du gradient, bien plus vite que le coût d'une évaluation.

## 3. Corrections apportées

- **Vraisemblance vectorisée** : indices d'équipes, buts, poids temporels et masque terrain neutre précalculés une fois ; la correction `tau` n'est évaluée que sur les quatre cases concernées (0-0, 0-1, 1-0, 1-1).
- **Gradient analytique exact**, avec la contrainte d'identifiabilité `Σatt = Σdef = 0` reportée sur les coefficients libres, et la dérivée de `tau` prise par rapport à `log λ` (et non à `λ`).
- **Budget exprimé en itérations** (`maxiter = 3000`) plutôt qu'en évaluations, puisque chaque itération ne coûte plus qu'une évaluation et un gradient.

Vérification du gradient : erreur relative maximale de **6,5 × 10⁻⁹** face aux différences finies (`ai-service/tests/test_poisson_gradient.py`).

## 4. Mesures

| Scénario | Avant | Après |
|---|---|---|
| 534 rencontres / 200 équipes (banc d'essai) | échec « budget dépassé » | **0,56 s**, convergence |
| 534 rencontres réelles / 114 équipes | échec ou > 10 min | **5 s**, code 0 |
| 2 751 rencontres réelles / 186 équipes | non exécutable | **20 s**, code 0 |

Commande réelle exécutée :

```bash
php artisan oracle:train-model --limit=5000
# Matchs avec xG mesuré : 880 / 2751.
# Dixon-Coles : entraînement réussi (186 équipes modélisées sur 186 observées).
# Elo : entraînement réussi (186 équipes).
# Spécialistes de marchés : entraînement réussi (2751 matchs).
# Hash d'entraînement : 4efcc2de1ac7ccdf645218096922110c86ff202181f447434961269ee17ae324
```

Le temps inclut la sérialisation de 2 751 rencontres vers le service Python, le contrôle chronologique de sureté (`probe`), la reconstruction Elo/forme, le profil par période et l'historique xG.

## 5. Approche par compétition

Les performances par compétition ont été mesurées (`docs/backtests/specialists-report.md`), sur un protocole walk-forward strict :

| Compétition | N | Brier 1N2 | Log Loss |
|---|---|---|---|
| PD | 499 | 0,5947 | 0,9977 |
| BL1 | 387 | 0,5998 | 1,0129 |
| SA | 490 | 0,6026 | 1,0116 |
| FL1 | 396 | 0,6121 | 1,0230 |
| PL | 480 | 0,6426 | 1,0762 |

**Décision : pas de modèle séparé par compétition.** Les écarts (0,595 à 0,643 de Brier) restent dans la variabilité d'échantillons de 387 à 499 rencontres ; découper l'historique multiplierait les paramètres par cinq pour un gain non démontré, et ferait perdre les rencontres inter-championnats (Champions League) qui n'appartiennent à aucune des cinq. Un modèle global avec amortissement vers la moyenne reste préférable tant qu'un test apparié ne montre pas de gain significatif.

Une hiérarchie partielle (pente par compétition sur un modèle commun) serait l'étape suivante, à condition de disposer d'au moins deux saisons complètes par championnat.

## 6. Garde-fous conservés

- `XG_ADJUSTMENT_WEIGHT` reste désactivé : aucun gain statistiquement démontré n'a été observé (p = 0,565 sur le test de Diebold-Mariano précédent).
- Un ajustement échoué ne remplace jamais un modèle valide : les paramètres ne sont commités qu'après validation complète.
- Avant un réentraînement non forcé, `/v1/train` utilise désormais trois fenêtres chronologiques expansives, en gardant ensemble les rencontres d'une même date. Il faut au moins 30 dates distinctes et 10 rencontres d'entraînement initiales ; sinon un candidat existant est refusé pour évaluation insuffisante.
- Le rapport `validation_report` donne les métriques par pli et agrégées pour 1N2 (log-loss, Brier, RPS, ECE), plus/moins 2,5, BTTS et score exact. Il compare le pipeline Dixon-Coles + spécialistes + Elo + forme récente aux probabilités Dixon-Coles seules et à des fréquences lissées calculées exclusivement sur le pli d'entraînement.
- Le modèle incumbent est évalué en le réentraînant sur son historique daté, strictement antérieur au cutoff de chaque pli. Les artefacts plus anciens sans date de référence ne permettent pas cette comparaison ; le rapport le marque indisponible plutôt que de noter un champion qui aurait déjà vu les résultats du holdout. La première date de référence est persistée au prochain entraînement accepté.
- Le payload d'entraînement ne contient pas les cotes historiques : la comparaison aux cotes de clôture est donc explicitement indisponible. Si `XG_ADJUSTMENT_WEIGHT` est supérieur à zéro, la promotion automatique est bloquée car cette version du validateur ne rejoue pas l'ajustement xG. `--force` conserve son rôle de contournement explicite.
- Quand l'échantillon de validation change (compétitions ou historique ajoutés), le log loss global n'est plus comparé à l'ancien chiffre mesuré sur un autre échantillon : le candidat est comparé au champion réentraîné sur les mêmes plis, et tout recul est rejeté (`candidate_worse_than_champion`), même dans l'erreur-type appariée. L'erreur-type reste calculée et rapportée à titre indicatif. Le même critère strict s'applique à l'écart ELC entre modèle avec et sans offset de compétition. Le verrou strict « log loss candidat ≤ log loss servi » reste actif quand l'échantillon est identique.

## 7. Comparaison 5 000 vs 8 609 matchs et décision de restauration

Deux entraînements ont été comparés sur la même journée, avec le même protocole walk-forward :

| Limite | Matchs | Équipes | Log loss candidat | Référence Laplace | `data_hash` | Décision |
|---|---|---|---|---|---|---|
| `--limit=5000` | 5 000 | 317 | **1,0166** | 1,0696 | `2a482513f78c0755a81e80301814cb7cf3cdda4327b7386fdd1e9ea49fcc945d` | modèle restauré |
| `--limit=9000` | 8 609 | 343 | 1,0314 | 1,0718 | `51ef070f74f5a2d59ac982f6760bcd208d9133814f17eb0d2ab809a213ddbf80` | écarté |

**Décision : restaurer le modèle à 5 000 matchs.** Le modèle à 8 609 matchs avait remplacé le modèle 5 000 alors que son log loss est plus mauvais (+0,0148). Ajouter de l'historique plus ancien a dégradé la prévision sur les plis récents ; le volume seul ne suffit donc pas à choisir la limite.

Deux réserves restent associées à ce chiffre :

- Les deux runs n'ont pas les mêmes plis (ils dépendent de leur propre jeu de données) et la référence Laplace diffère : ce n'est pas une comparaison appariée. Un harnais à folds figés est nécessaire pour trancher la limite de données.
- La restauration a été appliquée par `oracle:train-model --limit=5000`, puis un garde-fou a été ajouté : `/v1/train` refuse désormais un candidat dont le log loss est pire que celui du modèle servi (`candidate_worse_than_served_model`) et conserve l'état du modèle en service. Ce log loss de référence est stocké avec le modèle (`served_model_log_loss`, `served_model_log_loss_std`). La comparaison applique une tolérance de bruit : les deux mesures viennent de plis différents, donc le rejet exige un écart supérieur à `sqrt(σ²_candidat/n_candidat + σ²_servi/n_servi)`. Sans dispersion connue (ancien état persisté), la tolérance plancher est 0,005. Un entraînement forcé n'est pas mesuré : il efface cette référence, sinon les candidats suivants seraient comparés au modèle qui vient d'être remplacé.

Après la restauration, un nouvel entraînement 5 000 le 2026-12-08 a produit le modèle servi (`data_hash` `d330aeee9fd338aed3d5d4cde04182b13a61982086edcbfa87adb58ca9cb65f1`, log loss 1,0174, 2 704 matchs de holdout). Le candidat à 8 616 matchs du même jour (1,0318) a été refusé par ce garde-fou et le modèle servi n'a pas changé.
