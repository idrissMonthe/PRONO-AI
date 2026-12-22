# Historique anglais ancien (walk-forward)

Généré le 2026-12-21T23:30:03.323558+00:00 par `ai-service/scripts/backtest_english_history.py`.

Source : seanelvidge/England-football-results (CC BY 4.0), 15 saisons anglaises
(2012-2013 → 2026-2027, 29131 matchs, 4 divisions).

## Protocole

- Évaluation : saisons 2025-2026, 2026-2027.
- Référence : les 5000 derniers matchs avant la prédiction.
- Variante : tout l'historique disponible (15 saisons).
- Réentraînement tous les 200 matchs évalués (15 réentraînements).
- Prédictions évaluées : 2928 (ignorées : 0).
- Cotes : aucune (le fichier source n'a pas de cotes).
- Règle de décision : retenu si log loss baisse au test et p(Diebold-Mariano) < 0,05.

## Test

| Modèle | N | Log loss | Δ vs référence |
| --- | --- | --- | --- |
| Référence (historique récent) | 2928 | 1.051666 | — |
| Variante (15 saisons) | 2928 | 1.051288 | -0.000378 |

Test de Diebold-Mariano : statistique 0.4224, p = 0.67276, significatif à 5 % : False.

## Par division

| Division | N | Référence | Variante | Δ |
| --- | --- | --- | --- | --- |
| EL1 | 783 | 1.047431 | 1.049376 | 0.001944 |
| EL2 | 790 | 1.055619 | 1.051929 | -0.00369 |
| ELC | 816 | 1.062403 | 1.062733 | 0.000331 |
| PL | 539 | 1.035768 | 1.035799 | 3.2e-05 |

## Par saison

| Saison | N | Référence | Variante | Δ |
| --- | --- | --- | --- | --- |
| 2025-2026 | 2036 | 1.046476 | 1.046359 | -0.000117 |
| 2026-2027 | 892 | 1.063511 | 1.062538 | -0.000972 |

## Décision

**Variante non retenue.**

Rappel : ce test porte sur les matchs anglais seuls, sans cotes de marché. Le
modèle servi mélange 25 % de marché quand une cote existe, ce qui réduit
mécaniquement l'effet d'un changement de modèle.

## Lecture

- La variante n'est **pas retenue** : Δ log loss −0,0004 seulement, p = 0,67 au
  test de Diebold-Mariano, très loin du seuil de 0,05.
- Le détail par division est du bruit, avec des signes opposés : League Two
  gagne −0,0037, League One perd +0,0019, Championship +0,0003, Premier League
  +0,00003.
- Explication : Dixon-Coles applique une décroissance de `xi = 0,0019` par jour
  (demi-vie d'un an). Les matchs de plus de 2 à 3 ans pèsent donc très peu.
  La référence de 5 000 matchs couvre déjà environ 2,5 saisons anglaises.
  Ajouter 2012-2024 ne change presque rien.
- Conséquence : l'historique anglais ancien n'est ni importé en base ni branché
  dans le moteur. Le CSV source, le jeu de données et les scripts restent dans
  `ai-service/data/` (ignoré par git) et `ai-service/scripts/` comme outil de
  mesure.
