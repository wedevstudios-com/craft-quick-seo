<?php

/**
 * What Google calls the reasons in its index report (`coverageState`, asked for in English), and what Quick SEO calls
 * them. They are compared without letter case. Google adds and renames these now and then; one that isn't here
 * is shown in Google's own words.
 */
return [
    'url is unknown to google' => 'unknown',
    'discovered - currently not indexed' => 'discovered',
    'crawled - currently not indexed' => 'crawled',
    'alternate page with proper canonical tag' => 'alternate',
    'duplicate without user-selected canonical' => 'duplicate',
    'duplicate, google chose different canonical than user' => 'duplicate',
    'duplicate, submitted url not selected as canonical' => 'duplicate',
    'page with redirect' => 'redirect',
    'redirect error' => 'redirect',
    'excluded by ‘noindex’ tag' => 'noindex',
    "excluded by 'noindex' tag" => 'noindex',
    'blocked by robots.txt' => 'robots',
    'not found (404)' => 'missing',
    'soft 404' => 'empty',
    'server error (5xx)' => 'server',
    'blocked due to unauthorized request (401)' => 'denied',
    'blocked due to access forbidden (403)' => 'denied',
    'blocked due to other 4xx issue' => 'denied',
];
