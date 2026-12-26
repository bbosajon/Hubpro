<?php

return [
    'enabled' => false, // keep false until checkout charges these fees
    'timezone' => 'Africa/Kampala',
    'instant_cutoff' => '20:00',
    'working_days' => [1, 2, 3, 4, 5, 6], // 1 = Monday, 7 = Sunday
    'rush_hours' => [['07:00', '09:00'], ['17:00', '20:00']],
    'rush_fee' => 2000,
];
