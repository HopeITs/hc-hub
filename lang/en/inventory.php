<?php

declare(strict_types=1);

return [
    'title' => 'Inventory',
    'nav' => 'Inventory',
    'empty' => [
        'heading' => 'No devices registered yet',
        'body' => 'Devices and equipment will appear here once they are registered.',
    ],
    'errors' => [
        'program_without_code' => 'This program has no code. Add a code to the program first.',
        'city_without_code' => 'This city has no usable code for an asset tag.',
        'tag_too_long' => 'The asset tag would be longer than 32 characters. Shorten the city or program code.',
        'duplicate_serial' => 'Another asset already has this serial number (:tag).',
        'center_outside_city' => 'This center is not in the chosen city.',
    ],
];
