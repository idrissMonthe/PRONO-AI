# Poids du marché par compétition (walk-forward)

Généré le 2026-12-22T01:25:23.812022+00:00 par `ai-service/scripts/backtest_market_weight_by_competition.py`.

## Protocole

- Matchs chargés : 12646 ; utilisés depuis le 2024-07-01 : 9882.
- Prédictions avec cote : 576.
- Périodes : validation avant 2026-01-01, test A 2026-01-01 → 2026-12-01, test B à partir de 2026-12-01.
- Poids testés : 0.0, 0.15, 0.25, 0.35, 0.5, 0.65, 0.8, 0.9, 1.0.
- Source des poids : /app/data/market-weight-choices.json.
- Référence : 25 % de marché (60 % si équipe à moins de 5 matchs).
- Compétitions réglées : BL1, BL2, EL1, EL2, ELC, FL1, FL2, PD, PD2, PL, SA, SB.
- Règle : retenu si log loss baisse ET p(Diebold-Mariano) < 0,05 sur les deux fenêtres.

## Variante poids par compétition

| Fenêtre | N | Référence | Variante | Δ | p Diebold-Mariano | Baisse significative |
| --- | --- | --- | --- | --- | --- | --- |
| Test A | 164 | 0.964396 | 0.948555 | -0.015841 | 0.1234 | False |
| Test B | 411 | 0.984671 | 0.980101 | -0.00457 | 0.35102 | False |

**Décision : non retenu** (les deux fenêtres doivent être significatives).

## Variante PD seul (1,0)

| Fenêtre | N | Référence | Variante | Δ | p Diebold-Mariano | Baisse significative |
| --- | --- | --- | --- | --- | --- | --- |
| Test A | 164 | 0.964396 | 0.961069 | -0.003327 | 0.53021 | False |
| Test B | 411 | 0.984671 | 0.981486 | -0.003185 | 0.04474 | True |

**Décision : non retenu** (les deux fenêtres doivent être significatives).

## Par compétition

| Compétition | Poids | Éligible | Δ test A | p A | Δ test B | p B | Significatif sur les deux |
| --- | --- | --- | --- | --- | --- | --- | --- |
| BL1 | 1.0 | True | -0.03446 | 0.2945 | -0.027352 | 0.08439 | False |
| ELC | 0.9 | True | 0.055042 | 1.0 | -0.018744 | 0.40082 | False |
| FL1 | 1.0 | True | -0.022857 | 0.43948 | 0.034222 | 0.16324 | False |
| OF-BE1 | None | False | 0.0 | 1.0 | 0.0 | 1.0 | False |
| OF-GR1 | None | False | 0.0 | 1.0 | 0.0 | 1.0 | False |
| OF-NL1 | None | False | 0.0 | 1.0 | 0.0 | 1.0 | False |
| OF-PT1 | None | False | 0.0 | 1.0 | 0.0 | 1.0 | False |
| OF-TR1 | None | False | 0.0 | 1.0 | 0.0 | 1.0 | False |
| PD | 1.0 | True | -0.020989 | 0.53435 | -0.040901 | 0.02094 | False |
| PL | 1.0 | True | 0.00399 | 0.91424 | -0.0011 | 0.96996 | False |
| SA | 1.0 | True | -0.046379 | 0.05563 | 0.049428 | 0.12845 | False |

## Lecture (22/12/2026)

- Source : 576 matchs avec cote pré-coup d'envoi (du 28/10 au 21/12/2026),
  export `oracle:export-xg-dataset --market-odds=prematch`. Ce sont les cotes
  réellement utilisées en production, alors que la mesure de clôture s'appuie
  sur les cotes de clôture de football-data.co.uk.
- Poids repris de la mesure de clôture (`market-weight-choices.json`) : ils
  n'ont pas été choisis sur cette découpe, faute de volume.
- Découpe : validation avant 2026-01-01, test A du 01/01 au 30/11/2026
  (164 prédictions avec cote), test B à partir du 01/12/2026 (411).
- Test A : référence 0,9644 → poids par compétition 0,9486 (Δ −0,0158,
  p = 0,12) ; PD seul 0,9611 (Δ −0,0033, p = 0,53). Non significatif.
- Test B : référence 0,9847 → poids par compétition 0,9801 (Δ −0,0046,
  p = 0,35) ; PD seul 0,9815 (Δ −0,0032, p = 0,045). Significatif pour PD seul
  seulement.
- Par compétition : 6 compétitions éligibles (BL1, ELC, FL1, PD, PL, SA). Seul
  PD est significatif, et sur test B seulement (p = 0,021 ; test A p = 0,53).
  ELC, FL1 et SA augmentent même sur une des deux fenêtres.
- **Décision : non retenu.** Le gain significatif obtenu avec les cotes de
  clôture ne se confirme pas avec les cotes pré-coup d'envoi. Aucune
  compétition supplémentaire n'est appliquée ; la règle 25 % / 60 % reste en
  place. La limite de puissance est réelle : 164 et 411 lignes seulement.
- L'application du poids 1,0 pour PD (décision de la mesure de clôture) reste
  inchangée : ce rapport ne remet pas cette décision en cause.
