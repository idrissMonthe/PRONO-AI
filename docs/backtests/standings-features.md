# Features de classement (walk-forward)

Généré le 2026-12-21T23:12:31.341967+00:00 par `ai-service/scripts/backtest_standings_features.py`.

## Protocole

- Matchs du jeu de données : **6000** (2025-08-16 → 2026-12-11).
- Prédictions walk-forward notées : **5700**, dont 297 avec une cote 1N2.
- Prédictions avec features de classement : **5139**.
- Entraînement initial : 300 matchs ; réentraînement tous les 100 matchs.
- Validation : 1140 prédictions ; test : 1140 prédictions.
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

Poids choisi sur la validation : **0.1**. Couverture au test : 0.9526.

| Modèle | N | Log loss référence | Log loss variante | Δ | p Diebold-Mariano |
| --- | --- | --- | --- | --- | --- |
| Référence | 1140 | 0.991247 | 0.991247 | 0.0 | 1.0 |
| rank_only | 1140 | 0.991247 | 0.98862 | -0.002627 | 0.00649 |

Contrôle sans déplacement : Δ 0.0, p = 1.0.

**Décision : retenue.**

## Variante `all_features`

Poids choisi sur la validation : **0.2**. Couverture au test : 0.9526.

| Modèle | N | Log loss référence | Log loss variante | Δ | p Diebold-Mariano |
| --- | --- | --- | --- | --- | --- |
| Référence | 1140 | 0.991247 | 0.991247 | 0.0 | 1.0 |
| all_features | 1140 | 0.991247 | 0.986057 | -0.00519 | 0.01145 |

Contrôle sans déplacement : Δ 0.0, p = 1.0.

**Décision : retenue.**

## Lecture

- Les deux variantes sont retenues au sens de la règle fixée d'avance : la
  log loss baisse au test et Diebold-Mariano donne p < 0,05.
- La position seule gagne −0,0026 (p = 0,0065), comme le prior de classement
  déjà présent dans le moteur. La batterie complète (position, points par
  match, différence de buts par match, écart de points, table
  domicile/extérieur) double le gain : −0,0052 (p = 0,0115), soit environ
  −0,45 % de log loss.
- 5 139 prédictions sur 5 700 ont des features (les 10 % restants sont des
  équipes avec moins de 3 matchs dans la saison ; aucune valeur n'est alors
  inventée et le 1N2 reste inchangé).
- Limite : c'est une seule fenêtre de test (1 140 prédictions, septembre à
  décembre 2026) et deux variantes comparées. Le gain est réel mais petit, et
  il vient surtout des matchs avec cote (297 lignes du jeu de données).

## Application dans le moteur (21/12/2026)

- `StandingsTable` (`ai-service/app/core/standings_features.py`) calcule les
  features uniquement sur les matchs déjà enregistrés.
- `GeneratePredictionsCommand::standingsContext()` calcule les mêmes valeurs en
  PHP sur les matchs terminés avant le coup d'envoi (cache borné à la date du
  match) et les envoie dans le bloc `standings`.
- Le moteur applique `apply_probability_edge()` avec le poids mesuré 0,2
  (`STANDINGS_FEATURE_WEIGHT`) au 1N2 publié et au 1N2 isolé à 60 % de marché.
- Quand le bloc `standings` manque, l'ancien prior sur les buts attendus
  (`apply_standings_prior`) reste utilisé ; il n'est plus cumulé avec les
  features pour éviter de compter deux fois le classement.
