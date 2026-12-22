# Features de classement (walk-forward)

Généré le 2026-12-21T23:35:53.080063+00:00 par `ai-service/scripts/backtest_standings_features.py`.

## Protocole

- Matchs du jeu de données : **6000** (2025-08-16 → 2026-12-11).
- Prédictions walk-forward notées : **5700**, dont 297 avec une cote 1N2.
- Prédictions avec features de classement : **5139**.
- Entraînement initial : 300 matchs ; réentraînement tous les 100 matchs.
- Validation : 0 prédictions ; test : 3630 prédictions.
- Saisons évaluées : 2025-2026.
- Poids figés sur la validation de la première mesure : {'rank_only': 0.1, 'all_features': 0.2}.
- Features : position, points par match, différence de buts par match, écart de points, table domicile/extérieur ; minimum 3 matchs par équipe.
- Forme de la variante : p'_home ∝ p_home·exp(w·edge), p'_away ∝ p_away·exp(-w·edge), nul inchangé puis renormalisation.
- Règle de décision : retenu si log loss baisse au test et p(Diebold-Mariano) < 0,05.

## Moyennes des composantes de l'arête (matchs prédits)

| Composante | Moyenne |
| --- | --- |
| strength_edge | 0.0279 |
| rank_edge | -0.0111 |
| ppg_edge | -0.0145 |
| gd_edge | -0.0213 |
| points_gap_edge | -0.0074 |
| venue_edge | 0.194 |

## Variante `rank_only`

Poids choisi sur la validation : **0.1**. Couverture au test : 0.9824.

| Modèle | N | Log loss référence | Log loss variante | Δ | p Diebold-Mariano |
| --- | --- | --- | --- | --- | --- |
| Référence | 3630 | 1.032187 | 1.032187 | 0.0 | 1.0 |
| rank_only | 3630 | 1.032187 | 1.032159 | -2.8e-05 | 0.96079 |

Contrôle sans déplacement : Δ 0.0, p = 1.0.

**Décision : non retenue.**

## Variante `all_features`

Poids choisi sur la validation : **0.2**. Couverture au test : 0.9824.

| Modèle | N | Log loss référence | Log loss variante | Δ | p Diebold-Mariano |
| --- | --- | --- | --- | --- | --- |
| Référence | 3630 | 1.032187 | 1.032187 | 0.0 | 1.0 |
| all_features | 3630 | 1.032187 | 1.031936 | -0.000251 | 0.81444 |

Contrôle sans déplacement : Δ 0.0, p = 1.0.

**Décision : non retenue.**

## Toutes les features contre le prior de position seul

| Modèle | Log loss | Δ (toutes − position) | p Diebold-Mariano |
| --- | --- | --- | --- |
| Position seule | 1.032159 | — | — |
| Toutes les features | 1.031936 | -0.000223 | 0.70238 |

Toutes les features mieux de façon significative : **False**.

## Lecture (22/12/2026)

- Seconde fenêtre : saison 2025-2026 seule (3 630 prédictions, couverture des
  features 98,2 %). Les poids sont figés sur ceux de la première mesure :
  0,1 pour la position seule, 0,2 pour toutes les features. Aucun réglage sur
  ce test.
- Le gain de −0,0052 ne se reproduit pas : toutes les features donnent
  −0,00025 (p = 0,81), la position seule −0,00003 (p = 0,96). Écarts
  négligeables, tests non significatifs.
- Toutes les features contre le prior de position seul : −0,00022, p = 0,70.
  Pas de supériorité significative sur cette fenêtre, alors que la première
  fenêtre donnait −0,0026 avec p = 0,036.
- Explication possible : la fenêtre de test de la première mesure contient les
  seules lignes avec cote de marché (297 lignes, fin 2026) ; la saison
  2025-2026 n'en a aucune. L'effet observé pourrait venir de cette période
  récente, pas d'un signal stable du classement.
- Conclusion : le gain de −0,0052 n'est pas confirmé. Les features restent
  branchées à 0,2 (effet neutre à légèrement favorable sur les deux fenêtres),
  mais on ne peut pas les présenter comme un gain établi.
