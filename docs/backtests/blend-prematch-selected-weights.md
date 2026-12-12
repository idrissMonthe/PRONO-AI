# Réglage mesuré du mélange 1N2 et de Dixon-Coles

Généré le 2026-12-12T19:22:51.207214+00:00 par `ai-service/scripts/tune_blend_weights.py`.

Aucun poids n'est activé par ce rapport. Il mesure des choix sur une
fenêtre de validation chronologique, puis les note une fois sur le test.

## Comparaison à poids fixes

- Matchs : 6000 (2025-08-16 → 2026-12-11).
- Prédictions avec cote 1N2 : 297.
- Type de cote : prematch.
- Poids testés : {'structural': 1.0, 'elo': 0.0, 'form': 0.0, 'specialist': 0.6, 'market': 0.9}.

| Modèle | Log loss | Échantillon |
| --- | --- | --- |
| Production (25 %, 60 % si historique mince) | 0.993527 | 297 |
| Poids fixes | 0.973728 | 297 |

Δ log loss : **-0.019799**.
Diebold-Mariano : statistique 2.6856, p = 0.00724.

Aucune sélection n'est faite sur ces matchs : les poids viennent d'une autre
mesure. L'échantillon reste petit, donc le test est peu puissant.
