<?php

/*
|--------------------------------------------------------------------------
| Module 3: Food Storage & Inventory Location settings
|--------------------------------------------------------------------------
|
| Business rules for storage locations live here so they can be changed
| without editing controllers, services or views.
|
*/

return [

    // Storage types staff can choose when adding a location. To support a
    // new type (for example "Chiller Drawer"), add one line here.
    // 'temperature' => true lets staff set temperature limits for the type
    // and record manual temperature readings.
    'types' => [
        'Freezer' => ['temperature' => true],
        'Refrigerator' => ['temperature' => true],
        'Dry Storage' => ['temperature' => false],
    ],

    // Warn when a location's capacity usage reaches this percentage.
    'capacity_warning_percent' => (int) env('STORAGE_CAPACITY_WARNING_PERCENT', 80),

    // Accepted range for manual temperature readings and limits, in °C.
    // Anything outside it is treated as a typing error.
    'temperature_range' => ['min' => -50, 'max' => 60],

    // Rows per page on the storage tables.
    'per_page' => 10,
    'history_per_page' => 15,

];
