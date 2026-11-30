<?php

/*
| Traductions de la pagination Laravel.
|
| L'application tourne en locale « fr » (`APP_LOCALE=fr`) mais aucun fichier
| `lang/fr` n'existait : `@lang('pagination.previous')` renvoyait donc la clé
| brute et les pages 2+ de /results affichaient « pagination.previous ».
*/

return [
    'previous' => '&laquo; Précédent',
    'next' => 'Suivant &raquo;',
];
