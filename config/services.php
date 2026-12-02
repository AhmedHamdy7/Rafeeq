<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    /*
     * Firebase Cloud Messaging, HTTP v1 (D-0023). Read only when RAFEEQ_PUSH_DRIVER=fcm.
     *
     * `credentials` is the PATH to the Firebase service-account JSON — never its contents, and
     * never committed. The project id is read from that file when not given here.
     * iPhone delivery additionally needs the APNs auth key (.p8) uploaded into the Firebase
     * project (Project settings → Cloud Messaging → Apple app configuration); see DEPLOYMENT.md.
     */
    'fcm' => [
        'credentials' => env('FIREBASE_CREDENTIALS'),
        // The service-account JSON itself (or base64 of it), for a platform with no file to point at.
        'credentials_json' => env('FIREBASE_CREDENTIALS_JSON'),
        'project_id' => env('FIREBASE_PROJECT_ID'),
    ],

    /*
     * Google Maps Platform — the Routes API behind `RAFEEQ_GEO_ENGINE=google`
     * (`GoogleRoutesGeoEngine`). Restrict the key to the Routes API and to the server's IPs:
     * it is billed per call.
     */
    'google_maps' => [
        'key' => env('GOOGLE_MAPS_API_KEY'),
        // The dashboard's maps, in the browser. A separate key, restricted to the Maps
        // JavaScript API and the dashboard's domain (HTTP referrer). See AdminMaps.
        'browser_key' => env('GOOGLE_MAPS_BROWSER_KEY'),
        // Geocoding API, for the area check and the area backfill. Restrict it to the Geocoding API
        // and the server's IPs. Without it the areas the app sends are kept as sent.
        'server_key' => env('GOOGLE_MAPS_SERVER_KEY'),
        'geocoding_endpoint' => env('GOOGLE_GEOCODING_ENDPOINT', 'https://maps.googleapis.com/maps/api/geocode/json'),
        'places_endpoint' => env('GOOGLE_PLACES_ENDPOINT', 'https://places.googleapis.com/v1/places'),
    ],

    'akedly' => [
        'base_url' => env('AKEDLY_BASE_URL', 'https://api.akedly.io'),
        'api_key' => env('AKEDLY_API_KEY'),
        'pipeline_id' => env('AKEDLY_PIPELINE_ID'),
        'otp_language' => env('AKEDLY_OTP_LANGUAGE', 'ar'),
        'timeout_seconds' => (int) env('AKEDLY_TIMEOUT_SECONDS', 10),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
