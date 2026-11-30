<?php

return [
    // Confirmed business identities, separate from loose subject keywords.
    'identities' => [
        ['name' => 'Планоплан.квартира', 'aliases' => ['Планоплан.квартира'], 'jira_keys' => ['SCRUM'], 'jira_hosts' => ['kelnik.atlassian.net'], 'domains' => []],
        ['name' => 'PEAK (Андорра)', 'aliases' => ['PEAK (Андорра)'], 'domains' => ['peak.ad']],
        ['name' => 'RBI', 'aliases' => ['RBI', 'РБИ'], 'domains' => ['rbi.ru']],
        ['name' => 'Tekta', 'aliases' => ['Tekta', 'Текта'], 'domains' => ['tekta.com', 'tekta.ru']],
        ['name' => 'STAVNI Обводный и Корпоративный сайт', 'aliases' => ['STAVNI Обводный и Корпоративный сайт'],
            'domains' => ['stavni-dom.ru', 'stavni-obvodny.ru', 'obvodnyj.ksdev.ru']],
        ['name' => 'Гигаплан', 'aliases' => ['Гигаплан', 'GigaPlan'], 'jira_keys' => ['GIG'], 'domains' => []],
    ],
    'jira_hosts' => ['kelnik.atlassian.net'],
    'redmine_hosts' => ['redmine.kelnik.pro'],
    'revisit_limit' => 200,
    'email_discussion_days' => 30,
    'meeting_update_minutes' => 10,
    'correspondent_match_score' => 0.9,
];
