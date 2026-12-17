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
        'token' => env('POSTMARK_TOKEN'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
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

    // Leads Finder: Google Maps Scraper on Apify (free monthly credit, no card).
    'apify' => [
        'token' => env('APIFY_TOKEN'),
        'actor' => env('APIFY_ACTOR', 'compass~crawler-google-places'),
        'max_places_per_search' => (int) env('APIFY_MAX_PLACES_PER_SEARCH', 10),
        // Keep false: runs are capped at the remaining free credit.
        'allow_paid_usage' => (bool) env('APIFY_ALLOW_PAID_USAGE', false),
    ],

    // Leads Finder: B2B/niche leads (distributor, supplier, dst. — bisnis
    // yang tidak nongol rapi lewat kategori Google Maps) via Serper.dev, Google
    // Search wrapper. Beda dari Apify: kuota gratis SEKALI seumur akun (bukan
    // bulanan). Angka default dari halaman harga pihak ketiga per Desember
    // 2026 — cek ulang di serper.dev/pricing kalau sudah lama tidak dipakai.
    // Meta (Facebook Page + Instagram) for Konten Sosial. App ID/secret can
    // also be filled in from the backoffice; the backoffice value wins.
    'meta' => [
        'app_id' => env('META_APP_ID'),
        'app_secret' => env('META_APP_SECRET'),
        'graph_version' => env('META_GRAPH_VERSION', 'v27.0'),
    ],

    // Google Drive/Sheets (read-only, files shared "anyone with the link")
    // for Konten Sosial media folders and the content-calendar import.
    'google_drive' => [
        'api_key' => env('GOOGLE_API_KEY'),
    ],

    'serper' => [
        'api_key' => env('SERPER_API_KEY'),
        'free_lifetime_cap' => (int) env('SERPER_FREE_CAP', 2500),
        'allow_paid_usage' => (bool) env('SERPER_ALLOW_PAID_USAGE', false),
    ],

    'whatsapp' => [
        'api_url' => env('WHATSAPP_API_URL'),
        'token' => env('WHATSAPP_TOKEN'),
        'delay' => env('WHATSAPP_DELAY', 0),
    ],

    'cloudinary' => [
        'cloud_name' => env('CLOUDINARY_CLOUD_NAME'),
        'api_key' => env('CLOUDINARY_API_KEY'),
        'api_secret' => env('CLOUDINARY_API_SECRET'),
    ],

    // Client Screening: the public Notion database the service catalog is
    // synced from, where the landing page form lives (invite links point
    // there), and who is emailed when a client submits.
    'rate_card' => [
        'notion_site' => env('RATE_CARD_NOTION_SITE', 'https://viridian-tv-cc3.notion.site'),
        'space_id' => env('RATE_CARD_SPACE_ID', 'e37c6d2f-09d1-8126-87ab-0003467dfea3'),
        'collection_id' => env('RATE_CARD_COLLECTION_ID', '360c6d2f-09d1-81fc-9f22-000b719ab543'),
        'view_id' => env('RATE_CARD_VIEW_ID', '360c6d2f-09d1-8183-b179-000cfd7bc864'),
    ],

    'screening' => [
        'form_url' => env('SCREENING_FORM_URL', 'https://jcdigital.co.id/konsultasi-kebutuhan'),
        'form_url_en' => env('SCREENING_FORM_URL_EN', 'https://jcdigital.co.id/en/konsultasi-kebutuhan'),
        'notify_email' => env('SCREENING_NOTIFY_EMAIL', 'contact@jcdigital.co.id'),
        'invite_days' => (int) env('SCREENING_INVITE_DAYS', 30),
    ],

    // Daily email listing each active subscription whose next due date is
    // coming up (see subscriptions:send-due-reminders).
    // Replies to a proposal shared by email go to the company inbox.
    'proposal_share' => [
        'reply_to' => env('PROPOSAL_SHARE_REPLY_TO', 'contact@jcdigital.co.id'),
    ],

    'subscription_reminder' => [
        'recipient' => env('SUBSCRIPTION_REMINDER_EMAIL', 'contact@jcdigital.co.id'),
        'days_before' => (int) env('SUBSCRIPTION_REMINDER_DAYS', 30),
    ],

];
