<?php

return [
    'web_enabled' => filter_var(env('QUOTATION_WEB_ENABLED', false), FILTER_VALIDATE_BOOL),
    'excel_assistant' => [
        'enabled' => env('QUOTATION_EXCEL_ENABLED', true),
        'max_file_bytes' => 20 * 1024 * 1024,
        'python_bin' => env('QUOTATION_PYTHON_BIN', 'python3'),
        'soffice_bin' => env('QUOTATION_SOFFICE_BIN', 'soffice'),
        'search_provider' => env('QUOTATION_SEARCH_PROVIDER', 'bing_rss'),
        'search_api_key' => env('QUOTATION_SEARCH_API_KEY'),
        'fx_endpoints' => [
            'https://open.er-api.com/v6/latest/{base}',
            'https://api.frankfurter.app/latest?from={base}&to={quote}',
        ],
    ],
    'market_hosts' => ['www.mysteel.com', 'mysteel.com', 'www.steelhome.cn', 'steelhome.cn', 'www.lgmi.com', 'lgmi.com', 'www.96369.net', '96369.net'],
];
