# Décroissance Dixon-Coles par division et fenêtre d'historique plus courte

Généré le 2026-12-22T00:23:02.903054+00:00 par `ai-service/scripts/backtest_decay_window.py`.

Source : seanelvidge/England-football-results (CC BY 4.0), 29131 matchs, 15 saisons (2012-2013 → 2026-2027, EL1, EL2, ELC, PL).

## Protocole

- Validation : saisons 2023-2024, 2024-2025 (4072 prédictions).
- Test : saisons 2025-2026, 2026-2027 (2928 prédictions).
- Référence : xi=0.0019, fenêtre=5000 matchs, l2=0.01.
- Grille xi : 0.0008, 0.0019, 0.0035, 0.006.
- Grille fenêtre : 1500, 2500, 3500, 5000 matchs.
- Réentraînement tous les 250 matchs ; règle : retenu si log loss baisse au test et p(Diebold-Mariano) < 0,05.

## Choix sur la validation

| Division | xi retenu | Log loss par xi |
| --- | --- | --- |
| EL1 | 0.0019 | 0.0008: 1.026895, 0.0019: 1.026723, 0.0035: 1.027149, 0.006: 1.028639 |
| EL2 | 0.0035 | 0.0008: 1.067541, 0.0019: 1.066485, 0.0035: 1.065803, 0.006: 1.06623 |
| ELC | 0.0008 | 0.0008: 1.035556, 0.0019: 1.035812, 0.0035: 1.036766, 0.006: 1.039377 |
| PL | 0.0035 | 0.0008: 0.963963, 0.0019: 0.963176, 0.0035: 0.962912, 0.006: 0.96399 |

Fenêtre d'historique : 1500 matchs : 1.033006, 2500 matchs : 1.027467, 3500 matchs : 1.026963, 5000 matchs : 1.026201. Fenêtre retenue : **5000**.

## Test

| Variante | N | Référence | Variante | Δ | p Diebold-Mariano | Décision |
| --- | --- | --- | --- | --- | --- | --- |
| Référence | 2928 | 1.051697 | — | — | — | — |
| division_xi | 2928 | 1.051697 | 1.051839 | 0.000142 | 0.93225 | non retenue |
| short_window | 2928 | 1.051697 | 1.051697 | 0.0 | 1.0 | non retenue |

### `division_xi` par division

| Division | Référence | Variante |
| --- | --- | --- |
| EL1 | 1.047437 | 1.05289 |
| EL2 | 1.055978 | 1.052561 |
| ELC | 1.06243 | 1.067798 |
| PL | 1.035363 | 1.025095 |

### `short_window` par division

| Division | Référence | Variante |
| --- | --- | --- |
| EL1 | 1.047437 | 1.047437 |
| EL2 | 1.055978 | 1.055978 |
| ELC | 1.06243 | 1.06243 |
| PL | 1.035363 | 1.035363 |

## Lecture (22/12/2026)

- Seconde passe après correction d'un biais : chaque division est entraînée
  sur la même fenêtre de 5 000 matchs que la référence, filtrée sur la
  division. Seul `xi` change.
- Sur la validation (4 072 prédictions), l'écart entre les valeurs de `xi` est
  minuscule (moins de 0,002 de log loss par division). Choix retenus : EL1
  0,0019, EL2 0,0035, ELC 0,0008, PL 0,0035.
- Au test (2 928 prédictions, saisons 2025-2026 et 2026-2027), le `xi` par
  division donne +0,00014 de log loss, p = 0,93. Aucun gain, **non retenu**.
- Pour la fenêtre d'historique, la validation est monotone : plus on raccourcit,
  plus la log loss monte (1 500 matchs : 1,0330 ; 2 500 : 1,0275 ; 3 500 :
  1,0270 ; 5 000 : 1,0262). La fenêtre retenue est donc 5 000, identique à la
  référence : aucune variante plus courte n'est retenue.
- Conclusion : ni le `xi` par division ni une fenêtre plus courte ne font
  baisser la log loss de façon significative. La production reste avec
  `xi = 0,0019` et la fenêtre de 5 000 matchs.
