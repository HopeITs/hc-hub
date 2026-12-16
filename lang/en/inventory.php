<?php

declare(strict_types=1);

return [
    'title' => 'Inventory',
    'nav' => 'Inventory',
    'empty' => [
        'heading' => 'No devices registered yet',
        'body' => 'Devices and equipment will appear here once they are registered.',
    ],
    'assets' => [
        'nav' => 'Asset register',
        'title' => 'Asset register',
        'search' => 'Search',
        'search_placeholder' => 'Search by tag, serial, brand or model',
        'export' => 'Export CSV',
        'columns' => [
            'tag' => 'Tag',
            'category' => 'Category',
            'brand_model' => 'Brand / model',
            'serial' => 'Serial number',
            'status' => 'Status',
            'holder' => 'Holder',
            'location' => 'City / center',
            'last_verified' => 'Last verified',
        ],
        'export_columns' => [
            'brand' => 'Brand',
            'model' => 'Model',
            'city' => 'City',
            'center' => 'Center',
            'purchase_price' => 'Purchase price',
            'currency' => 'Currency',
        ],
        'filters' => [
            'all_cities' => 'All cities',
            'all_categories' => 'All categories',
            'all_groups' => 'All groups',
            'all_holder_types' => 'All holder types',
            'category_group' => 'Category group',
            'holder_type' => 'Holder type',
            'show_retired' => 'Show retired',
        ],
        'empty' => [
            'heading' => 'No assets registered yet',
            'body' => 'Assets appear here once they are registered.',
        ],
        'no_matches' => 'No assets match these filters',
    ],
    'errors' => [
        'program_without_code' => 'This program has no code. Add a code to the program first.',
        'city_without_code' => 'This city has no usable code for an asset tag.',
        'tag_too_long' => 'The asset tag would be longer than 32 characters. Shorten the city or program code.',
        'duplicate_serial' => 'Another asset already has this serial number (:tag).',
        'center_outside_city' => 'This center is not in the chosen city.',
    ],
];
