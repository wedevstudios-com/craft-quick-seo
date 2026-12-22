<?php

/**
 * What the log of missing pages leaves out. Regular expressions, tried without looking at letter case.
 */
return [
    // Programs that say what they are. People's browsers all start with “Mozilla/”.
    'bots' => '/bot\b|bot[\/;_-]|crawl|spider|slurp|scan|monitor|uptime|preview|fetch|feed|archiv|validator|lighthouse|headless|facebookexternalhit|whatsapp|curl|wget|python|java\/|okhttp|go-http|libwww|perl|ruby|axios|node|guzzle|httpclient|postman|insomnia|zgrab|masscan|nmap|nikto|sqlmap/',

    // Addresses that programs try on every site: to break in, or because a browser or a service always looks there.
    'paths' => '~
        /\.(env|git|svn|hg|aws|ssh|vscode|idea|ds_store|htaccess|htpasswd|npmrc|docker)
        | /\.well-known(/|$)
        | \.(bak|old|sql|sqlite|swp|ini|conf|log|tar|gz|zip|rar|7z)$
        | /(wp-admin|wp-includes|wp-json|xmlrpc|cgi-bin|phpmyadmin|pma|adminer|vendor/phpunit|actuator|solr|jenkins|boaform|hnap1|owa|autodiscover|_ignition|telescope|server-status)(/|$)
        | ^/(favicon\.(ico|png|svg)|apple-touch-icon[^/]*\.png|browserconfig\.xml|(site|manifest)\.(webmanifest|json)|crossdomain\.xml|app-ads\.txt|ads\.txt|security\.txt|humans\.txt|llms(-full)?\.txt|sitemap[^/]*\.xml(\.gz)?|robots\.txt)$
        | \.(css|js|mjs)\.map$
        | (\.\.|%00|<|>|"|\\\\|\{|\}|;)
    ~x',

    // Old websites had addresses like these, but programs that look for holes ask for them much more often. They count
    // when a link led there.
    'scripts' => '/\.(php\d?|phtml|aspx?|jsp|cgi|pl|do|action)$/',

    // An address with somebody's e-mail address in it says who it was.
    'personal' => '/[^\/\s]+@[^\/\s]+\.[a-z]{2,}/',
];
