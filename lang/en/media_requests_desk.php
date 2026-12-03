<?php

declare(strict_types=1);

return [
    'unavailable' => 'This card is not available to you.',
    'locked' => 'Your role does not include this card.',
    'no_match' => 'Nothing matches.',
    'figures' => [
        'open' => 'Open',
        'late' => 'Late',
        'waiting' => 'Waiting on you',
        'to_claim' => 'To claim',
        'in_work' => 'In work',
    ],
    'cards' => [
        'waiting' => [
            'title' => 'Media requests waiting on you',
            'description' => 'Media requests that need your approval, review or answer.',
            'empty' => 'No media request is waiting on you.',
        ],
        'mine' => [
            'title' => 'My media requests',
            'description' => 'Your open requests to the media team.',
            'empty' => 'You have no open media requests.',
        ],
        'workload' => [
            'title' => 'Media team workload',
            'description' => 'Who in the media team is working on how many requests.',
            'empty' => 'No media team members yet.',
            'requests' => '{0} No requests|{1} 1 request|[2,*] :count requests',
        ],
    ],
];
