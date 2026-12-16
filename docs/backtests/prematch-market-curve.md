# Courbe du poids de marché sur les cotes pré-match

Rapport produit le 2026-12-12 par `ai-service/scripts/tune_blend_weights.py` avec
l'option `--market-curve`. Aucun poids n'est activé.

```bash
MSYS2_ARG_CONV_EXCL='*' docker compose exec -T ai-service \
  python -m scripts.tune_blend_weights \
  --dataset /app/data/prematch-tuning-dataset.json --mode blend --market-curve \
  --step 0.1 --specialist-weights "0,0.15,0.30,0.45,0.60" \
  --market-weights "0.4,0.5,0.6,0.7,0.8,0.85,0.9,0.925,0.95,0.975,1.0" \
  --min-train 1500 --validation-share 0.9556 \
  --output-json /app/data/blend-prematch-curve.json \
  --output-md /app/data/blend-prematch-curve.md
```

## Protocole

- Jeu de données : `prematch-tuning-dataset.json` (6 000 matchs, 297 avec une cote 1N2 pré-match).
- Entraînement initial : 1 500 matchs ; réentraînement tous les 100 matchs, uniquement sur le passé.
- Validation : prédictions cotées avant l'indice 5 800 (139 lignes).
- Test : prédictions cotées après l'indice 5 800 (158 lignes).
- Grille de mélange : pas de 0,1 ; spécialistes 0 / 0,15 / 0,30 / 0,45 / 0,60.
- Pour chaque poids de marché, le meilleur mélange est choisi sur la validation, puis noté une fois sur le test.

Référence de production : log loss 1,0258 sur les 158 prédictions de test.

## Résultats

| Poids marché | Validation | Test | Δ test vs production | Diebold-Mariano p |
| --- | --- | --- | --- | --- |
| 0,40 | 0,9463 | 1,0254 | −0,0004 | 0,94 |
| 0,50 | 0,9409 | 1,0234 | −0,0025 | 0,68 |
| 0,60 | 0,9358 | 1,0216 | −0,0042 | 0,52 |
| 0,70 | 0,9313 | 1,0202 | −0,0057 | 0,45 |
| 0,80 | 0,9271 | 1,0190 | −0,0069 | 0,41 |
| 0,85 | 0,9252 | 1,0185 | −0,0074 | 0,41 |
| 0,90 | 0,9233 | 1,0181 | −0,0078 | 0,41 |
| 0,925 | 0,9225 | 1,0179 | −0,0079 | 0,41 |
| 0,95 | 0,9216 | 1,0178 | −0,0080 | 0,42 |
| 0,975 | 0,9208 | 1,0177 | −0,0081 | 0,43 |
| 1,00 | 0,9200 | 1,0176 | −0,0082 | 0,44 |

La log loss baisse encore après 0,9, sur la validation comme sur le test.
L'optimum est donc le marché seul, sans maximum intérieur.

## Gain avec le marché seul

| Prédictions | Log loss | Échantillon |
| --- | --- | --- |
| Production (25 %, 60 % si historique mince) | 0,9935 | 297 |
| Marché seul (poids 1,00) | 0,9719 | 297 |

Δ −0,0216, Diebold-Mariano p = 0,0097. Le gain est significatif sur l'ensemble
des cotes pré-match, un peu plus fort qu'avec 0,90 de marché (0,9737, p = 0,0072),
mais il n'est pas significatif sur la fenêtre de test de 158 matchs.

## Lecture et décision

À 1,00 de marché, la prédiction publiée est la cote : le mélange ne contribue
plus. Le gain mesure l'écart entre le marché et le modèle, pas un apport du
modèle. Le plafond de 0,90 n'était donc pas un maximum, seulement la borne de
la grille précédente.

Décision : le mélange servi reste inchangé et le marché seul est abandonné.
Le gain n'est pas significatif sur la fenêtre de test (p = 0,44), et il porte
sur une copie de la cote. Le service garde son plafond actuel (25 % de marché,
60 % si historique mince). Voir `docs/blend-weight-tuning.md`, section
« Décision ».
