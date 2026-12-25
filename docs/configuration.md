# Settings for each environment

Settings are made in the control panel and stored in project config. To have another value on one environment, make a file
`config/quick-seo.php` (on Craft 6, `config/craft/quick-seo.php`). The control panel shows which settings come from there.

```php
<?php

use craft\helpers\App;

return [
    'productionEnvironments' => ['live'],
    'indexNow' => App::env('CRAFT_ENVIRONMENT') === 'live',
    'alertEmails' => '$SEO_ALERTS',
];
```

| Setting | Default | What it does |
|---|---|---|
| `automaticHead` | `true` | Adds the tags to every page |
| `productionEnvironments` | `[]` | Names of environments that search engines may index. Empty: all but `dev`, `staging`, `test` and the like |
| `alternatesAcrossGroups` | `false` | Whether sites in different groups are versions of each other |
| `jsonEndpoint` | `false` | Lets front ends read a public page's tags as JSON |
| `sitemap`, `sitemapImages`, `robotsTxt` | `true` | Serves these |
| `sitemapPages` | `[]` | More pages for the sitemap, each with a `site` and a `path` |
| `indexNow` | `false` | Tells search engines about changed pages |
| `deletedPages` | `'gone'` | For addresses of deleted pages: `gone`, `parent` or `nothing` |
| `logNotFound`, `notFoundDays` | `true`, `90` | Lists missing addresses, and for how long |
| `llmsTxt`, `markdownViews`, `apiCatalog` | `false` | Serves these for AI tools |
| `aiTraffic` | `true` | Counts visits from AI assistants and crawlers |
| `googleClientId`, `googleClientSecret` | `'$QUICK_SEO_GOOGLE_CLIENT_ID'`, `'$QUICK_SEO_GOOGLE_CLIENT_SECRET'` | Environment variables with the app in Google Cloud |
| `indexMonitor` | `true` | Asks Google about each page, once connected |
| `auditSchedule` | `'weekly'` | `never`, `daily`, `weekly` or `monthly` |
| `checkLinks` | `true` | Audits open links to other websites |
| `pageSpeedKey` | `'$QUICK_SEO_PAGESPEED_KEY'` | Environment variable with the key |
| `alertEmails`, `alertWebhook` | `''` | Who gets alerts. The webhook has to be an environment variable. |
| `mutedAlerts` | `[]` | Kinds of alerts nobody gets |
| `aiText` | `false` | Lets AI write texts |
| `aiProvider`, `aiKey`, `aiModel`, `aiUrl` | `''`, `'$QUICK_SEO_AI_KEY'`, `''`, `''` | Who writes them, on Craft 5 |
| `aiNotes` | `''` | What the AI should know about your style |
| `aiUserLimit`, `aiSiteLimit` | `50`, `1000` | Requests a day for each user, and a month for each site |
| `deleteDataOnUninstall` | `false` | Deletes everything when the plugin is uninstalled |
