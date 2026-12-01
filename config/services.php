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

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI', '/auth/google/callback'),
    ],

    'github' => [
        'client_id' => env('GITHUB_CLIENT_ID'),
        'client_secret' => env('GITHUB_CLIENT_SECRET'),
        'redirect' => env('GITHUB_REDIRECT_URI', '/auth/github/callback'),
    ],

    // AI grading with Claude. Without a key the rule-based mock grader is used.
    'anthropic' => [
        'key' => env('ANTHROPIC_API_KEY'),
        'grader_model' => env('ANTHROPIC_GRADER_MODEL', 'claude-opus-5-5'),
        'grader_effort' => env('ANTHROPIC_GRADER_EFFORT', 'medium'), // low | medium | high | xhigh | max
    ],

    // Certicode VS Code extension. Builds older than min_version (or old builds that send
    // no version) are flagged as outdated to the student. Bump it with every release that
    // the web app depends on.
    'vscode_extension' => [
        // The build in download_path. Downloads are saved as certicode-labs-<this>.vsix.
        // Keep it equal to certicode-labs-extension/package.json and the "filename" in
        // vercel.json; ExtensionDownloadNameTest checks all of them and the .vsix itself.
        'latest_version' => '1.11.6',
        // Older builds get a warning to update
        'min_version' => env('VSCODE_EXTENSION_MIN_VERSION', '1.11.4'),
        // Older builds are refused with 426 (RequireSupportedExtension); keep at or below min_version
        'required_version' => env('VSCODE_EXTENSION_REQUIRED_VERSION', '1.5.0'),
        'download_path' => 'downloads/certicode-labs.vsix',
    ],

    // Second opinion on the pre-lab camera check (App\Support\ServerFaceCount): the
    // api/face-count.js Vercel function counts the faces in the picture, and a count that
    // differs from the browser's flags the attempt. Off until FACE_COUNT_ENABLED=true.
    // FACE_COUNT_URL is the deployed function (https://<production domain>/api/face-count);
    // FACE_COUNT_SECRET must be set to the same random value on Laravel and on the function.
    'face_count' => [
        'enabled' => (bool) env('FACE_COUNT_ENABLED', false),
        'url' => env('FACE_COUNT_URL'),
        'secret' => env('FACE_COUNT_SECRET'),
        // Seconds. A cold function takes a few seconds; a timeout leaves the check unverified.
        'timeout' => (float) env('FACE_COUNT_TIMEOUT', 10),
    ],

    // Face enrollment and face matching (App\Support\FaceScan). Off until the face scan
    // function (api/face-analyze.js) is deployed: with it on, every student must scan their
    // face at sign-in and lab camera checks compare faces. The function shares the face
    // count's secret unless FACE_ANALYZE_SECRET is set.
    'face_scan' => [
        'enabled' => (bool) env('FACE_SCAN_ENABLED', false),
        'url' => env('FACE_ANALYZE_URL'),
        'secret' => env('FACE_ANALYZE_SECRET') ?: env('FACE_COUNT_SECRET'),
        // Seconds. A scan sends up to 8 pictures at about 0.75 s each, more on a cold start.
        'timeout' => (float) env('FACE_ANALYZE_TIMEOUT', 25),
    ],

    // Shared typing on group labs: teammates' edits travel between their editors over
    // Supabase Realtime. Both values are public by design (the publishable key, never a
    // secret one). Leave either empty and teammates work in their own copies.
    'team_sync' => [
        'supabase_url' => env('TEAM_SYNC_SUPABASE_URL'),
        'publishable_key' => env('TEAM_SYNC_SUPABASE_KEY'),
        // Each send counts against the Realtime message quota once for the sender and once
        // per teammate who receives it, so a longer wait stretches the quota
        'min_send_interval_ms' => (int) env('TEAM_SYNC_MIN_SEND_INTERVAL_MS', 400),
    ],

];
