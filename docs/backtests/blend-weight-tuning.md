# Réglage mesuré du mélange 1N2 et de Dixon-Coles

Généré le 2026-12-11T06:22:11.723120+00:00 par `ai-service/scripts/tune_blend_weights.py`.

Aucun poids n'est activé par ce rapport. Il mesure des choix sur une
fenêtre de validation chronologique, puis les note une fois sur le test.

## Protocole

- Matchs : 6000 (2025-08-09 → 2026-12-09).
- Matchs avec cote 1N2 complète : 4803.
- Entraînement initial : 300 ; validation : 2850 ; test : 2850.
- Réentraînement tous les 100 matchs, uniquement sur le passé.

## Poids retenus sur la validation

| Poids | Valeur |
| --- | --- |
| structural | 0.6 |
| elo | 0.4 |
| form | 0.0 |
| specialist | 0.0 |
| market | 0.9 |

Log loss de validation : **1.004374** sur 2190 matchs.

## Fenêtre de test

| Modèle | Log loss | Échantillon |
| --- | --- | --- |
| Constantes de production (25 %, 60 % si historique mince) | 0.994639 | 2411 |
| Poids choisis | 0.981823 | 2411 |

Δ log loss (choisi − production) : **-0.012816**.

Diebold-Mariano : statistique 4.7266, p < 0.0001.

## Poids par compétition (mesure, non activés)

| Compétition | Poids choisis | Δ log loss | Test p | Échantillon test |
| --- | --- | --- | --- | --- |
| BL1 | DC 1.0 / Elo 0.0 / forme 0.0 / spé. 0.0 / marché 0.9 | -0.003764 | 0.69076 | 175 |
| BL2 | DC 0.8 / Elo 0.2 / forme 0.0 / spé. 0.6 / marché 0.9 | -0.010961 | 0.27227 | 184 |
| ELC | DC 0.2 / Elo 0.8 / forme 0.0 / spé. 0.0 / marché 0.8 | -0.012202 | 0.04045 | 313 |
| FL1 | DC 0.5 / Elo 0.5 / forme 0.0 / spé. 0.0 / marché 0.9 | -0.009472 | 0.26768 | 186 |
| PD | DC 1.0 / Elo 0.0 / forme 0.0 / spé. 0.0 / marché 0.9 | -0.022001 | 0.00445 | 246 |
| PD2 | DC 0.0 / Elo 1.0 / forme 0.0 / spé. 0.0 / marché 0.9 | -0.015575 | 0.03293 | 310 |
| PL | DC 0.0 / Elo 0.0 / forme 1.0 / spé. 0.0 / marché 0.8 | -0.000832 | 0.92862 | 216 |
| SA | DC 1.0 / Elo 0.0 / forme 0.0 / spé. 0.6 / marché 0.9 | -0.013036 | 0.08592 | 225 |

## Limites

- Seuls les matchs avec une cote 1N2 complète sont notés : sans cote, le poids de marché ne peut pas être comparé.
- Le test reste unique et chronologique ; un gain non significatif doit rester inactif.
- Le mélange est noté avant la reprojection sur les buts attendus : l'écart attendu est faible, mais non mesuré ici.
