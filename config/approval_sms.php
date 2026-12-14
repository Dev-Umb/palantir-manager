<?php

return [
    'enabled' => env('APPROVAL_SMS_ENABLED', false),
    'access_key' => env('APPROVAL_SMS_ACCESS_KEY'),
    'secret_key' => env('APPROVAL_SMS_SECRET_KEY'),
    'account' => env('APPROVAL_SMS_ACCOUNT', '8305ba5f'),
    'sign' => env('APPROVAL_SMS_SIGN', '北京探渊科技'),
    'templates' => [
        'approval' => env('APPROVAL_SMS_PENDING_TEMPLATE'),
        'progress' => env('APPROVAL_SMS_PROGRESS_TEMPLATE'),
        'approved' => env('APPROVAL_SMS_APPROVED_TEMPLATE'),
        'rejected' => env('APPROVAL_SMS_REJECTED_TEMPLATE'),
    ],
];
