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
    | app/Services/WebSearch/Implementations/ and add an entry here.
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
            'class' => \App\Services\WebSearch\Implementations\BraveSearch::class,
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
            'class' => \App\Services\WebSearch\Implementations\TavilySearch::class,
            'api_key' => env('TAVILY_SEARCH_API_KEY', ''),
            'api_url' => env('TAVILY_SEARCH_API_URL', 'https://api.tavily.com/search'),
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
            'class' => \App\Services\WebSearch\Implementations\SearxngSearch::class,
            'api_url' => env('SEARXNG_SEARCH_API_URL', ''),
        ],
    ],

];
