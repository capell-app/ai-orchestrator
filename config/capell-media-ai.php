<?php

declare(strict_types=1);

$websiteProviderLicenceIdentity = env('CAPELL_MEDIA_AI_WEBSITE_PROVIDER_LICENCE_IDENTITY');
$websiteProviderLicenceTermsDigest = env('CAPELL_MEDIA_AI_WEBSITE_PROVIDER_LICENCE_TERMS_DIGEST');
$websiteProviderReceiptKeyIdentity = env('CAPELL_MEDIA_AI_WEBSITE_PROVIDER_RECEIPT_KEY_IDENTITY');
$websiteProviderReceiptSecret = env('CAPELL_MEDIA_AI_WEBSITE_PROVIDER_RECEIPT_SECRET');
$websiteSigningKeyIdentity = env('CAPELL_MEDIA_AI_WEBSITE_SIGNING_KEY_IDENTITY');
$websiteSigningSecret = env('CAPELL_MEDIA_AI_WEBSITE_SIGNING_SECRET');
$decodeList = static function (mixed $value): array {
    $decoded = is_string($value) && trim($value) !== '' ? json_decode($value, true) : null;

    return is_array($decoded) && array_is_list($decoded) ? $decoded : [];
};
$providerReceiptKeys = $decodeList(env('CAPELL_MEDIA_AI_WEBSITE_PROVIDER_RECEIPT_KEYS'));
$approvedLicences = $decodeList(env('CAPELL_MEDIA_AI_WEBSITE_APPROVED_LICENCES'));
$repositorySigningKeys = $decodeList(env('CAPELL_MEDIA_AI_WEBSITE_SIGNING_KEYS'));

