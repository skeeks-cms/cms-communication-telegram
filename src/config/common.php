<?php

return [
    'components' => [
        'communication' => [
            'drivers' => [
                'telegram' => \skeeks\cms\communication\telegram\TelegramDriver::class,
            ],
        ],
    ],
];
