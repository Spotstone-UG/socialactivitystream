<?php
use community\socialactivitystream\Events;
use community\socialactivitystream\Module;
use humhub\modules\dashboard\stream\DashboardStreamQuery;
use humhub\modules\dashboard\components\actions\DashboardStreamAction;
use humhub\modules\stream\models\StreamQuery;
use humhub\modules\stream\actions\Stream;

return [
    'id' => 'socialactivitystream',
    'class' => Module::class,
    'namespace' => 'community\\socialactivitystream',
    'events' => [
        ['class' => DashboardStreamQuery::class, 'event' => StreamQuery::EVENT_BEFORE_FILTER, 'callback' => [Events::class, 'beforeFilter']],
        ['class' => DashboardStreamAction::class, 'event' => Stream::EVENT_AFTER_FETCH, 'callback' => [Events::class, 'afterFetch']],
    ],
];
