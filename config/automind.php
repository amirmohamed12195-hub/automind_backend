<?php

return [
    'api_version' => env('API_VERSION', '1.0.0'),
    'allow_demo_seeding' => (bool) env('ALLOW_DEMO_SEEDING', false),
    'social_login_enabled' => (bool) env('SOCIAL_LOGIN_ENABLED', false),
    'push_notifications_enabled' => (bool) env('PUSH_NOTIFICATIONS_ENABLED', false),
    'apple_android_application_id' => env('ANDROID_APPLICATION_ID', 'com.automind.ai'),
    'diagnostic_prompt_version' => 'diagnostic-v4',
    'diagnostic_schema_version' => 'diagnostic-report-v1',
    'disclaimer_version' => '2026-07-19',
    'disclaimer' => [
        'en' => 'This AI result is an estimate and does not replace an inspection by a qualified automotive technician.',
        'ar' => 'هذا التقرير تقديري، ويساعدك على فهم المشكلة. لا يغني عن فحص السيارة لدى فني مؤهل.',
    ],
    'estimate_disclaimer' => [
        'en' => 'This is an expected market range, not a repair quote. Inspection may change the required work.',
        'ar' => 'هذه تكلفة تقريبية حسب أسعار السوق. السعر النهائي وما تحتاجه السيارة من إصلاح يتحددان بعد الفحص.',
    ],
    'media' => [
        'disk' => env('PRIVATE_FILESYSTEM_DISK', 'local'),
        'max_image_bytes' => (int) env('DIAGNOSIS_MAX_IMAGE_BYTES', 10485760),
        'max_audio_bytes' => (int) env('DIAGNOSIS_MAX_AUDIO_BYTES', 15728640),
        'max_image_dimension' => (int) env('DIAGNOSIS_MAX_IMAGE_DIMENSION', 6000),
        'provider_image_max_dimension' => (int) env('PROVIDER_IMAGE_MAX_DIMENSION', 2048),
        'signed_url_ttl_minutes' => (int) env('SIGNED_URL_TTL_MINUTES', 10),
        'clamav_command' => env('CLAMAV_COMMAND'),
        'ffmpeg_path' => env('FFMPEG_PATH', 'ffmpeg'),
        'ffprobe_path' => env('FFPROBE_PATH', 'ffprobe'),
    ],
    'vehicle_catalog_images' => [
        'disk' => env('VEHICLE_IMAGE_DISK', 'public'),
        'width' => (int) env('VEHICLE_IMAGE_WIDTH', 960),
        'max_bytes' => (int) env('VEHICLE_IMAGE_MAX_BYTES', 5242880),
        'download_delay_ms' => (int) env('VEHICLE_IMAGE_DOWNLOAD_DELAY_MS', 250),
        'wikimedia_api_url' => env('WIKIMEDIA_COMMONS_API_URL', 'https://commons.wikimedia.org/w/api.php'),
        'user_agent' => env('WIKIMEDIA_USER_AGENT', 'AutoMindVehicleCatalog/1.0 (https://automind-ai.net; support@automind-ai.net)'),
    ],
    'price_search_ttl_days' => (int) env('PRICE_SEARCH_TTL_DAYS', 7),
    'price_source_max_age_days' => (int) env('PRICE_SOURCE_MAX_AGE_DAYS', 30),
    'queue' => [
        'critical' => ['billing', 'media-processing', 'diagnostic-ai', 'price-search', 'notifications', 'maintenance-reminders'],
        'stale_after_seconds' => (int) env('QUEUE_STALE_AFTER_SECONDS', 90),
        'diagnostic_redispatch_after_seconds' => (int) env('DIAGNOSTIC_REDISPATCH_AFTER_SECONDS', 90),
        'worker_timeout_seconds' => (int) env('QUEUE_WORKER_TIMEOUT_SECONDS', 240),
    ],
    'retention' => [
        'raw_media_days' => (int) env('RAW_MEDIA_RETENTION_DAYS', 30),
        'ai_metadata_days' => (int) env('AI_METADATA_RETENTION_DAYS', 90),
        'audit_days' => (int) env('AUDIT_RETENTION_DAYS', 365),
        'deleted_account_grace_days' => (int) env('DELETED_ACCOUNT_GRACE_DAYS', 30),
    ],
];
