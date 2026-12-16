# Comparaison xG : soccer_xg et StatsBomb

## Objet

Mesurer si un xG calculé par nos outils bat le xG de référence, et dire si cela
peut améliorer le modèle 1N2. Aucun poids du modèle actif n'est modifié par ce
document.

## Pourquoi soccer_xg est abandonné

- Version PyPI : 0.0.1, publiée le 9 juillet 2020.
- Dépôt GitHub d'origine : page introuvable (404).
- Dépendances imposées : `numpy<2`, `pandas<2`, `scikit-learn<0.23`,
  `xgboost<2`, `click<8`.
- Notre service tourne avec Python 3.12, `numpy>=2`, `pandas>=2.2` et
  `scikit-learn>=1.7`.

Conclusion : `soccer_xg` ne peut pas être installé dans le service sans casser
la pile existante.

## Le remplaçant retenu

Un modèle d'arbres de gradient (HistGradientBoosting de scikit-learn) sur les
caractéristiques du tir et de la « freeze frame » : distance, angle, partie du
corps, technique, première touche, pression, nombre de défenseurs dans le
cône, distance au défenseur le plus proche, position du gardien.

- Aucun paquet nouveau : scikit-learn est déjà dans le service.
- Même approche que les projets publics récents, par exemple
  `anthony07-max/football-xg-model` (2026, LightGBM, 58 576 tirs). Ce projet
  annonce 0,2584 de perte logarithmique contre 0,2577 pour StatsBomb sur
  11 585 tirs de test.
- `unravelsports` (version 1.2.1, licence MPL-2.0) s'installe sans casser
  notre pile, mais il traite des données de position et des graphes. Il ne
  calcule pas de xG. Ce n'est donc pas un remplaçant.

## Mesure réalisée

- Source : StatsBomb Open Data, Bundesliga 2015/2016 (compétition 9, saison 27).
- 25 matchs, 628 tirs.
- Découpe chronologique : 402 tirs d'entraînement, 226 tirs de test (26 buts).
- Script : `ai-service/scripts/compare_xg_sources.py`.
- Les arbres sont volontairement bridés (profondeur 3, feuilles de 25 tirs) :
  avec 402 tirs d'entraînement, un modèle plus profond sur-apprend.

| Source | Perte logarithmique | Brier | xG moyen |
|---|---|---|---|
| Arbres de gradient | 0,3028 | 0,0860 | 0,099 |
| StatsBomb | 0,3022 | 0,0873 | 0,109 |
| Logistique | 0,3238 | 0,0952 | 0,106 |
| Constante (taux de base) | 0,3570 | 0,1018 | 0,119 |

## Lecture

- Les arbres égalent StatsBomb sur la perte logarithmique (écart de 0,0006)
  et font légèrement mieux sur le Brier.
- Ils battent la logistique et la constante.
- L'échantillon de test reste petit : 226 tirs, 26 buts. L'égalité n'est pas
  une preuve de supériorité.

## Pourquoi le modèle 1N2 ne change pas

1. Ces données ne contiennent aucune cote. Une comparaison 1N2 y est impossible.
2. StatsBomb Open Data ne couvre ni le Championship ni la 2. Bundesliga.
3. Un bon xG ne garantit pas une meilleure perte 1N2.
4. La licence StatsBomb est non commerciale.
5. Pour les matchs StatsBomb déjà en base, notre xG est le xG StatsBomb :
   remplacer le modèle ne change rien.

Règle maintenue : aucun réglage ne remplace le modèle actif sans une baisse
mesurée de la perte 1N2 sur un test chronologique tenu à part.

## Test avec le modèle Dixon-Coles du projet

Même ligue, même saison, mais avec le vrai moteur du service :
`scripts/backtest_walkforward.py`, `DixonColesModel` et
`adjust_lambdas_with_xg`. Le xG entre par le poids prévu par le projet, choisi
sur une fenêtre de validation. Le test ne voit jamais ce choix.

- Jeu de données : `ai-service/data/pl-1516-dataset.json` (380 matchs, xG
d'arbres sur 380 matchs, cotes Pinnacle).
- 150 matchs d'entraînement, 92 de validation, 138 de test.
- Le poids xG est réestimé tous les 20 matchs.

| Fenêtre | Poids xG 0 | Poids xG 0,5 |
|---|---|---|
| Validation (92) | 1,0810 | 1,0590 |
| Test (138) | 1,0012 | 0,9978 |

- Poids retenu par la validation : **0,5**.
- Perte de test : 1,0012 sans xG, 0,9978 avec xG. Écart : −0,0034.
- Brier : 0,5976 → 0,5949. ECE : 0,0917 → 0,0631.
- Test de Diebold-Mariano : p = 0,59. L'écart n'est pas significatif.

Rapport : `ai-service/data/pl-1516-walkforward.json` et
`ai-service/data/pl-1516-walkforward.md`.

## Test 1N2 : Premier League 2015/2016 (premier essai, Elo)

C'est la première ligue-saison où les cotes et les tirs couvrent les mêmes
matchs : 380 matchs, 9 908 tirs, cotes Pinnacle de football-data.co.uk.

Protocole (`ai-service/scripts/test_xg_1n2.py`) :

- xG d'arbres calculé hors échantillon, 5 plis par match. Perte sur les tirs :
  0,2591.
- Deux notes Elo suivent la saison : l'une sur les buts, l'autre sur le xG.
- Les 266 premiers matchs servent à l'entraînement, les 114 derniers au test
  (30 % les plus récents).
- Chaque variante ajoute une entrée au modèle logistique 1N2.

| Modèle | Perte logarithmique |
|---|---|
| Marché | 0,9980 |
| Marché + xG | 0,9931 |
| Marché + Elo buts | 0,9903 |
| Marché + Elo buts + xG | 0,9888 |
| Elo buts seul | 1,0097 |
| Elo buts + xG | 0,9983 |

| Comparaison | Écart de perte | Intervalle à 95 % |
|---|---|---|
| Marché → marché + xG | −0,0049 | [−0,0121 ; +0,0031] |
| Marché + Elo → + xG | −0,0015 | [−0,0062 ; +0,0038] |
| Elo seul → Elo + xG | −0,0114 | [−0,0241 ; +0,0030] |

Lecture : la perte baisse dans les trois cas, mais chaque intervalle contient
zéro. Le gain n'est donc pas prouvé. Le test ne porte que sur 114 matchs.

Décision : aucun poids du modèle 1N2 ne change. Pour rouvrir la question, il
faut un intervalle à 95 % entièrement sous zéro, sur au moins 300 matchs de
test.

Rapport brut : `ai-service/data/xg-1n2-test.json`.

Le cache des événements pèse environ 1,2 Go. L'option `--clear-cache` le
supprime à la fin de la mesure et garde le rapport.

## Prochaine mesure possible

Répéter le test sur une deuxième ligue et une autre saison, puis cumuler les
matchs de test. Le gain ne sera retenu que si l'intervalle reste sous zéro.
