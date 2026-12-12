# Réglage mesuré du mélange 1N2 et de Dixon-Coles

Généré le 2026-12-11T06:21:11.124042+00:00 par `ai-service/scripts/tune_blend_weights.py`.

Aucun poids n'est activé par ce rapport. Il mesure des choix sur une
fenêtre de validation chronologique, puis les note une fois sur le test.

## Protocole

- Matchs : 6000 (2025-08-09 → 2026-12-09).
- Validation : 60 % de l'historique de chaque ligue ; test : les 20 % suivants.
- Réentraînement tous les 100 matchs.

## Résultats par compétition

| Compétition | Réglage choisi | Log loss test | Production | Δ | Test p |
| --- | --- | --- | --- | --- | --- |
| BL2 | xi=0.001, L2=0.05 | 1.005624 | 1.007116 | -0.0015 | 0.6418 |
| ELC | xi=0.0035, L2=0.05 | 1.049086 | 1.054456 | -0.0054 | 0.08743 |
| PD | xi=0.001, L2=0.01 | 0.913337 | 0.909771 | +0.0036 | — |
| PD2 | xi=0.001, L2=0.05 | 0.987547 | 0.983891 | +0.0037 | 0.10684 |
| PL | xi=0.0035, L2=0.05 | 1.124464 | 1.103408 | +0.0211 | — |
| SA | xi=0.001, L2=0.01 | 1.20887 | 1.208824 | +0.0000 | — |

## Limites

- `rho` est estimé par le modèle ; il n'est pas réglé ici.
- Les réglages par ligue ne sont pas appliqués au modèle servi : ce rapport les mesure seulement.
- Un gain non significatif doit rester inactif.
