<?php

/** Page Rapports (agent/reports.php), son export CSV et la formulation de la période de App\Libraries\ReportRange. */
return [
    'title'     => 'Rapports',
    'allGroups' => 'tous les groupes',
    'subtitle'  => '{range} · {scope} · {raised} créés · {resolved} résolus sur la période',
    'export'    => 'Exporter',
    'period'    => 'Période du rapport',

    'menu' => [
        '7'      => '7 derniers jours',
        '30'     => '30 derniers jours',
        '90'     => 'Dernier trimestre',
        '180'    => '6 derniers mois',
        '365'    => '12 derniers mois',
        'custom' => 'Personnalisée…',
    ],

    'custom' => [
        'from'  => 'Du',
        'to'    => 'Au',
        'apply' => 'Appliquer',
        'hint'  => 'Dates dans le fuseau {tz}, les deux jours inclus, jusqu’à {years} ans.',
    ],

    'range' => [
        'preset' => [
            '7'   => '7 derniers jours',
            '30'  => '30 derniers jours',
            '90'  => '90 derniers jours',
            '180' => '6 derniers mois',
            '365' => '12 derniers mois',
        ],
        'between' => 'Du {from} au {to}',
        'during'  => [
            '7'   => 'au cours des 7 derniers jours',
            '30'  => 'au cours des 30 derniers jours',
            '90'  => 'au cours des 90 derniers jours',
            '180' => 'au cours des 6 derniers mois',
            '365' => 'au cours des 12 derniers mois',
        ],
        'duringOn'      => 'le {0}',
        'duringBetween' => 'du {from} au {to}',
        'weekOf'        => 'Semaine du {0}',
        'badDates'      => 'Saisissez deux dates de calendrier valides (AAAA-MM-JJ). Affichage des 30 derniers jours à la place.',
        'fromAfterTo'   => 'La date de début est postérieure à la date de fin. Affichage des 30 derniers jours à la place.',
        'fromFuture'    => 'La date de début est dans le futur. Affichage des 30 derniers jours à la place.',
        'toClamped'     => 'La date de fin était dans le futur : le rapport s’arrête donc à aujourd’hui.',
        'tooLong'       => 'Une période personnalisée peut couvrir au plus {0} ans. Affichage des 30 derniers jours à la place.',
    ],

    'empty' => [
        'title'     => 'Aucun ticket sur cette période',
        'body'      => 'Rien n’a été créé ni résolu {0} pour ce périmètre.',
        'tryDates'  => 'Rien n’a été créé ni résolu {0} pour ce périmètre. Essayez d’autres dates.',
        'tryLonger' => 'Rien n’a été créé ni résolu {0} pour ce périmètre. Essayez une période plus longue.',
    ],

    'kpi' => [
        'medianFr'         => 'Première réponse médiane',
        'medianFrSub'      => 'Créés sur la période · ayant reçu une réponse',
        'medianRes'        => 'Résolution médiane',
        'resolvedInWindow' => 'Résolus sur la période',
        'sla'              => 'Respect des SLA',
        'slaSub'           => 'Résolus sur la période, toutes priorités',
        'nothingResolved'  => 'Rien de résolu sur la période',
        'resolved'         => 'Résolus',
        'resolvedSub'      => 'Résolus sur la période, quelle que soit leur date de création',
        'reopen'           => 'Taux de réouverture',
        'reopenSub'        => '{reopened} sur {resolved} résolus sur la période',
        'time'             => 'Temps saisi',
        'timeSub'          => 'Sur les tickets créés sur la période',
        'timeNone'         => 'Aucun temps saisi pour l’instant',
        'effort'           => 'Effort par ticket',
        'effortSub'        => 'Moyenne · créés sur la période',
    ],

    'chart' => [
        'title' => [
            'day'   => 'Créés et résolus par jour',
            'week'  => 'Créés et résolus par semaine',
            'month' => 'Créés et résolus par mois',
        ],
        'aria' => [
            'day'   => 'Tickets par jour, {window} : {raised} créés, {resolved} résolus',
            'week'  => 'Tickets par semaine, {window} : {raised} créés, {resolved} résolus',
            'month' => 'Tickets par mois, {window} : {raised} créés, {resolved} résolus',
        ],
        'bar'      => '{title} : {raised} créés, {resolved} résolus',
        'raised'   => 'Créés',
        'resolved' => 'Résolus',
        'peak'     => 'pic {0}',
    ],

    'time' => [
        'byAgent'    => 'Temps par agent',
        'byCategory' => 'Temps par catégorie',
        'none'       => 'Aucun temps saisi.',
    ],

    'sources' => [
        'title' => 'Provenance des tickets',
    ],
    'noneRaised' => 'Aucun ticket n’a été créé sur cette période.',

    'mix' => [
        'title'  => 'Répartition par catégorie',
        'aria'   => '{0, plural, one {Répartition par catégorie : # ticket} other {Répartition par catégorie : # tickets}}',
        'center' => '{0, plural, one {ticket} other {tickets}}',
    ],

    'groups' => [
        'title'    => 'Performance des groupes',
        'legend'   => 'Créés · résolus · résolution moyenne · respect des SLA',
        'barHint'  => 'Barre : temps de résolution moyen, comparé au groupe le plus lent (barre plus longue = plus lent)',
        'counts'   => '{raised} créés · {resolved} résolus',
        'sla'      => 'SLA {0}',
        'slaTitle' => 'Résolus dans le délai SLA, parmi ceux résolus sur la période',
        'noRes'    => 'Aucune résolution sur la période',
        'avg'      => 'Résolution moyenne {0}',
        'avgNone'  => 'Résolution moyenne non disponible',
        'none'     => 'Aucun groupe dans ce périmètre.',
    ],

    'csv' => [
        'metric'          => 'Indicateur',
        'value'           => 'Valeur',
        'detail'          => 'Détail',
        'window'          => 'Période',
        'windowCustom'    => '{from} au {to}',
        'windowPreset'    => '{0} jours',
        'raisedInWindow'  => '{0} ticket(s) créé(s) sur la période',
        'medianFr'        => 'Première réponse médiane',
        'medianFrDetail'  => 'Tickets créés sur la période et ayant reçu une réponse',
        'medianRes'       => 'Résolution médiane',
        'medianResDetail' => 'Tickets résolus sur la période',
        'sla'             => 'Respect des SLA',
        'slaDetail'       => 'Tickets résolus sur la période, toutes priorités',
        'resolvedTotal'   => 'Total résolus',
        'resolvedDetail'  => 'Résolus sur la période (quelle que soit leur date de création)',
        'reopen'          => 'Taux de réouverture',
        'reopenDetail'    => '{reopened} sur {resolved} résolus sur la période',
        'time'            => 'Temps saisi',
        'timeDetail'      => 'Sur les tickets créés sur la période',
        'effort'          => 'Effort par ticket',
        'effortDetail'    => 'Moyenne sur les tickets créés sur la période',
        'agent'           => 'Agent',
        'group'           => 'Groupe',
        'ticketsRaised'   => 'Tickets créés',
        'resolvedIn'      => 'Résolus sur la période',
        'avgRes'          => 'Résolution moyenne',
        'category'        => 'Catégorie',
        'source'          => 'Source',
        'bucket'          => [
            'day'   => 'Jour commençant le',
            'week'  => 'Semaine commençant le',
            'month' => 'Mois commençant le',
        ],
        'raised'   => 'Créés',
        'resolved' => 'Résolus',
    ],
];
