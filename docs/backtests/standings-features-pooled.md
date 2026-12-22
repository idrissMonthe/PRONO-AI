# Features de classement (walk-forward)

Généré le 2026-12-22T00:31:01.415814+00:00 par `ai-service/scripts/backtest_standings_features.py`.

## Protocole

- Matchs du jeu de données : **6000** (2025-08-16 → 2026-12-11).
- Prédictions walk-forward notées : **5700**, dont 297 avec une cote 1N2.
- Prédictions avec features de classement : **5139**.
- Entraînement initial : 300 matchs ; réentraînement tous les 100 matchs.
- Validation : 0 prédictions ; test : 4767 prédictions.
- Saisons évaluées : 2025-2026, derniers 20 %.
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

Poids choisi sur la validation : **0.1**. Couverture au test : 0.9752.

| Modèle | N | Log loss référence | Log loss variante | Δ | p Diebold-Mariano |
| --- | --- | --- | --- | --- | --- |
| Référence | 4767 | 1.022532 | 1.022532 | 0.0 | 1.0 |
| rank_only | 4767 | 1.022532 | 1.021889 | -0.000643 | 0.18559 |

Contrôle sans déplacement : Δ 0.0, p = 1.0.

**Décision : non retenue.**

## Variante `all_features`

Poids choisi sur la validation : **0.2**. Couverture au test : 0.9752.

| Modèle | N | Log loss référence | Log loss variante | Δ | p Diebold-Mariano |
| --- | --- | --- | --- | --- | --- |
| Référence | 4767 | 1.022532 | 1.022532 | 0.0 | 1.0 |
| all_features | 4767 | 1.022532 | 1.021118 | -0.001414 | 0.13721 |

Contrôle sans déplacement : Δ 0.0, p = 1.0.

**Décision : non retenue.**

## Toutes les features contre le prior de position seul

| Modèle | Log loss | Δ (toutes − position) | p Diebold-Mariano |
| --- | --- | --- | --- |
| Position seule | 1.021889 | — | — |
| Toutes les features | 1.021118 | -0.000771 | 0.14769 |

Toutes les features mieux de façon significative : **False**.

## Détail par fenêtre regroupée

| Fenêtre | N | Référence | Position seule (Δ, p) | Toutes les features (Δ, p) |
| --- | --- | --- | --- | --- |
| last20 | 1140 | 0.991247 | -0.002627 (p = 0.00649) | -0.00519 (p = 0.01145) |
| season_2025_2026 | 3627 | 1.032365 | -1.9e-05 (p = 0.97234) | -0.000228 (p = 0.83138) |

## Lecture (22/12/2026)

- Fenêtres regroupées : saison 2025-2026 et derniers 20 % des prédictions
  (fin 2026). Total 4 767 prédictions disjointes (3 lignes appartiennent aux
  deux fenêtres), poids figés à 0,1 et 0,2. Couverture des features : 97,5 %.
- Résultat global : toutes les features −0,0014 de log loss (p = 0,14),
  position seule −0,0006 (p = 0,19), toutes contre position seule −0,0008
  (p = 0,15). Aucun test n'est significatif.
- Le détail par fenêtre montre d'où vient l'écart : les derniers 20 %
  portent presque tout le gain (−0,0052), la saison 2025-2026 est plate
  (−0,0002). Le gain initial était donc concentré sur une petite fenêtre.
- Conclusion : **le gain n'est pas confirmé**. C'est au mieux un effet très
  faible, non distinguable du bruit sur 4 767 prédictions. Recommandation :
  désactiver l'arête par défaut (`STANDINGS_FEATURE_WEIGHT=0`) tant qu'une
  fenêtre future ne montre pas un gain significatif.
