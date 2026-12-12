# Réglage mesuré du mélange 1N2 et de Dixon-Coles

Généré le 2026-12-12T19:22:45.861405+00:00 par `ai-service/scripts/tune_blend_weights.py`.

Aucun poids n'est activé par ce rapport. Il mesure des choix sur une
fenêtre de validation chronologique, puis les note une fois sur le test.

## Protocole

- Matchs : 6000 (2025-08-16 → 2026-12-11).
- Matchs avec cote 1N2 complète : 297.
- Entraînement initial : 1500 ; validation : 4300 ; test : 200.
- Réentraînement tous les 100 matchs, uniquement sur le passé.

## Poids retenus sur la validation

| Poids | Valeur |
| --- | --- |
| structural | 1.0 |
| elo | 0.0 |
| form | 0.0 |
| specialist | 0.6 |
| market | 0.9 |

Log loss de validation : **0.923334** sur 139 matchs.

## Fenêtre de test

| Modèle | Log loss | Échantillon |
| --- | --- | --- |
| Constantes de production (25 %, 60 % si historique mince) | 1.025821 | 158 |
| Poids choisis | 1.018063 | 158 |

Δ log loss (choisi − production) : **-0.007758**.

Diebold-Mariano : statistique 0.8255, p = 0.40908.

## Limites

- Seuls les matchs avec une cote 1N2 complète sont notés : sans cote, le poids de marché ne peut pas être comparé.
- Le test reste unique et chronologique ; un gain non significatif doit rester inactif.
- Le mélange est noté avant la reprojection sur les buts attendus : l'écart attendu est faible, mais non mesuré ici.
