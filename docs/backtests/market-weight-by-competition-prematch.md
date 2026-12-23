# Poids du marché par compétition (walk-forward)

Généré le 2026-12-23T08:56:51.713541+00:00 par `ai-service/scripts/backtest_market_weight_by_competition.py`.

## Protocole

- Matchs chargés : 13189 ; utilisés depuis le 2024-07-01 : 10362.
- Prédictions avec cote : 582.
- Périodes : validation avant 2026-01-01, test A 2026-01-01 → 2026-12-01, test B à partir de 2026-12-01.
- Poids testés : 0.0, 0.15, 0.25, 0.35, 0.5, 0.65, 0.8, 0.9, 1.0.
- Source des poids : /app/data/market-weight-choices.json.
- Référence : 25 % de marché (60 % si équipe à moins de 5 matchs).
- Compétitions réglées : BL1, BL2, EL1, EL2, ELC, FL1, FL2, PD, PD2, PL, SA, SB.
- Règle : retenu si log loss baisse ET p(Diebold-Mariano) < 0,05 sur les deux fenêtres.

## Variante poids par compétition

| Fenêtre | N | Référence | Variante | Δ | p Diebold-Mariano | Baisse significative |
| --- | --- | --- | --- | --- | --- | --- |
| Test A | 164 | 0.96573 | 0.950265 | -0.015465 | 0.13287 | False |
| Test B | 417 | 0.982709 | 0.97895 | -0.003759 | 0.44633 | False |

**Décision : non retenu** (les deux fenêtres doivent être significatives).

## Variante PD seul (1,0)

| Fenêtre | N | Référence | Variante | Δ | p Diebold-Mariano | Baisse significative |
| --- | --- | --- | --- | --- | --- | --- |
| Test A | 164 | 0.96573 | 0.96251 | -0.00322 | 0.54626 | False |
| Test B | 417 | 0.982709 | 0.979575 | -0.003134 | 0.04425 | True |

**Décision : non retenu** (les deux fenêtres doivent être significatives).

## Par compétition

| Compétition | Poids | Éligible | Δ test A | p A | Δ test B | p B | Significatif sur les deux |
| --- | --- | --- | --- | --- | --- | --- | --- |
| BL1 | 1.0 | True | -0.03396 | 0.30034 | -0.0271 | 0.08642 | False |
| ELC | 0.9 | True | 0.056675 | 1.0 | -0.018388 | 0.40471 | False |
| FL1 | 1.0 | True | -0.021901 | 0.45727 | 0.035646 | 0.15309 | False |
| OF-BE1 | None | False | 0.0 | 1.0 | 0.0 | 1.0 | False |
| OF-GR1 | None | False | 0.0 | 1.0 | 0.0 | 1.0 | False |
| OF-NL1 | None | False | 0.0 | 1.0 | 0.0 | 1.0 | False |
| OF-PT1 | None | False | 0.0 | 1.0 | 0.0 | 1.0 | False |
| OF-TR1 | None | False | 0.0 | 1.0 | 0.0 | 1.0 | False |
| PD | 1.0 | True | -0.020313 | 0.55049 | -0.040846 | 0.02155 | False |
| PL | 1.0 | True | 0.004392 | 0.90481 | -0.001243 | 0.96608 | False |
| SA | 1.0 | True | -0.046465 | 0.05534 | 0.049335 | 0.13036 | False |

## Lecture (23/12/2026)

- Source : nouvel export
  `oracle:export-xg-dataset --market-odds=prematch` : 13 189 matchs, dont
  582 avec une cote pré-coup d'envoi (du 05/12/2025 au 22/12/2026). C'est la
  règle réellement utilisée en production, et non la cote de clôture.
- Poids repris de la mesure de clôture (`market-weight-choices.json`) : ils
  n'ont pas été choisis sur cette découpe. La validation ne contient qu'une
  ligne avec cote ; elle ne sert donc qu'au repli, aucun poids n'y est réglé.
- Test A (164) : référence 0,9657 → poids par compétition 0,9503
  (Δ −0,0155, p = 0,13) ; PD seul 0,9625 (Δ −0,0032, p = 0,55).
- Test B (417) : référence 0,9827 → poids par compétition 0,9790
  (Δ −0,0038, p = 0,45) ; PD seul 0,9796 (Δ −0,0031, p = 0,044).
- Par compétition : 6 compétitions éligibles (BL1, ELC, FL1, PD, PL, SA). Seul
  PD est significatif, et sur test B seulement (p = 0,022 ; test A p = 0,55).
  BL1 baisse sur les deux fenêtres, sans significativité (p = 0,30 et 0,086).
  ELC, FL1 et SA augmentent sur une des deux fenêtres.
- Comparaison à la mesure du 22/12/2026 (576 prédictions avec cote) : les deltas
  bougent très peu (−0,0158 → −0,0155 sur test A ; PD seul reste à −0,0032 sur
  test B). Six matchs de plus ne changent pas la conclusion.
- **Décision : non retenu.** Aucune compétition supplémentaire n'est appliquée ;
  la règle 25 % / 60 % reste en place. Le poids 1,0 pour PD reste celui de la
  mesure de clôture, que cette mesure ne remet pas en cause.
- Prochaine mesure : quand `oracle:odds-sample` indiquera au moins 1 000 matchs
  terminés avec une série 1N2 complète pré-match, soit environ 500 de plus.
  Relancer le même export et la même commande, avec le même critère : baisse de
  log loss et p < 0,05 sur les deux fenêtres indépendantes.
