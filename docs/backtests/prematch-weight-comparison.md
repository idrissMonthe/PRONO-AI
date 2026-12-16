# Réglage mesuré du mélange 1N2 et de Dixon-Coles

Généré le 2026-12-12T18:32:39.192325+00:00 par `ai-service/scripts/tune_blend_weights.py`.

Aucun poids n'est activé par ce rapport. Il mesure des choix sur une
fenêtre de validation chronologique, puis les note une fois sur le test.

## Comparaison à poids fixes

- Matchs : 8954 (2015-08-08 → 2026-12-12).
- Prédictions avec cote 1N2 : 304.
- Type de cote : prematch.
- Poids testés : {'structural': 0.6, 'elo': 0.4, 'form': 0.0, 'specialist': 0.0, 'market': 0.9}.

| Modèle | Log loss | Échantillon |
| --- | --- | --- |
| Production (25 %, 60 % si historique mince) | 0.988351 | 304 |
| Poids fixes | 0.967968 | 304 |

Δ log loss : **-0.020383**.
Diebold-Mariano : statistique 2.91, p = 0.00361.

Aucune sélection n'est faite sur ces matchs : les poids viennent de la mesure
sur les cotes de clôture. L'échantillon reste petit, donc le test est peu puissant.

## Sélection sur les cotes pré-match

Les cotes pré-match sont récentes : 297 prédictions, dont 214 après novembre
2026. La découpe standard ne laisse qu'un match coté en validation. La fenêtre
a donc été déplacée : validation sur les 139 premières prédictions cotées, test
sur les 158 suivantes.

Poids retenus : DC 1,00 / Elo 0,00 / forme 0,00 / spécialistes 0,60 / marché 0,90.

| Modèle | Log loss test | Échantillon |
| --- | --- | --- |
| Production (25 %, 60 % si historique mince) | 1,0258 | 158 |
| Poids choisis sur pré-match | 1,0181 | 158 |

Δ −0,0078, Diebold-Mariano p = 0,41 : non significatif sur cette fenêtre.

Sur les 297 prédictions pré-match avec ces poids fixes : 0,9737 contre 0,9935,
Δ −0,0198, p = 0,0072. Le gain tient sur l'ensemble, pas sur la petite fenêtre.

Rapport détaillé : [blend-prematch-selection.md](blend-prematch-selection.md).

### Grille étendue au-delà de 0,9

La grille de marché a été portée à 1,00. La log loss baisse encore après 0,9
(0,9200 en validation, 1,0176 en test à 1,00) : l'optimum est le marché seul.
Avec le marché seul sur les 297 prédictions pré-match : 0,9719 contre 0,9935,
Δ −0,0216, p = 0,0097. Le gain reste significatif sur l'ensemble, pas sur la
fenêtre de test de 158 matchs (p = 0,44).

Rapport : [prematch-market-curve.md](prematch-market-curve.md).
