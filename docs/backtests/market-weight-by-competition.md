# Poids du marché par compétition (walk-forward)

Généré le 2026-12-22T00:55:37.069555+00:00 par `ai-service/scripts/backtest_market_weight_by_competition.py`.

## Protocole

- Matchs chargés : 12646 ; utilisés depuis le 2024-07-01 : 9882.
- Prédictions avec cote : 7698 (clôture (football-data.co.uk)).
- Périodes : validation avant avant 2026-01-01, test A 2026-01-01 → 2026-07-01, test B à partir de 2026-07-01.
- Poids testés : 0.0, 0.15, 0.25, 0.35, 0.5, 0.65, 0.8, 0.9, 1.0.
- Référence : 25 % de marché (60 % si équipe à moins de 5 matchs).
- Compétitions réglées (≥ 80 lignes dans chaque période) : BL1, BL2, EL1, EL2, ELC, FL1, FL2, PD, PD2, PL, SA, SB.
- Règle : retenu si log loss baisse ET p(Diebold-Mariano) < 0,05 sur les deux fenêtres.

## Poids choisis sur la validation

| Compétition | Poids retenu | Log loss par poids |
| --- | --- | --- |
| BL1 | 1.0 | 0.0: 1.025033, 0.15: 1.007605, 0.25: 0.997103, 0.35: 0.987393, 0.5: 0.974178, 0.65: 0.962446, 0.8: 0.95209, 0.9: 0.945913, 1.0: 0.940303 |
| BL2 | 1.0 | 0.0: 1.061779, 0.15: 1.052737, 0.25: 1.047283, 0.35: 1.042259, 0.5: 1.035486, 0.65: 1.029581, 0.8: 1.024505, 0.9: 1.021568, 1.0: 1.018983 |
| EL1 | 1.0 | 0.0: 1.07371, 0.15: 1.065202, 0.25: 1.060241, 0.35: 1.055809, 0.5: 1.050101, 0.65: 1.045468, 0.8: 1.041873, 0.9: 1.040044, 1.0: 1.038669 |
| EL2 | 1.0 | 0.0: 1.083677, 0.15: 1.075465, 0.25: 1.070743, 0.35: 1.066558, 0.5: 1.061206, 0.65: 1.056883, 0.8: 1.05353, 0.9: 1.051815, 1.0: 1.050509 |
| ELC | 0.9 | 0.0: 1.08551, 0.15: 1.077329, 0.25: 1.072802, 0.35: 1.068946, 0.5: 1.064339, 0.65: 1.061081, 0.8: 1.059145, 0.9: 1.058595, 1.0: 1.058656 |
| FL1 | 1.0 | 0.0: 0.995928, 0.15: 0.983181, 0.25: 0.975578, 0.35: 0.968641, 0.5: 0.959421, 0.65: 0.951557, 0.8: 0.945008, 0.9: 0.941364, 1.0: 0.938304 |
| FL2 | 0.8 | 0.0: 1.086682, 0.15: 1.079364, 0.25: 1.075424, 0.35: 1.072171, 0.5: 1.068496, 0.65: 1.066197, 0.8: 1.065229, 0.9: 1.065319, 1.0: 1.066001 |
| PD | 1.0 | 0.0: 0.98681, 0.15: 0.975373, 0.25: 0.968712, 0.35: 0.962751, 0.5: 0.955035, 0.65: 0.948726, 0.8: 0.943807, 0.9: 0.941318, 1.0: 0.939493 |
| PD2 | 1.0 | 0.0: 1.114804, 0.15: 1.105596, 0.25: 1.100135, 0.35: 1.095189, 0.5: 1.088706, 0.65: 1.083321, 0.8: 1.079024, 0.9: 1.076772, 1.0: 1.075019 |
| PL | 1.0 | 0.0: 1.019902, 0.15: 1.007418, 0.25: 1.000387, 0.35: 0.994275, 0.5: 0.986693, 0.65: 0.980891, 0.8: 0.976798, 0.9: 0.975015, 1.0: 0.974003 |
| SA | 1.0 | 0.0: 1.035031, 0.15: 1.024848, 0.25: 1.019217, 0.35: 1.014407, 0.5: 1.008605, 0.65: 1.004392, 0.8: 1.001703, 0.9: 1.000748, 1.0: 1.000472 |
| SB | 1.0 | 0.0: 1.070896, 0.15: 1.063174, 0.25: 1.058702, 0.35: 1.054729, 0.5: 1.049654, 0.65: 1.045587, 0.8: 1.042496, 0.9: 1.040972, 1.0: 1.039879 |

