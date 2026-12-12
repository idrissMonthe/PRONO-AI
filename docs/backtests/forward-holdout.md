# Test prospectif indépendant du 1N2

Début de période : **12 décembre 2026 (Africa/Douala)**.

Ce protocole complète le backtest historique des cotes pré-match. Il évalue
les pronostics réellement publiés à partir de la date de départ, et ne
reconstruit aucun pronostic sur les matchs déjà terminés. C'est une évaluation
prospective en ligne : le rapport n'ajuste jamais les poids, tandis que
l'entraînement quotidien existant peut incorporer les résultats déjà connus
avant un pronostic ultérieur.

## Données retenues

Pour chaque rencontre terminée, le rapport prend la dernière publication
officielle admissible (quel que soit son pari principal) et évalue sa
distribution complète 1N2 figée. Elle doit respecter toutes les conditions
suivantes :

- publication strictement avant le coup d'envoi et au plus 120 heures avant ;
- probabilités 1N2 du modèle et du marché conservées dans le même instantané ;
- cotes domicile/nul/extérieur valides du même bookmaker et du même relevé ;
- horodatage des cotes au plus égal à la publication et strictement antérieur
  au coup d'envoi ;
- résultat final disponible, avec score domicile et extérieur.

Si une condition manque, le match est écarté et compté dans les rejets. Les
modèles ne sont comparés que sur les mêmes matchs évaluables.

## Mesures

Le rapport donne par compétition et au total la log loss multiclasses et le
Brier 1N2 du modèle et du marché. Le Brier est la somme des trois erreurs
carrées par match, puis la moyenne sur les matchs. Le rapport ne change aucun
poids et ne réentraîne pas le modèle ; l'entraînement planifié peut toutefois
utiliser des matchs antérieurs déjà terminés, comme il le ferait en production.

La tâche est planifiée chaque jour à 00:20 WAT, après le règlement des matchs.
La sortie est conservée dans `storage/logs/oracle-forward-backtest.log`.

Commande manuelle :

```bash
docker compose exec -T web php artisan oracle:report-forward-backtest
```

Pour choisir une autre période ou la fenêtre d'âge maximale :

```bash
docker compose exec -T web php artisan oracle:report-forward-backtest \
  --from=2026-12-12 --max-age-hours=120
```

Le nombre de matchs disponibles sera nul au départ : le rapport se remplira
uniquement lorsque les rencontres de cette période seront terminées et réglées.
