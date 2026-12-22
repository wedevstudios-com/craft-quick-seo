<?php

namespace wedevstudios\quickseo\helpers;

use Craft;

/**
 * What the values of pages, defaults, site identities and settings are called on the screens that change them, for
 * lists that mention them.
 */
final class Names
{
    public static function of(string $key): string
    {
        $t = static fn(string $message): string => Craft::t('quick-seo', $message);

        return match ($key) {
            'title' => $t('Search title'),
            'description' => $t('Search description'),
            'keywords' => $t('Focus keywords'),
            'socialTitle' => $t('Social title'),
            'socialDescription' => $t('Social description'),
            'socialImage' => $t('Social image'),
            'noindex' => $t('Hidden from search'),
            'nofollow' => $t('Links aren’t followed'),
            'noimageindex' => $t('Images hidden from search'),
            'nosnippet' => $t('No text in search results'),
            'canonical' => $t('Canonical URL'),
            'sitemap' => $t('In the sitemap'),
            'schemaType' => $t('Structured data type'),
            'schemaMap' => $t('Where structured data comes from'),
            'customSchema' => $t('Custom structured data'),
            'breadcrumbTitle' => $t('Name in breadcrumbs'),
            // Defaults
            'separator' => $t('Separator'),
            'xCard' => $t('Card on X'),
            'maxSnippet' => $t('Longest text preview'),
            'maxImagePreview' => $t('Largest image preview'),
            'maxVideoPreview' => $t('Longest video preview'),
            'news' => $t('In the news sitemap'),
            'redirects' => $t('Redirects when a page moves'),
            'hreflang' => $t('Language for search engines (hreflang)'),
            'robotsTxt' => 'robots.txt',
            'adsTxt' => 'ads.txt',
            'securityTxt' => 'security.txt',
            'aiTraining' => $t('AI training'),
            'aiSearch' => $t('AI search engines'),
            'aiUser' => $t('AI assistants that open pages'),
            // Site identity
            'type' => $t('The site belongs to'),
            'name' => $t('Name'),
            'alternateName' => $t('Other name'),
            'legalName' => $t('Legal name'),
            'businessType' => $t('Kind of business'),
            'logo' => $t('Logo or portrait'),
            'email' => $t('Email address'),
            'telephone' => $t('Phone number'),
            'street', 'locality', 'region', 'postalCode', 'country' => $t('Address'),
            'latitude', 'longitude' => $t('Location'),
            'openingHours' => $t('Opening hours'),
            'priceRange' => $t('Price range'),
            'foundingDate' => $t('Founded'),
            'jobTitle' => $t('Job title'),
            'profiles' => $t('Profile URLs'),
            'xHandle' => $t('Name on X'),
            'fediverseHandle' => $t('Name on Mastodon and the fediverse'),
            'verification' => $t('Site verification'),
            'shipping' => $t('Shipping'),
            'returns' => $t('Returns'),
            // Settings
            'automaticHead' => $t('Add the tags to every page by itself'),
            'productionEnvironments' => $t('Environments search engines may index'),
            'alternatesAcrossGroups' => $t('Sites in different groups are versions of each other'),
            'jsonEndpoint' => $t('Let other front ends read the tags as JSON'),
            'deleteDataOnUninstall' => $t('Delete all SEO data when the plugin is uninstalled'),
            'sitemapImages' => $t('List the images on pages'),
            'sitemapPages' => $t('More pages'),
            'indexNow' => 'IndexNow',
            'deletedPages' => $t('When a page is deleted'),
            'logNotFound' => $t('List addresses that have no page'),
            'notFoundDays' => $t('Days to keep an address nobody asks for'),
            'llmsTxt' => 'llms.txt',
            'markdownViews' => $t('Offer pages as Markdown'),
            'apiCatalog' => $t('List the public GraphQL API'),
            'aiTraffic' => $t('Count visits from AI assistants and crawlers'),
            'googleClientId' => $t('Google client ID'),
            'googleClientSecret' => $t('Google client secret'),
            'indexMonitor' => $t('Ask Google every day which pages it has'),
            'auditSchedule' => $t('Run an audit'),
            'checkLinks' => $t('Check links to other websites'),
            'pageSpeedKey' => $t('PageSpeed key'),
            'alertEmails' => $t('Who gets alerts'),
            'alertWebhook' => $t('Webhook for alerts'),
            'mutedAlerts' => $t('What nobody is alerted about'),
            'aiText' => $t('Write texts with AI'),
            'aiProvider' => $t('AI provider'),
            'aiUrl' => $t('Address of the AI service'),
            'aiKey' => $t('AI key'),
            'aiModel' => $t('AI model'),
            'aiNotes' => $t('Notes for the AI'),
            'aiUserLimit' => $t('Requests a day for each user'),
            'aiSiteLimit' => $t('Requests a month for each site'),
            // Redirects
            'source' => $t('From'),
            'target' => $t('To'),
            'statusCode' => $t('Kind'),
            'matchType' => $t('Matches'),
            'siteId' => $t('Site'),
            'keepQuery' => $t('Pass on the query string'),
            'early' => $t('Even if there’s a page'),
            'priority' => $t('Priority'),
            default => ucfirst(strtolower((string)preg_replace('/(?<=[a-z])(?=[A-Z])/', ' ', $key))),
        };
    }
}
