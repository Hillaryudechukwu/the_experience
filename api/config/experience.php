<?php

/**
 * WAYOA — engine configuration.
 *
 * Scoring weights, journey playbooks and freshness policy live here rather than
 * in controllers or the UI (spec s6.1: "Weights should be configurable,
 * testable and eventually personalised").
 */
return [

    /*
     * Per-address ceiling for the API, on top of the per-traveller limit. CI's
     * browser suite runs every test from one address and raises it; production
     * keeps the default.
     */
    'rate_limits' => [
        'api_per_ip_per_minute' => (int) env('API_RATE_LIMIT_PER_IP', 300),
    ],

    /*
     * Traveller-facing name lives in APP_NAME. The tagline and description are
     * presentation copy for the privacy page and any other server-rendered surface.
     */
    'brand' => [
        'tagline' => 'Know where to go.',
        'description' => env('APP_NAME', 'WAYOA').' helps travellers discover, plan and book experiences that fit their journey.',
        // Country-neutral listing. Google reads this from the public HTML; the stores already have the app.
        'app_store_url' => 'https://apps.apple.com/app/id6822037408',
    ],

    'engine_version' => 'score-v1.4',

    'scoring' => [
        /*
         * Component weights from spec s6.1. They must sum to 1.0; the scorer
         * asserts this at boot so an experiment cannot silently skew ranking.
         */
        'weights' => [
            'personal_interest_fit' => 0.20,
            'journey_purpose_fit' => 0.20,
            'quality_confidence' => 0.15,
            'uniqueness' => 0.10,
            'current_time_fit' => 0.10,
            'location_convenience' => 0.10,
            'value' => 0.05,
            'weather_fit' => 0.05,
            'companion_fit' => 0.05,
        ],

        /* Hard filters are applied before scoring — they are never traded off. */
        'hard_filters' => [
            'respect_opening_hours' => true,
            'respect_time_window' => true,
            'respect_accessibility' => true,
            'respect_avoid_list' => true,
            'exclude_completed' => true,
        ],

        'cache_ttl_seconds' => 300,
        'max_candidates' => 400,

        /*
         * Mood is a bounded re-rank after the nine components, in the same
         * spirit as name relevance. It is not a tenth weight: a weight would
         * shrink journey purpose even when nobody has chosen a mood.
         * 0 turns the blend off and leaves score-v1.3 order intact.
         */
        'mood_blend' => (float) env('SCORING_MOOD_BLEND', 0.22),

        /* When false, Discover ignores the live intent row. */
        'use_live_intent' => (bool) env('SCORING_USE_LIVE_INTENT', true),
    ],

    'interests' => [
        'history', 'food', 'culture', 'architecture', 'nature', 'art', 'music',
        'shopping', 'nightlife', 'sport', 'photography', 'wellness', 'family',
        'adventure', 'local_life',
    ],

    'moods' => [
        'adventurous', 'relaxed', 'romantic', 'curious', 'hungry',
        'social', 'inspired', 'energetic', 'different',
    ],

    'time_windows' => [60, 120, 180, 300, 600],

    /*
     * Date night: an evening for two, planned for tonight or a later date.
     * Stops run in this order; the opener only goes in when the evening is
     * long enough to hold it without squeezing dinner.
     */
    'date_night' => [
        'default_start' => '19:00',
        'default_duration_minutes' => 240,
        'latest_end' => '23:30',
        'min_tonight_minutes' => 90,
        'max_days_ahead' => 90,
        'opener_min_evening_minutes' => 180,
        'max_nightcap_travel_minutes' => 15,
        /* A saved evening gets one nudge on the day, at this local time or two
           hours before the first stop, whichever comes first. */
        'reminder_at' => '15:00',
        'stops' => [
            'opener' => ['categories' => ['romantic', 'culture', 'nature', 'iconic'], 'min' => 45, 'max' => 75],
            /* A market is tagged as food but is not a meal. */
            'dinner' => ['categories' => ['food_experience'], 'exclude_kinds' => ['market'], 'min' => 75, 'max' => 120],
            'nightcap' => ['categories' => ['nightlife'], 'min' => 45, 'max' => 60],
        ],
        /* Per person, in the minor unit of the destination's currency. */
        'budgets' => ['low' => 3000, 'relaxed' => 7500, 'splurge' => null],
    ],

    /*
     * Explore my city: what is on, and what is always good, wherever the phone
     * is. The phone is matched to the nearest covered city within this reach;
     * past it, the city is offered for activation instead.
     */
    'explore_city' => [
        'match_radius_metres' => 30000,
        /* How far a district may be from the city it is named after. */
        'candidate_radius_metres' => 50000,
        'events_radius_km' => 15,
        'events_limit' => 20,
        /* Listings change slowly and the provider meters by the day. */
        'events_cache_seconds' => 1800,
        /* One visit counts as one open, however often the app asks again. */
        'opened_dedupe_seconds' => 600,
        'section_size' => 6,
        'neighbourhoods' => 3,
        'per_neighbourhood' => 3,
    ],

    /*
     * Reason-for-travel playbooks (spec s3.5). Each playbook biases ranking;
     * none of them can override a hard constraint.
     */
    'playbooks' => [
        'holiday' => [
            'label' => 'Holiday / city break',
            'interest_boost' => [],
            'tag_boost' => ['iconic' => 10, 'must_experience' => 10, 'local_favourite' => 5],
            'tag_penalty' => [],
            'max_travel_minutes' => 45,
            'preferred_duration_minutes' => 120,
            'goals' => ['balanced_highlights', 'good_food'],
        ],
        'business' => [
            'label' => 'Business trip',
            'interest_boost' => ['food' => 10, 'architecture' => 5],
            'tag_boost' => ['quick_experience' => 25, 'food_experience' => 15, 'iconic' => 10],
            'tag_penalty' => ['full_day' => -45, 'adventure' => -15],
            'max_travel_minutes' => 25,
            'preferred_duration_minutes' => 75,
            'goals' => ['close_to_base', 'low_travel_uncertainty', 'evening_friendly', 'client_dining'],
        ],
        'conference' => [
            'label' => 'Conference or trade event',
            'interest_boost' => ['culture' => 5, 'food' => 10],
            'tag_boost' => ['quick_experience' => 25, 'iconic' => 15, 'food_experience' => 10],
            'tag_penalty' => ['full_day' => -50],
            'max_travel_minutes' => 30,
            'preferred_duration_minutes' => 90,
            'goals' => ['fits_programme_gaps', 'networking_friendly', 'destination_highlight'],
        ],
        'honeymoon' => [
            'label' => 'Honeymoon',
            'interest_boost' => ['food' => 10, 'nature' => 10, 'photography' => 10],
            'tag_boost' => ['romantic' => 40, 'hidden_gem' => 10],
            'tag_penalty' => ['family' => -20, 'nightlife' => -10],
            'max_travel_minutes' => 50,
            'preferred_duration_minutes' => 150,
            'goals' => ['romantic', 'scenic', 'memorable_dining', 'small_group'],
        ],
        'anniversary' => [
            'label' => 'Anniversary',
            'interest_boost' => ['food' => 10, 'culture' => 5],
            'tag_boost' => ['romantic' => 35, 'culture' => 10],
            'tag_penalty' => ['family' => -15],
            'max_travel_minutes' => 45,
            'preferred_duration_minutes' => 140,
            'goals' => ['romantic', 'memorable_dining', 'scenic'],
        ],
        'birthday' => [
            'label' => 'Birthday trip',
            'interest_boost' => ['food' => 10, 'nightlife' => 10],
            'tag_boost' => ['food_experience' => 15, 'nightlife' => 15],
            'tag_penalty' => [],
            'max_travel_minutes' => 40,
            'preferred_duration_minutes' => 120,
            'goals' => ['celebratory', 'social'],
        ],
        'family' => [
            'label' => 'Family holiday',
            'interest_boost' => ['family' => 25, 'nature' => 5],
            'tag_boost' => ['family' => 40, 'beginner_friendly' => 10],
            'tag_penalty' => ['nightlife' => -60, 'adventure' => -10],
            'max_travel_minutes' => 30,
            'preferred_duration_minutes' => 100,
            'goals' => ['age_appropriate', 'interactive', 'short_queues', 'food_and_toilets'],
        ],
        'visiting_friends' => [
            'label' => 'Visiting friends/family',
            'interest_boost' => ['local_life' => 15, 'food' => 10],
            'tag_boost' => ['local_favourite' => 25, 'hidden_gem' => 10],
            'tag_penalty' => ['iconic' => -10],
            'max_travel_minutes' => 40,
            'preferred_duration_minutes' => 110,
            'goals' => ['local_life', 'social'],
        ],
        'romantic' => [
            'label' => 'Romantic getaway',
            'interest_boost' => ['food' => 10, 'photography' => 5],
            'tag_boost' => ['romantic' => 40],
            'tag_penalty' => ['family' => -20],
            'max_travel_minutes' => 45,
            'preferred_duration_minutes' => 140,
            'goals' => ['romantic', 'scenic'],
        ],
        'solo' => [
            'label' => 'Solo adventure',
            'interest_boost' => ['culture' => 10, 'local_life' => 10],
            'tag_boost' => ['hidden_gem' => 15, 'culture' => 10, 'free' => 5],
            'tag_penalty' => [],
            'max_travel_minutes' => 50,
            'preferred_duration_minutes' => 120,
            'goals' => ['safety_conscious', 'reflective', 'flexible_pace', 'optional_social'],
        ],
        'backpacking' => [
            'label' => 'Backpacking',
            'interest_boost' => ['local_life' => 15, 'adventure' => 10],
            'tag_boost' => ['free' => 30, 'hidden_gem' => 15, 'local_favourite' => 10],
            'tag_penalty' => [],
            'max_travel_minutes' => 60,
            'preferred_duration_minutes' => 150,
            'goals' => ['budget_first', 'local_life'],
        ],
        'cultural' => [
            'label' => 'Cultural exploration',
            'interest_boost' => ['culture' => 20, 'history' => 15, 'art' => 10],
            'tag_boost' => ['culture' => 25, 'must_experience' => 10],
            'tag_penalty' => ['shopping' => -10],
            'max_travel_minutes' => 50,
            'preferred_duration_minutes' => 150,
            'goals' => ['depth', 'context'],
        ],
        'food' => [
            'label' => 'Food-focused trip',
            'interest_boost' => ['food' => 30, 'local_life' => 10],
            'tag_boost' => ['food_experience' => 45, 'local_favourite' => 15],
            'tag_penalty' => [],
            'max_travel_minutes' => 45,
            'preferred_duration_minutes' => 120,
            'goals' => ['authentic_food', 'market_and_producers'],
        ],
        'pilgrimage' => [
            'label' => 'Religious or pilgrimage travel',
            'interest_boost' => ['history' => 10, 'culture' => 15],
            'tag_boost' => ['culture' => 20],
            'tag_penalty' => ['nightlife' => -60],
            'max_travel_minutes' => 60,
            'preferred_duration_minutes' => 150,
            'goals' => ['reflective', 'respectful_timing'],
        ],
        'education' => [
            'label' => 'Education',
            'interest_boost' => ['culture' => 15, 'history' => 15],
            'tag_boost' => ['culture' => 20, 'free' => 10],
            'tag_penalty' => [],
            'max_travel_minutes' => 45,
            'preferred_duration_minutes' => 150,
            'goals' => ['learning', 'budget_aware'],
        ],
        'medical' => [
            'label' => 'Medical travel',
            'interest_boost' => ['wellness' => 20, 'nature' => 10],
            'tag_boost' => ['quick_experience' => 20, 'free' => 10],
            'tag_penalty' => ['adventure' => -40, 'nightlife' => -40],
            'max_travel_minutes' => 20,
            'preferred_duration_minutes' => 60,
            'goals' => ['low_effort', 'close_to_base', 'restful'],
        ],
        'relocation' => [
            'label' => 'Relocation research',
            'interest_boost' => ['local_life' => 30],
            'tag_boost' => ['local_favourite' => 30, 'free' => 10],
            'tag_penalty' => ['iconic' => -25],
            'max_travel_minutes' => 60,
            'preferred_duration_minutes' => 120,
            'goals' => ['neighbourhood_feel', 'everyday_living', 'parks_and_services'],
        ],
        'shopping' => [
            'label' => 'Shopping',
            'interest_boost' => ['shopping' => 30],
            'tag_boost' => ['shopping' => 40],
            'tag_penalty' => [],
            'max_travel_minutes' => 35,
            'preferred_duration_minutes' => 120,
            'goals' => ['retail_districts', 'markets'],
        ],
        'sports_event' => [
            'label' => 'Sports event',
            'interest_boost' => ['sport' => 25, 'food' => 10],
            'tag_boost' => ['quick_experience' => 15, 'local_favourite' => 10],
            'tag_penalty' => ['full_day' => -45],
            'max_travel_minutes' => 30,
            'preferred_duration_minutes' => 90,
            'goals' => ['fixture_is_anchor', 'pre_match_atmosphere', 'transport_buffer'],
        ],
        'festival' => [
            'label' => 'Concert or festival',
            'interest_boost' => ['music' => 25, 'food' => 10],
            'tag_boost' => ['nightlife' => 20, 'quick_experience' => 10],
            'tag_penalty' => ['full_day' => -35],
            'max_travel_minutes' => 35,
            'preferred_duration_minutes' => 90,
            'goals' => ['event_is_anchor', 'late_transport'],
        ],
        'photography' => [
            'label' => 'Photography trip',
            'interest_boost' => ['photography' => 30, 'architecture' => 15],
            'tag_boost' => ['iconic' => 15, 'hidden_gem' => 15],
            'tag_penalty' => [],
            'max_travel_minutes' => 55,
            'preferred_duration_minutes' => 120,
            'goals' => ['golden_hour', 'viewpoints'],
        ],
        'retreat' => [
            'label' => 'Personal retreat',
            'interest_boost' => ['wellness' => 30, 'nature' => 20],
            'tag_boost' => ['free' => 10],
            'tag_penalty' => ['nightlife' => -50],
            'max_travel_minutes' => 45,
            'preferred_duration_minutes' => 150,
            'goals' => ['restful', 'reflective', 'nature'],
        ],
        'layover' => [
            'label' => 'Layover',
            'interest_boost' => [],
            'tag_boost' => ['quick_experience' => 45, 'iconic' => 20],
            'tag_penalty' => ['full_day' => -80, 'half_day' => -40, 'book_ahead' => -30],
            'max_travel_minutes' => 40,
            'preferred_duration_minutes' => 60,
            'goals' => ['return_buffer', 'luggage_aware', 'high_value_short'],
        ],
        'other' => [
            'label' => 'Something else',
            'interest_boost' => [],
            'tag_boost' => [],
            'tag_penalty' => [],
            'max_travel_minutes' => 45,
            'preferred_duration_minutes' => 120,
            'goals' => [],
        ],
    ],

    /*
     * Data freshness policy (spec s22.1). Anything past its TTL is surfaced to
     * the client as stale rather than presented as current truth.
     */
    'freshness' => [
        'static' => ['ttl_seconds' => 2592000, 'label' => 'Rarely changes'],
        'semi_dynamic' => ['ttl_seconds' => 86400,   'label' => 'Checked daily'],
        'highly_dynamic' => ['ttl_seconds' => 900,     'label' => 'Checked live'],
    ],

    /*
     * Shared outbound HTTP policy. Several sources this product depends on are
     * free, community-run infrastructure whose usage policies require an
     * identifying agent string and restrained request rates.
     */
    /*
     * The paywall, and whether it is actually closed.
     *
     * Closed by default: setup is free and everything after it needs a paid
     * month. An environment that has to run the product without the stores —
     * local development, the test suite, CI's browser job — opens it
     * explicitly with BILLING_ENFORCED=false, so forgetting the variable in
     * production cannot give the product away.
     */
    'billing' => [
        'enforced' => (bool) env('BILLING_ENFORCED', true),
        /*
         * Signed-in accounts that get full access without a purchase, for
         * testing on a real device before the store can sell the month.
         * Comma-separated emails. Register the account before adding it here,
         * so nobody else can sign up with that address first.
         */
        'tester_emails' => array_values(array_filter(array_map(
            fn (string $email) => mb_strtolower(trim($email)),
            explode(',', (string) env('BILLING_TESTER_EMAILS', '')),
        ))),
        /* A renewal's notification lands seconds after the period it
           extends has ended; a renewing subscription stays open this long
           past paid_until so that gap never shows the paywall. */
        'renewal_leeway_seconds' => (int) env('BILLING_RENEWAL_LEEWAY_SECONDS', 300),
        'price_minor' => (int) env('BILLING_PRICE_MINOR', 199),
        'currency' => env('BILLING_CURRENCY', 'GBP'),
        'products' => [
            'apple' => env('BILLING_APPLE_PRODUCT', 'wayoa.monthly'),
            'google' => env('BILLING_GOOGLE_PRODUCT', 'wayoa_monthly'),
        ],

        /*
         * Store credentials. Every one of these is absent by default, and
         * every verifier refuses when its own is missing — a billing endpoint
         * that degrades to trusting its input when misconfigured is worse
         * than one that stops.
         */
        'apple' => [
            'bundle_id' => env('APPLE_BUNDLE_ID'),
            'issuer_id' => env('APPLE_ISSUER_ID'),
            'key_id' => env('APPLE_KEY_ID'),
            'private_key' => env('APPLE_PRIVATE_KEY'),
            'app_apple_id' => env('APPLE_APP_APPLE_ID'),
            /* Apple's own root. Without it a chain can be checked for
               self-consistency and nothing more, which proves only that
               somebody signed the token. */
            'root_certificate' => env('APPLE_ROOT_CERTIFICATE'),
            /* App Review and TestFlight buy in the sandbox even against the
               production build, and Apple rejects apps whose production
               server refuses those receipts. */
            'accept_sandbox' => (bool) env('APPLE_ACCEPT_SANDBOX', true),
        ],

        'google' => [
            'package_name' => env('GOOGLE_PLAY_PACKAGE_NAME'),
            'service_account_json' => env('GOOGLE_PLAY_SERVICE_ACCOUNT_JSON'),
            'pubsub_audience' => env('GOOGLE_PUBSUB_AUDIENCE'),
            /* The service account on the push subscription. The audience says
               which endpoint a token is for; this says who sent it. */
            'pubsub_service_account' => env('GOOGLE_PUBSUB_SERVICE_ACCOUNT'),
        ],
    ],

    'http' => [
        'user_agent' => env('EXPERIENCE_HTTP_USER_AGENT', 'WAYOA/1.0'),
        'contact_email' => env('CONTACT_EMAIL'),
        'rate_limits' => [
            'default' => 60,
            'osm' => 20,          // Overpass is a shared community resource
            'nominatim' => 55,    // policy is 1 req/sec
            'osrm' => 60,
            'wikimedia' => 200,
            'wikivoyage' => 100,
            'foursquare' => 60,
            'google_places' => 300,
            'frankfurter' => 60,
            /* Commercial APIs meter by contract rather than by goodwill, so
               this is a ceiling we set until they tell us theirs. */
            'getyourguide' => 60,
            'viator' => 60,
            'tiqets' => 60,
            /* Ticketmaster's free tier allows 5 requests a second and 5,000 a day. */
            'ticketmaster' => 120,
        ],
    ],

    /* Canonical place data (spec s9.2, s11). */
    'place_data' => [
        'driver' => env('EXPERIENCE_PLACE_DATA_DRIVER', 'osm'),   // osm | google
        'osm' => [
            'overpass_url' => env('OVERPASS_URL', 'https://overpass-api.de/api/interpreter'),
            'nominatim_url' => env('NOMINATIM_URL', 'https://nominatim.openstreetmap.org'),
            'cache_seconds' => 86400,
            'geocode_cache_seconds' => 604800,
        ],
        'google' => [
            'api_key' => env('GOOGLE_PLACES_API_KEY'),
            /* Google's terms restrict retention of most Places content, so this
               is request coalescing rather than a content cache. */
            'cache_seconds' => 900,
            /* Ask Google for its editorial summary. Used as grounded text by
               the layered enricher; costs $5 more per 1,000 nearby searches.
               Requested only while enrichment.driver is "layered" with
               "google" in its sources, so the Wikipedia-only driver never
               pays for it. Set false to opt out even then. */
            'editorial_summary' => (bool) env('GOOGLE_PLACES_EDITORIAL_SUMMARY', true),
        ],
    ],

    /* Editorial content and imagery (spec s7). */
    'enrichment' => [
        /* "wikimedia" = Wikipedia only; "layered" = the sources below, in order. */
        'driver' => env('EXPERIENCE_ENRICHMENT_DRIVER', 'layered'),
        'cache_seconds' => 604800,

        /* Cheapest and most trusted first. Foursquare is metered, so it only
           runs for a place the others could not describe, and only with a key. */
        'sources' => ['wikimedia', 'wikivoyage', 'google', 'foursquare'],

        /* A description shorter than this does not end the search. It is kept
           as a last resort, so no place that had one before loses it. */
        'min_summary_chars' => (int) env('EXPERIENCE_ENRICHMENT_MIN_CHARS', 60),

        /* When no source has any words, a Google place with at least this
           many reviews gets a factual card (kind, review count, address)
           instead of staying unpublished. 0 switches the fallback off. */
        'facts_min_reviews' => (int) env('EXPERIENCE_ENRICHMENT_FACTS_MIN_REVIEWS', 50),

        'foursquare' => [
            'api_key' => env('FOURSQUARE_API_KEY'),
            /* Premium fields (the description) bill per call. These are
               ceilings on that spend, not targets; a limit of 0 switches
               Foursquare off. */
            'daily_limit' => (int) env('FOURSQUARE_DAILY_LIMIT', 200),
            'monthly_limit' => (int) env('FOURSQUARE_MONTHLY_LIMIT', 3000),
            'cache_seconds' => 604800,
            /* "Foursquare has no description" is also a billed answer, and the
               daily retry would otherwise re-buy it every week for each place
               still waiting on content. Venues rarely gain one, so keep it 90 days. */
            'empty_cache_seconds' => (int) env('FOURSQUARE_EMPTY_CACHE_SECONDS', 7776000),
            /* After a refusal asking again cannot fix (no credits, bad key),
               stop calling for this long. Never less than a minute: the
               refused call is refunded, so without a pause nothing would
               stop every place from asking again. */
            'pause_seconds' => (int) env('FOURSQUARE_PAUSE_SECONDS', 3600),
        ],
    ],

    'currency' => [
        /* What we ask suppliers to quote in, before any conversion for
           display. Referenced by the provider adapters, so it has to exist:
           a default on a config key that is not defined reads like a setting
           and behaves like a hard-coded constant. */
        'base' => env('EXPERIENCE_BASE_CURRENCY', 'GBP'),
        'driver' => env('EXPERIENCE_CURRENCY_DRIVER', 'frankfurter'),
        'base_url' => env('FRANKFURTER_URL', 'https://api.frankfurter.dev'),
        'cache_seconds' => 21600,
    ],

    'routing' => [
        'driver' => env('EXPERIENCE_ROUTING_DRIVER', 'osrm'),
        'cache_seconds' => 86400,
        /* Past this, nobody is walking, so we stop asking a foot router. */
        'max_route_metres' => 5000,
        'osrm' => [
            'base_url' => env('OSRM_URL', 'https://router.project-osrm.org'),
        ],
        'walking_kmh' => 4.6,
        'walking_detour_factor' => 1.25,   // straight line -> street network
        'transit_threshold_km' => 2.0,
        'transit_kmh' => 22.0,
        'transit_access_minutes' => 9,     // walk to stop, wait, walk from stop
        'max_walk_minutes' => [
            'low' => 15,
            'medium' => 25,
            'high' => 45,
        ],
    ],

    'itinerary' => [
        'engine_version' => 'itinerary-v1.2',
        /* Planning runs inside the request, one pass per day, so the span is
           bounded. Long enough for a month away; the mobile range picker
           enforces the same limit. */
        'max_planned_days' => 31,
        'default_day_start' => '09:00',
        'default_day_end' => '21:00',
        'anchor_safety_buffer_minutes' => 15,
        'min_gap_between_items_minutes' => 10,
        /* Held free before the day is filled; see ItineraryPlanner::freeWindows. */
        'protected_lunch' => ['12:30', '13:30'],
        'meal_windows' => [
            'lunch' => ['12:00', '14:30'],
            'dinner' => ['18:30', '21:00'],
        ],
        'max_items_per_day' => [
            'slow' => 2,
            'moderate' => 3,
            'fast' => 5,
        ],
        'consecutive_high_energy_limit' => 2,
        'beam_width' => 4,
    ],

    'weather' => [
        'driver' => env('EXPERIENCE_WEATHER_DRIVER', 'seeded'),
        'cache_seconds' => 900,
        /* How far ahead the provider forecasts. Past this there is no
           forecast, and the context carries none rather than a made-up one. */
        'forecast_days' => 3,
        'poor_conditions' => ['rain', 'heavy_rain', 'snow', 'storm', 'sleet'],
        'clothing_enabled' => (bool) env('WEATHER_CLOTHING_ENABLED', true),
    ],

    /*
     * Audiences for ID tokens. Comma-separated. A token minted for another
     * app is rejected. Empty means that provider cannot sign anyone in.
     * GOOGLE_CLIENT_ID, ANDROID_CLIENT_ID and IOS_CLIENT_ID are the same
     * audiences when they are recorded under those names. The web client
     * secret is not an audience and is not used for ID-token sign-in.
     */
    'identity' => [
        'google_client_ids' => array_values(array_unique(array_filter(array_map(
            'trim',
            array_merge(
                explode(',', (string) env('GOOGLE_CLIENT_IDS', '')),
                explode(',', (string) env('GOOGLE_CLIENT_ID', '')),
                explode(',', (string) env('ANDROID_CLIENT_ID', '')),
                explode(',', (string) env('IOS_CLIENT_ID', '')),
            ),
        )))),
        'apple_client_ids' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('APPLE_CLIENT_ID', '')),
        ))),

        /*
         * How long before the key set may be re-fetched again after a token
         * arrived with a kid it did not contain.
         *
         * A rotation is the only honest reason for an unknown kid, and
         * without a re-fetch it locks every sign-in out until the cached set
         * expires. The kid comes from an unauthenticated caller, though, so
         * the re-fetch needs a floor: otherwise a stream of tokens carrying
         * random kids becomes a way of making us hammer the provider.
         */
        'jwks_refresh_cooldown' => (int) env('IDENTITY_JWKS_REFRESH_COOLDOWN', 60),
    ],

    'assistant' => [
        'driver' => env('EXPERIENCE_ASSISTANT_DRIVER', 'rules'),
        'api_key' => env('ANTHROPIC_API_KEY'),
        /* Required when ANTHROPIC_API_KEY is workspace-scoped (not org-wide). */
        'workspace_id' => env('ANTHROPIC_WORKSPACE_ID'),
        'model' => env('ANTHROPIC_MODEL', 'claude-sonnet-5'),
        'max_output_tokens' => 1024,
        'max_tool_rounds' => 4,
        /* Patterns the grounding guard refuses to let an LLM state unsourced. */
        'guarded_fact_patterns' => [
            '/(?<![\w])(?:£|\$|€)\s?\d[\d,.]*/u',            // prices
            '/\b\d{1,2}[:.]\d{2}\s?(?:am|pm)?\b/i',          // clock times
            '/\b\d{1,3}\s?(?:min|mins|minutes|hours?)\b/i',  // durations
        ],
    ],

    'providers' => [
        'ticket' => env('EXPERIENCE_TICKET_PROVIDER', 'deeplink'),
        /*
         * Sandbox ticketing is for authorised test accounts and non-production
         * environments only. Ordinary travellers must never see or book it in
         * production — even when SBX-* products remain in the catalogue for QA.
         * Testers always see it; SANDBOX_TICKETS_IN_PRODUCTION=true shows it to
         * every account, so only set it for a short, deliberate QA window.
         */
        'sandbox' => [
            'expose_in_production' => (bool) env('SANDBOX_TICKETS_IN_PRODUCTION', false),
        ],
        'circuit_breaker' => [
            'failure_threshold' => 5,
            'open_seconds' => 120,
        ],
        /*
         * No defaults, deliberately.
         *
         * These used to fall back to 'demo-partner' and partner.example.com,
         * and isConfigured() only checked the affiliate id — which the default
         * made truthy. So an unconfigured deployment advertised the provider
         * as ready, offered it alongside the real suppliers, and sent
         * travellers to a checkout on a domain that does not exist. A
         * placeholder that satisfies a readiness check is worse than no value
         * at all, because nothing ever reports it missing.
         */
        'deeplink' => [
            'affiliate_id' => env('DEEPLINK_AFFILIATE_ID'),
            'base_url' => env('DEEPLINK_BASE_URL'),
        ],
        'viator' => ['api_key' => env('VIATOR_API_KEY')],
        'getyourguide' => [
            'api_key' => env('GETYOURGUIDE_API_KEY'),
            /* Attribution. Without it a booking we sent them is a booking we
               do not get paid for, so it rides on every outbound link. */
            'partner_id' => env('GETYOURGUIDE_PARTNER_ID'),
        ],
        /* Affiliate/distributor token from the Tiqets portal. Product URLs
           already include the partner sitebrand; booking stays redirect-only
           until Booking API access is granted. */
        'tiqets' => [
            'api_key' => env('TIQETS_API_KEY'),
        ],
        /* What's on: concerts, sport, theatre. Without a key Explore my city
           shows experiences only. */
        'ticketmaster' => [
            'api_key' => env('TICKETMASTER_API_KEY'),
            'base_url' => env('TICKETMASTER_BASE_URL', 'https://app.ticketmaster.com/discovery/v2'),
        ],
    ],

    /* Canonical place resolution thresholds (spec s11). */
    'resolution' => [
        'match_radius_metres' => 250,
        'close_radius_metres' => 120,
        'name_similarity_match' => 0.60,
        'name_similarity_strict' => 0.80,
        'name_similarity_review' => 0.45,
    ],

    /*
     * Outbox delivery. Off stops new rows and the flush; rows already
     * scheduled stay scheduled until it is turned back on.
     */
    'notifications' => [
        'enabled' => env('NOTIFICATIONS_ENABLED', true),
        'max_attempts' => 5,
    ],

    /*
     * Operator alerts for cloud spend. Cloud Budget Pub/Sub pushes hit
     * /api/ops/google/budget-alerts; we email when remaining budget is at
     * or below budget_remaining_alert_fraction (default 10%).
     */
    'ops' => [
        'alert_emails' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('OPS_ALERT_EMAILS', env('CONTACT_EMAIL', ''))),
        ))),
        'budget_remaining_alert_fraction' => (float) env('OPS_BUDGET_REMAINING_ALERT_FRACTION', 0.10),
        'google_budget' => [
            /* Fall back to the Play RTDN push identity when a dedicated
               budget subscription is not configured. */
            'pubsub_audience' => env('GOOGLE_BUDGET_PUBSUB_AUDIENCE', env('GOOGLE_PUBSUB_AUDIENCE')),
            'pubsub_service_account' => env('GOOGLE_BUDGET_PUBSUB_SERVICE_ACCOUNT', env('GOOGLE_PUBSUB_SERVICE_ACCOUNT')),
        ],
    ],

    'privacy' => [
        'store_location_history' => false,
        'context_snapshot_retention_days' => 30,

        /* How long a paid booking survives account deletion as an anonymous
           ledger line, counted from when it was made. The deletion page and
           the privacy policy both say six. */
        'anonymised_booking_retention_years' => 6,
    ],

    'destination_activation' => [
        'enabled' => env('DESTINATION_ACTIVATION_ENABLED', true),
        'rollout_percentage' => (int) env('DESTINATION_ACTIVATION_ROLLOUT_PERCENTAGE', 100),
        'allowed_cities' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('DESTINATION_ACTIVATION_ALLOWED_CITIES', '')),
        ))),
        'allowed_candidates' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('DESTINATION_ACTIVATION_ALLOWED_CANDIDATES', '')),
        ))),
        'daily_actor_limit' => (int) env('DESTINATION_ACTIVATION_DAILY_ACTOR_LIMIT', 5),
        'daily_ip_limit' => (int) env('DESTINATION_ACTIVATION_DAILY_IP_LIMIT', 10),
        /* Per-minute ceiling for one network address, above the per-traveller
           six, so invented guest tokens cannot each get a fresh bucket. */
        'per_ip_per_minute' => (int) env('DESTINATION_ACTIVATION_PER_IP_PER_MINUTE', 30),
        'daily_global_limit' => (int) env('DESTINATION_ACTIVATION_DAILY_GLOBAL_LIMIT', 100),
        'place_limit' => (int) env('DESTINATION_ACTIVATION_PLACE_LIMIT', 20),
        'ready_minimum_published' => (int) env('DESTINATION_READY_MINIMUM_PUBLISHED', 5),
        'ready_minimum_kinds' => (int) env('DESTINATION_READY_MINIMUM_KINDS', 3),
        'poll_after_seconds' => 3,
        'enrichment_retry_limit' => (int) env('DESTINATION_ENRICHMENT_RETRY_LIMIT', 50),
        'prewarm' => [
            'enabled' => env('DESTINATION_PREWARM_ENABLED', false),
            'minimum_demand' => (int) env('DESTINATION_PREWARM_MINIMUM_DEMAND', 10),
            'daily_limit' => (int) env('DESTINATION_PREWARM_DAILY_LIMIT', 3),
            'per_run_limit' => (int) env('DESTINATION_PREWARM_PER_RUN_LIMIT', 3),
        ],
    ],

    /*
     * Both stores ask for a policy URL and a "last updated" date, and the date
     * has to be honest — it is the one field a reviewer can check against the
     * content. Kept here so changing the policy and dating it is one edit.
     */
    'legal' => [
        'privacy_updated' => env('EXPERIENCE_PRIVACY_UPDATED', '15 October 2026'),

        /*
         * Its own key rather than reusing http.contact_email. That one is the
         * From: header on calls to Overpass and Nominatim — an address for
         * their operators to report abuse to — and the address a traveller
         * writes to about their data is a different thing that may well be a
         * different inbox.
         */
        'privacy_contact' => env('PRIVACY_CONTACT_EMAIL', env('CONTACT_EMAIL')),

        /*
         * Where the policy publicly lives.
         *
         * The store listing carries this URL, and a listing URL that breaks
         * because the backend moved host is a compliance problem rather than
         * an inconvenience. So the canonical address is a domain we own and
         * control independently of wherever the API happens to be deployed;
         * the app-served copy at /legal/privacy remains the fallback.
         */
        'privacy_url' => env('PRIVACY_POLICY_URL'),

        /*
         * The terms move on their own schedule: a price change rewrites them
         * and leaves the privacy copy untouched, and the app shows each date
         * where it shows each link.
         */
        'terms_updated' => env('EXPERIENCE_TERMS_UPDATED', '18 October 2026'),
        'terms_url' => env('TERMS_URL'),

        /*
         * Public URL for Play Data safety / store account-deletion requests.
         * In-app deletion remains primary; this is the listing and email path.
         */
        'delete_account_url' => env('DELETE_ACCOUNT_URL'),

        /* What the terms say the month costs. The store is what actually
           charges, and shows its own localised price before confirming. */
        'subscription_price' => env('BILLING_PRICE_LABEL', '£1.99'),
    ],

    /*
     * Public web origin for email deep links (reset password, verify email).
     * Prefer APP_ORIGIN; otherwise https://{APP_LINKS_HOST}; else the live host.
     */
    'app_origin' => rtrim((string) (env('APP_ORIGIN')
        ?: (env('APP_LINKS_HOST') ? 'https://'.preg_replace('#^https?://#', '', (string) env('APP_LINKS_HOST')) : null)
        ?: 'https://experience.synteric.co.uk'), '/'),

    /*
     * Android App Links and iOS Universal Links.
     *
     * Both platforms verify the association by fetching a file from the
     * domain, which is the point: only someone who controls the domain can
     * publish it, so only they can claim to open its links. Serving those two
     * files from here means the association is configuration rather than
     * another thing to remember to upload.
     *
     * The Android fingerprint is the SHA-256 of the certificate the app is
     * actually signed with, which EAS generates at the first build — until it
     * is set, the endpoint reports itself unconfigured rather than serving an
     * association that cannot verify.
     */
    'app_links' => [
        'host' => env('APP_LINKS_HOST'),
        'android_package' => env('APP_LINKS_ANDROID_PACKAGE', 'uk.co.synteric.experience'),
        'android_sha256' => array_values(array_filter(
            explode(',', (string) env('APP_LINKS_ANDROID_SHA256', '')),
        )),
        'ios_bundle_id' => env('APP_LINKS_IOS_BUNDLE_ID', 'uk.co.synteric.experience'),
        'ios_team_id' => env('APP_LINKS_IOS_TEAM_ID'),

        /*
         * The routes a link may legitimately deep-link into — and only those
         * the app actually has a screen for. Claiming a path the app cannot
         * render is worse than not claiming it: the link stops reaching the
         * browser that could have shown it, and the traveller gets a dead end
         * inside the app instead. /experience/{id} is the one shareable route
         * today; the privacy policy deliberately stays in the browser.
         */
        'paths' => [
            '/experience/*',
            '/account/reset-password',
            '/account/verify-email',
        ],
    ],

];
