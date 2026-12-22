# penaltyblog challenger : backtest walk-forward

Version : 1.14.0 (licence MIT).
Jeu : seanelvidge/England-football-results (CC BY 4.0), 29131 matchs
(2012-08-17 → 2026-12-20).

## Protocole

- Validation à partir du 2023-08-01 ; test tenu à
  part à partir du 2025-08-01.
- Modèles ajustés sur les 5000 derniers matchs,
  avec décroissance temporelle xi = 0.0019.
- Réajustement tous les 800 matchs,
  uniquement à une frontière de journée. Aucune rencontre du même jour ne
  contribue à la prédiction de cette journée.
- Le meilleur modèle penaltyblog sur la validation est gelé avant le test :
  **bivariate_poisson**.
- Les challengers utilisent les mêmes poids de mélange structural/Elo/forme
  que PRONO-IA ; aucun des deux moteurs ne reçoit de cote historique.
- La sortie 1N2 penaltyblog remplace le composant local structural + spécialistes :
  ce test évalue un candidat complet, pas l’effet isolé de la famille de buts.
- Les données n’ont pas de cotes historiques. Ce test compare les probabilités
  structurelles au moteur PRONO-IA sans marché ; il ne valide pas directement
  le mélange final avec les cotes.

## Validation

| Challenger | N commun | Log loss |
| --- | ---: | ---: |
| bivariate_poisson | 4014 | 1.026367 |
| negative_binomial | 4014 | 1.02782 |

Référence PRONO-IA sur l’échantillon commun : **1.026862**
(4014 matchs). Modèle sélectionné :
**1.026367**.

## Test indépendant

- Référence PRONO-IA (tous les matchs) : **1.054034**
  (N = 2928).
- Comparaison appariée sur les matchs couverts par le challenger :
  PRONO-IA **1.05223** vs
  bivariate_poisson **1.052241**
  (N = 2874, couverture = 98.2%).
- Δ log loss challenger − référence : **1.1e-05**.
- Test de Diebold-Mariano : p = 0.98369,
  significatif à 5 % : False.

| Saison | N | Référence | Challenger | Δ |
| --- | ---: | ---: | ---: | ---: |
| 2025-2026 | 2001 | 1.046382 | 1.046486 | 0.000104 |
| 2026-2027 | 873 | 1.065632 | 1.06543 | -0.000202 |

## Décision

**Non retenu : conserver le moteur actuel.**

Règle préalable : baisse significative sur le test indépendant, couverture
d’au moins 95 % et aucune régression par saison. Les matchs non couverts sont
signalés et exclus de la comparaison appariée ; le résultat n’est pas présenté
comme une victoire du challenger sur ces matchs.
