<?php

return [
    // default message templates; placeholders {name} {due} {shop}
    'template' => [
        'reminder' => 'Dear {name}, greetings from {shop}. Your outstanding balance is {due}. Kindly clear it at your convenience. Thank you.',
        'birthday' => 'Dear {name}, warmest birthday wishes from all of us at {shop}! Have a wonderful day.',
        'anniversary' => 'Dear {name}, warm wishes on your wedding anniversary from all of us at {shop}!',
    ],
    'due_money' => ':amount',
    'due_gold' => ':grams g fine gold',
    'due_and' => ' and ',
    'err' => [
        'no_phone' => ':name has no valid mobile number.',
        'not_customer' => 'Customer not found.',
        'template' => 'Template not found.',
        'no_api' => 'WhatsApp Business is not connected or not active.',
        'confirm' => 'Please confirm before sending.',
        'empty' => 'The message cannot be empty.',
    ],
    'sent' => 'Sent to :ok, failed for :failed.',
    'logged' => 'Recorded.',
];
