# Réglage mesuré du mélange 1N2 et de Dixon-Coles

Généré le 2026-12-22T18:06:48.761930+00:00 par `ai-service/scripts/tune_blend_weights.py`.

Aucun poids n'est activé par ce rapport. Il mesure des choix sur une
fenêtre de validation chronologique, puis les note une fois sur le test.

## Protocole

- Matchs : 6000 (2026-01-01 → 2026-12-21).
- Matchs avec cote 1N2 complète : 575.
- Cotes disponibles : 2026-10-28 → 2026-12-21 ; matchs avec cote et xG : 0.
- Type de cote : prematch ; dernière série complète pré-match strictement avant le coup d'envoi.
- Entraînement initial : 300 ; validation : 5119 ; test : 574.
- Validation : 2026-01-18 → 2026-12-01 ; test : 2026-12-02 → 2026-12-21.
- Réentraînement tous les 100 matchs, uniquement sur le passé.
- Chaque journée est prédite avant que ses résultats ne mettent à jour le modèle, Elo ou la forme ; la frontière validation/test respecte aussi les journées.
- Calibration 1N2 active dans le service Docker au moment du test : inactive.

## Poids retenus sur la validation

| Poids | Valeur |
| --- | --- |
| structural | 0.0 |
| elo | 0.0 |
| form | 1.0 |
| specialist | 0.0 |
| market | 1.0 |

Log loss de validation : **0.936161** sur 165 matchs.

## Fenêtre de test

| Modèle | Log loss | Échantillon |
| --- | --- | --- |
| Production (PD 100 %, sinon 25 %, 60 % si historique mince) | 0.985687 | 410 |
| Poids choisis | 0.976082 | 410 |

Δ log loss (choisi − production) : **-0.009605**.

Diebold-Mariano : statistique 1.463, p = 0.14347.

## Courbe du poids de marché

Même découpe : pour chaque poids de la grille, le meilleur mélange est
choisi sur la validation, puis noté une fois sur le test.

| Poids marché | Log loss validation | Log loss test | Δ test vs production | Test p |
| --- | --- | --- | --- | --- |
| 0.0 | 0.964768 | 1.004837 | +0.01915 | 0.0055 |
| 0.15 | 0.957883 | 0.997135 | +0.011448 | 0.03099 |
| 0.25 | 0.953849 | 0.99282 | +0.007133 | 0.11308 |
| 0.4 | 0.948581 | 0.987381 | +0.001694 | 0.65913 |
| 0.6 | 0.942937 | 0.981839 | -0.003848 | 0.33549 |
| 0.75 | 0.939699 | 0.978862 | -0.006825 | 0.14414 |
| 0.9 | 0.937298 | 0.976865 | -0.008822 | 0.12269 |
| 1.0 | 0.936161 | 0.976082 | -0.009605 | 0.14347 |

## Décision

Le marché seul donne la meilleure log loss ponctuelle du holdout, mais le gain
sur la production n'est pas statistiquement significatif (Δ = -0.009605,
p = 0.14347). Les poids restent donc inchangés. La courbe suggère de tester
des poids marché plus élevés, sans encore justifier leur activation.

## Reproduction

L'export complet est dans `storage/app/backtest/prematch-dataset-2026-12-22.json`.
Le benchmark prend ses 6 000 matchs les plus récents, copiés dans
`ai-service/data/prematch-dataset-recent6000-2026-12-22.json`.
La reproduction utilise le même export horodaté :

```bash
docker compose exec -T ai-service python -m scripts.tune_blend_weights \
  --dataset /app/data/prematch-dataset-recent6000-2026-12-22.json \
  --mode blend --min-train 300 --refit-every 100 --validation-share 0.9 \
  --market-weights 0,0.15,0.25,0.4,0.6,0.75,0.9,1 --market-curve \
  --output-json /app/data/prematch-full-pipeline-2026-12-22.json \
  --output-md /app/data/prematch-full-pipeline-2026-12-22.md
```

## Limites

- Seuls les matchs avec une cote 1N2 complète sont notés : sans cote, le poids de marché ne peut pas être comparé.
- Le test reste unique et chronologique ; un gain non significatif doit rester inactif.
- Le holdout ne couvre que le 2–21 décembre 2026 ; il faudra répéter le test sur une période future plus longue.
- La calibration Platt optionnelle de l'API n'est pas appliquée ici.
- Le mélange est noté avant la reprojection sur les buts attendus : l'écart attendu est faible, mais non mesuré ici.
