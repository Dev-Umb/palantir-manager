<?php

return [
    'max_items' => 500,
    'max_submission_bytes' => 1073741824,
    'categories' => ['加油费', '高速过路费', '住宿费', '交通费', '停车维保费', '餐饮招待费', '邮寄物流费', '通信话费', '办公打印费', '其他费用'],
    'voucher_labels' => ['电子发票', '快递发货单', '微信支付', '纸质收据'],
    'text_batch_size' => max(1, min(12, (int) env('REIMBURSEMENT_EVIDENCE_TEXT_BATCH_SIZE', 12))),
    'render_slots' => max(1, min(12, (int) env('REIMBURSEMENT_EVIDENCE_RENDER_SLOTS', 4))),
    'render_scale' => (int) env('REIMBURSEMENT_EVIDENCE_RENDER_SCALE', 1500),
    'render_quality' => (int) env('REIMBURSEMENT_EVIDENCE_RENDER_QUALITY', 75),
    'types' => ['住宿费', '加油费', '话费', '高速费', '差旅交通', '客户招待', '办公采购', '其他'],
    'batch_text_model' => env('REIMBURSEMENT_EVIDENCE_TEXT_MODEL', 'deepseek-flash'),
    'batch_vision_model' => env('REIMBURSEMENT_EVIDENCE_VISION_MODEL', 'deepseek-flash'),
    'vision_fallback_model' => env('REIMBURSEMENT_EVIDENCE_VISION_FALLBACK_MODEL', env('AIMON_MODEL', 'gpt-6-astra')),
    'stale_minutes' => max(5, (int) env('REIMBURSEMENT_EVIDENCE_STALE_MINUTES', 8)),
    'max_ai_bytes' => min(104857600, (int) env('REIMBURSEMENT_EVIDENCE_MAX_AI_BYTES', 104857600)),
    'batch_enabled' => env('REIMBURSEMENT_BATCH_ENABLED', false),
    'batch_memory_path' => env('REIMBURSEMENT_BATCH_MEMORY_PATH', '/run/palantir-invoices'),
    'wechat_template' => env('REIMBURSEMENT_WECHAT_TEMPLATE', ''),
    'wechat_state' => env('REIMBURSEMENT_WECHAT_STATE', 'formal'),
    'wechat_title_field' => env('REIMBURSEMENT_WECHAT_TITLE_FIELD', 'thing1'),
    'wechat_status_field' => env('REIMBURSEMENT_WECHAT_STATUS_FIELD', 'phrase2'),
];
