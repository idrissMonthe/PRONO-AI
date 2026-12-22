# Modèle dédié au nul (walk-forward)

Généré le 2026-12-21T08:09:58.452024+00:00 par `ai-service/scripts/backtest_draw_model.py`.

## Protocole

- Matchs du jeu de données : **6000** (2025-08-16 → 2026-12-11).
- Prédictions walk-forward notées : **5700**, dont 297 avec une cote 1N2.
- Entraînement initial : 300 matchs ; réentraînement tous les 100 matchs.
- Validation : 60 % → 80 % (1140 prédictions) ; test : 20 % finaux (1140 prédictions).
- Modèle du nul : régression logistique standardisée, C=1.0, ajustée sur la validation seule.
- Référence : probabilité 1N2 publiée en production (structurel 0,65 + Elo 0,25 + forme 0,10, spécialistes 45 %, marché 25 %/60 %).
- Règle de décision : retenu si log loss baisse au test et p(Diebold-Mariano) < 0,05.

## Validation (ajustement du modèle du nul)

| Modèle | N | Log loss | Brier | Nul moyen |
| --- | --- | --- | --- | --- |
| Référence | 1140 | 1.02524 | 0.614889 | 0.2611 |
| Avec modèle du nul | 1140 | 1.022839 | 0.613323 | 0.2483 |

## Test (mesuré une seule fois)

| Modèle | N | Log loss | Brier | Nul moyen |
| --- | --- | --- | --- | --- |
| Référence | 1140 | 0.991247 | 0.589997 | 0.2505 |
| Avec modèle du nul | 1140 | 0.988133 | 0.587704 | 0.2456 |

Δ log loss (variante − référence) : **-0.003114**.

| Issue | N | Log loss référence | Log loss variante |
| --- | --- | --- | --- |
| HOME | 533 | 0.776457 | 0.769862 |
| DRAW | 257 | 1.376286 | 1.387663 |
| AWAY | 350 | 1.03561 | 1.02716 |

Test de Diebold-Mariano : statistique 1.5559, p = 0.11974, significatif à 5 % : False.

Contrôle (nul de référence recopié, sans modèle) : Δ log loss 0.0, p = 1.0.

## Décision

**Modèle du nul non retenu.**

Les coefficients standardisés sont dans le JSON du rapport. Aucune valeur n'est publiée en production tant que le gain n'est pas significatif.

## Lecture

- Le gain global (−0,0031 de log loss sur 1 140 prédictions) n'est pas
  significatif : p = 0,12 au test de Diebold-Mariano, au-dessus du seuil de
  5 %.
- Le détail par issue montre le défaut : le nul se dégrade (1,3763 → 1,3877)
  alors que les victoires s'améliorent. Le modèle ne trouve pas de signal sur
  le nul ; il abaisse surtout son niveau moyen (0,2505 → 0,2456), ce qui aide
  les matchs sans nul.
- Cause probable : les variables d'entrée sont déjà la probabilité du nul et
  l'écart de niveau, tous deux présents dans le mélange de production. Une
  régression logistique sur ces colonnes ne peut que recaler le niveau.
- Piste pour un vrai modèle du nul : de nouvelles variables absentes du
  mélange (tendance aux petits scores, solidité défensive des deux équipes,
  repos, enjeu de fin de saison), pas un recalcul des probabilités existantes.
