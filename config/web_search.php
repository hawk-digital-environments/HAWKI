<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Web Search Service
    |--------------------------------------------------------------------------
    |
    | Service key used when no explicit provider is specified.
    |
    */

    'default' => env('WEB_SEARCH_PROVIDER', ''),

    /*
    |--------------------------------------------------------------------------
    | Fallback Web Search Service
    |--------------------------------------------------------------------------
    |
    | Service key used when the default service fails (outage, rate limit,
    | invalid credentials). Empty = no fallback.
    |
    */

    'fallback' => env('WEB_SEARCH_FALLBACK_PROVIDER', ''),

    /*
    |--------------------------------------------------------------------------
    | Web Search Services
    |--------------------------------------------------------------------------
    |
    | Every service key maps to a `class` implementing WebSearchInterface plus
    | the settings that class reads. To add a provider, create the class in
    | app/Services/WebSearch/Providers/ and add an entry here.
    |
    */

    'services' => [

        /*
        |--------------------------------------------------------------------------
        | Brave Search
        |--------------------------------------------------------------------------
        |
        | Configuration for Brave Search API access.
        |
        */

        'brave' => [
            'class' => \App\Services\WebSearch\Providers\BraveSearch::class,
            'api_key' => env('BRAVE_SEARCH_API_KEY', ''),
            'api_url' => env('BRAVE_SEARCH_API_URL', 'https://api.search.brave.com/res/v1/web/search'),
        ],

        /*
        |--------------------------------------------------------------------------
        | Tavily
        |--------------------------------------------------------------------------
        |
        | Configuration for Tavily Search API access.
        |
        */

        'tavily' => [
            'class' => \App\Services\WebSearch\Providers\TavilySearch::class,
            'api_key' => env('TAVILY_SEARCH_API_KEY', ''),
            'api_url' => env('TAVILY_SEARCH_API_URL', 'https://api.tavily.com/search'),
        ],

        /*
        |--------------------------------------------------------------------------
        | Staan
        |--------------------------------------------------------------------------
        |
        | Configuration for Staan Search API access. `market` is one of fr-fr,
        | en-us, de-de. `extra_snippets` enables "Web Search for AI": Staan
        | fetches the result pages and returns the passages most relevant to the
        | query instead of the short SERP snippet (slower, billed separately).
        |
        */

        'staan' => [
            'class' => \App\Services\WebSearch\Providers\StaanSearch::class,
            'api_key' => env('STAAN_SEARCH_API_KEY', ''),
            'api_url' => env('STAAN_SEARCH_API_URL', 'https://api.staan.ai/v2/search/web'),
            'market' => env('STAAN_SEARCH_MARKET', 'de-de'),
            'extra_snippets' => (bool)env('STAAN_SEARCH_EXTRA_SNIPPETS', true),
        ],

        /*
        |--------------------------------------------------------------------------
        | SearXNG
        |--------------------------------------------------------------------------
        |
        | Self-hosted SearXNG instance; the url of its /search endpoint.
        |
        */

        'searxng' => [
            'class' => \App\Services\WebSearch\Providers\SearxngSearch::class,
            'api_url' => env('SEARXNG_SEARCH_API_URL', ''),
        ],
    ],

];