## Résultats par fenêtre de test

| Fenêtre | N | Référence | Variante | Δ | p Diebold-Mariano | Baisse significative |
| --- | --- | --- | --- | --- | --- | --- |
| Test A (janv.–juin 2026) | 2536 | 1.017605 | 1.004072 | -0.013533 | 0.0 | True |
| Test B (juil.–déc. 2026) | 2837 | 1.004638 | 0.996529 | -0.008109 | 0.00028 | True |

**Décision : retenu** (significatif sur les deux fenêtres : les deux doivent l'être).

## Par compétition

| Compétition | Poids | Éligible | Δ test A | p A | Δ test B | p B | Significatif sur les deux |
| --- | --- | --- | --- | --- | --- | --- | --- |
| BL1 | 1.0 | True | -0.012286 | 0.08137 | -0.00938 | 0.48474 | False |
| BL2 | 1.0 | True | -0.007574 | 0.50554 | 0.000858 | 0.93156 | False |
| EL1 | 1.0 | True | -0.020776 | 0.00333 | -0.008147 | 0.41686 | False |
| EL2 | 1.0 | True | -0.018508 | 0.01599 | -0.003079 | 0.70317 | False |
| ELC | 0.9 | True | -0.008558 | 0.2147 | -0.017379 | 0.03689 | False |
| FL1 | 1.0 | True | -0.016045 | 0.1284 | -0.014489 | 0.26091 | False |
| FL2 | 0.8 | True | -0.008226 | 0.25958 | -0.014686 | 0.15012 | False |
| PD | 1.0 | True | -0.016893 | 0.04159 | -0.03078 | 0.0021 | True |
| PD2 | 1.0 | True | -0.011252 | 0.20869 | -0.017127 | 0.05269 | False |
| PL | 1.0 | True | -0.00383 | 0.7154 | -0.005906 | 0.69595 | False |
| SA | 1.0 | True | -0.01852 | 0.06705 | -0.0082 | 0.47319 | False |
| SB | 1.0 | True | -0.014058 | 0.11177 | -0.000397 | 0.96839 | False |

## Lecture (22/12/2026)

- Source : 7 698 matchs terminés avec cotes 1N2 de clôture (football-data.co.uk,
  export `oracle:export-xg-dataset --market-odds=closing`). Aucun match n'a de
  cote pré-coup d'envoi en nombre suffisant : seuls 576 matchs en ont.
- Périodes disjointes : validation avant 2026-01-01 (2 325 lignes), test A
  janvier-juin 2026 (2 536 lignes), test B juillet-décembre 2026 (2 837 lignes).
- 12 compétitions réglées (au moins 80 lignes dans chaque période) : BL1, BL2,
  EL1, EL2, ELC, FL1, FL2, PD, PD2, PL, SA, SB. Les autres gardent la règle de
  production.
- Poids choisis sur la validation : 1,0 pour 10 compétitions, 0,9 pour ELC,
  0,8 pour FL2. Le poids 1,0 domine presque partout sur la validation.
- Test A : référence 1,0176 → variante 1,0041 (Δ −0,0135, p ≈ 0,0000).
- Test B : référence 1,0046 → variante 0,9965 (Δ −0,0081, p = 0,00028).
- **Schéma retenu** : baisse significative sur les deux fenêtres.
- Point d'attention : par compétition, seul PD est significatif sur les deux
  fenêtres (p = 0,042 et p = 0,0021). Les autres compétitions vont dans le même
  sens (baisse) mais avec un p > 0,05 sur au moins une fenêtre. Les cotes de
  clôture sont plus fortes que la cote pré-coup d'envoi utilisée en production :
  le poids 1,0 peut donc surévaluer le marché réel. À surveiller.
- Application : poids de marché **1,0 pour PD seulement**
  (`ai-service/app/core/market_weight.py` + `main.py`, y compris le 1N2 publié
  isolé). Les autres compétitions gardent la règle 25 % / 60 %.