return [
    'enabled' => true,
    'image_doctor' => [
        'driver' => env('CAPELL_MEDIA_AI_IMAGE_DOCTOR', 'null'),
        'rate_limit' => [
            'max_attempts' => (int) env('CAPELL_MEDIA_AI_IMAGE_DOCTOR_MAX_ATTEMPTS', 10),
            'decay_seconds' => (int) env('CAPELL_MEDIA_AI_IMAGE_DOCTOR_DECAY_SECONDS', 3600),
        ],
        'model' => env('CAPELL_MEDIA_AI_IMAGE_DOCTOR_MODEL'),
        'max_output_bytes' => (int) env('CAPELL_MEDIA_AI_MAX_OUTPUT_BYTES', 10485760),
        'max_alt_length' => (int) env('CAPELL_MEDIA_AI_MAX_ALT_LENGTH', 500),
        'max_caption_length' => (int) env('CAPELL_MEDIA_AI_MAX_CAPTION_LENGTH', 2000),
        'batch' => [
            'limit' => (int) env('CAPELL_MEDIA_AI_IMAGE_DOCTOR_BATCH_LIMIT', 50),
            'max_limit' => (int) env('CAPELL_MEDIA_AI_IMAGE_DOCTOR_BATCH_MAX_LIMIT', 100),
            'daily_quota_per_actor' => (int) env('CAPELL_MEDIA_AI_IMAGE_DOCTOR_BATCH_DAILY_QUOTA', 500),
            'daily_quota_per_site' => (int) env('CAPELL_MEDIA_AI_IMAGE_DOCTOR_BATCH_DAILY_SITE_QUOTA', 2000),
        ],
        // First-party HTTP image editing provider behind the Doctor image capability.
        // The endpoint must be HTTPS on an allow-listed host; the key is read from the
        // environment only and sent as a bearer token. Redirects are never followed.
        'provider' => [
            'driver' => env('CAPELL_MEDIA_AI_IMAGE_PROVIDER', 'none'),
            'endpoint' => env('CAPELL_MEDIA_AI_IMAGE_PROVIDER_ENDPOINT'),
            'api_key' => env('CAPELL_MEDIA_AI_IMAGE_PROVIDER_KEY'),
            'allowed_hosts' => env('CAPELL_MEDIA_AI_IMAGE_PROVIDER_ALLOWED_HOSTS', ''),
            'connect_timeout_seconds' => (int) env('CAPELL_MEDIA_AI_IMAGE_PROVIDER_CONNECT_TIMEOUT_SECONDS', 5),
            'timeout_seconds' => (int) env('CAPELL_MEDIA_AI_IMAGE_PROVIDER_TIMEOUT_SECONDS', 60),
            'max_request_bytes' => (int) env('CAPELL_MEDIA_AI_IMAGE_PROVIDER_MAX_REQUEST_BYTES', 10485760),
            'max_response_bytes' => (int) env('CAPELL_MEDIA_AI_IMAGE_PROVIDER_MAX_RESPONSE_BYTES', 20971520),
        ],
        'metadata_history_limit' => (int) env('CAPELL_MEDIA_AI_METADATA_HISTORY_LIMIT', 20),
        'ai_orchestrator' => [
            'module' => env('CAPELL_MEDIA_AI_ORCHESTRATOR_MODULE', 'media-ai'),
            'capability' => env('CAPELL_MEDIA_AI_ORCHESTRATOR_CAPABILITY', 'doctor-image'),
        ],
    ],
    'website_generator' => [
        'provider' => [
            'driver' => env('CAPELL_MEDIA_AI_WEBSITE_PROVIDER', 'unavailable'),
            'endpoint' => env('CAPELL_MEDIA_AI_WEBSITE_PROVIDER_ENDPOINT'),
            'request_key_identity' => env('CAPELL_MEDIA_AI_WEBSITE_PROVIDER_REQUEST_KEY_IDENTITY'),
            'request_secret' => env('CAPELL_MEDIA_AI_WEBSITE_PROVIDER_REQUEST_SECRET'),
            'receipt_keys' => $providerReceiptKeys !== [] ? $providerReceiptKeys : (is_string($websiteProviderReceiptKeyIdentity) && is_string($websiteProviderReceiptSecret) ? [[
                'identity' => $websiteProviderReceiptKeyIdentity, 'secret' => $websiteProviderReceiptSecret, 'active' => true, 'revoked' => false,
                'valid_from' => env('CAPELL_MEDIA_AI_WEBSITE_PROVIDER_RECEIPT_VALID_FROM', '2020-01-01T00:00:00+00:00'), 'valid_until' => env('CAPELL_MEDIA_AI_WEBSITE_PROVIDER_RECEIPT_VALID_UNTIL'),
            ]] : []),
            'release_version' => env('CAPELL_MEDIA_AI_WEBSITE_PROVIDER_RELEASE_VERSION'),
            'release_reference' => env('CAPELL_MEDIA_AI_WEBSITE_PROVIDER_RELEASE_REFERENCE'),
            'provider_identity' => env('CAPELL_MEDIA_AI_WEBSITE_PROVIDER_IDENTITY'),
            'model_identity' => env('CAPELL_MEDIA_AI_WEBSITE_MODEL_IDENTITY'),
            'licensing_policy_identity' => env('CAPELL_MEDIA_AI_WEBSITE_LICENSING_POLICY_IDENTITY'),
            'licensing_policy_digest' => env('CAPELL_MEDIA_AI_WEBSITE_LICENSING_POLICY_DIGEST'),
            'approved_licences' => $approvedLicences !== [] ? $approvedLicences : (is_string($websiteProviderLicenceIdentity) && trim($websiteProviderLicenceIdentity) !== ''
                && is_string($websiteProviderLicenceTermsDigest) && preg_match('/\A[a-f0-9]{64}\z/', $websiteProviderLicenceTermsDigest) === 1
                    ? [['identity' => $websiteProviderLicenceIdentity, 'terms_digest' => $websiteProviderLicenceTermsDigest, 'active' => true, 'revoked' => false, 'valid_from' => env('CAPELL_MEDIA_AI_WEBSITE_LICENCE_VALID_FROM', '2020-01-01T00:00:00+00:00'), 'valid_until' => env('CAPELL_MEDIA_AI_WEBSITE_LICENCE_VALID_UNTIL'), 'attribution_required' => (bool) env('CAPELL_MEDIA_AI_WEBSITE_LICENCE_ATTRIBUTION_REQUIRED', false), 'jurisdictions' => array_values(array_filter(array_map(trim(...), explode(',', (string) env('CAPELL_MEDIA_AI_WEBSITE_LICENCE_JURISDICTIONS', 'GB')))))]]
                    : []),
            'connect_timeout_seconds' => (int) env('CAPELL_MEDIA_AI_WEBSITE_PROVIDER_CONNECT_TIMEOUT_SECONDS', 5),
            'timeout_seconds' => (int) env('CAPELL_MEDIA_AI_WEBSITE_PROVIDER_TIMEOUT_SECONDS', 120),
            'max_response_bytes' => (int) env('CAPELL_MEDIA_AI_WEBSITE_PROVIDER_MAX_RESPONSE_BYTES', 40000000),
        ],
        'repository' => [
            'disk' => env('CAPELL_MEDIA_AI_WEBSITE_DISK'),
            'prefix' => env('CAPELL_MEDIA_AI_WEBSITE_PREFIX', 'media-ai/website-generator'),
            'active_signing_key_identity' => $websiteSigningKeyIdentity,
            'signing_keys' => $repositorySigningKeys !== [] ? $repositorySigningKeys : (is_string($websiteSigningKeyIdentity) && is_string($websiteSigningSecret) ? [[
                'identity' => $websiteSigningKeyIdentity, 'secret' => $websiteSigningSecret, 'active' => true, 'revoked' => false,
                'valid_from' => env('CAPELL_MEDIA_AI_WEBSITE_SIGNING_VALID_FROM', '2020-01-01T00:00:00+00:00'), 'valid_until' => env('CAPELL_MEDIA_AI_WEBSITE_SIGNING_VALID_UNTIL'),
            ]] : []),
        ],
    ],
];
