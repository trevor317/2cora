<?php
/**
 * Messaging configuration
 */

$config['messaging'] = [
    'providers' => [
        'africas_talking' => [
            'username' => 'sandbox', // Update for prod
            'api_key'  => 'your_key',
            'from'     => 'CORA_COL'
        ]
    ],
    'defaults' => [
        'provider' => 'africas_talking'
    ],
    'constraints' => [
        'max_messages_per_7_days' => 5,
        'quiet_hours_start'       => 22, // 10 PM
        'quiet_hours_end'         => 7  // 7 AM
    ]
];
