<?php

namespace wedevstudios\quickseo\services;

use Craft;
use craft\base\Component;
use craft\models\Site;
use DateTimeImmutable;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\RequestOptions;
use wedevstudios\quickseo\audit\Probe;
use wedevstudios\quickseo\events\DefineFileEvent;
use wedevstudios\quickseo\helpers\AiCrawlers;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\helpers\Hosts;
use wedevstudios\quickseo\helpers\Indexing;
use wedevstudios\quickseo\helpers\RobotsTxt;
use wedevstudios\quickseo\models\DefaultValues;
use wedevstudios\quickseo\Plugin;

/**
 * The files at the root of a host. This makes robots.txt, ads.txt and security.txt, and others the rest. They're made
 * on request and never written to disk, so they're right on every server a site is deployed to.
 */
class RootFiles extends Component
{
    /** Before a file is sent, for modules that want to change it. */
    public const EVENT_DEFINE_FILE = 'defineFile';

    public const DEFAULT_RULES = "User-agent: *\nDisallow:";

    private const MAX_BYTES = 600000;

    private const AI_COMMENTS = [
        AiCrawlers::TRAINING => '# Crawlers that collect pages for training AI models',
        AiCrawlers::SEARCH => '# Crawlers of AI search engines',
        AiCrawlers::USER => '# Assistants that open a page for somebody',
    ];

    /**
     * A file at the root of a site's host by its name, whoever makes it; null when there's none.
     *
     * @return array{type: string, text: string}|null
     */
    public function get(Site $site, string $name): ?array
    {
        $plugin = Plugin::getInstance();
        $settings = $plugin->getSettings();
        [$type, $text] = match (true) {
            $name === 'robots.txt' => ['text/plain', $settings->robotsTxt ? $this->robots($site) : null],
            $name === 'ads.txt' => ['text/plain', $this->ads($site)],
            $name === 'security.txt' => ['text/plain', $this->security($site)],
            $name === 'llms.txt' => ['text/markdown', $plugin->getLlmsTxt()->text($site)],
            $name === 'sitemap.xml' => ['application/xml', $settings->sitemap ? $plugin->getSitemaps()->index($site) : null],
            $name === 'sitemap.css' => ['text/css', $settings->sitemap ? $this->styles() : null],
            str_ends_with($name, '.xml') => ['application/xml', $settings->sitemap ? $plugin->getSitemaps()->file($site, substr($name, 0, -4)) : null],
            $settings->indexNow && $name === $plugin->getIndexNow()->key() . '.txt' => ['text/plain', $plugin->getIndexNow()->key()],
            default => ['', null],
        };
        if ($text === null) {
            return null;
        }
        if ($this->hasEventHandlers(self::EVENT_DEFINE_FILE)) {
            $event = new DefineFileEvent(['site' => $site, 'file' => $name, 'text' => $text]);
            $this->trigger(self::EVENT_DEFINE_FILE, $event);
            $text = $event->text;
        }

        return ['type' => $type, 'text' => $text];
    }

    /**
     * What makes a sitemap readable in a browser.
     */
    private function styles(): string
    {
        $css = (string)file_get_contents(__DIR__ . '/../web/assets/sitemap.css');
        $text = static fn(string $text): string => '"' . addcslashes($text, "\"\\\n\r") . '"';

        return strtr($css, [
            '"INDEX"' => $text(Craft::t('quick-seo', 'Sitemaps of this website')),
            '"PAGES"' => $text(Craft::t('quick-seo', 'Pages in this sitemap')),
            '"HINT"' => $text(Craft::t('quick-seo', 'Search engines read this file to find the pages. The date is when a page last changed.')),
        ]);
    }

    /**
     * robots.txt for the host of a site.
     */
    public function robots(Site $site): string
    {
        // Search engines have to open a page to see that they should leave it out. Everyone else can stay away.
        if (!Indexing::isAllowed()) {
            return "# This isn't the live site. Its pages ask search engines to leave them out,\n"
                . "# which these can only read when they may open the pages.\n"
                . "User-agent: Googlebot\nUser-agent: Bingbot\nDisallow:\n\n"
                . "User-agent: *\nDisallow: /\n";
        }
        $text = $this->withAiRules($site, $this->text($site, 'robotsTxt') ?? self::DEFAULT_RULES);
        $line = $this->sitemapLine($site);
        if ($line !== null && !str_contains($text, $line)) {
            $text .= "\n\n$line";
        }

        return "$text\n";
    }

    /**
     * robots.txt as visitors get it, wherever it comes from; null when there's none.
     */
    public function shownRobots(Site $site): ?string
    {
        $answer = $this->fetch(Hosts::root($site) . 'robots.txt');

        return ($answer['status'] ?? null) === 200 ? $answer['body'] : null;
    }

    /**
     * The kinds of AI crawlers that are kept out of a site's host.
     *
     * @return string[]
     */
    public function blockedAi(Site $site): array
    {
        $values = Plugin::getInstance()->getDefaults()->forSite((int)Hosts::main($site)->id);

        return array_keys(array_filter(DefaultValues::AI, static fn(string $key): bool => $values->get($key) === DefaultValues::BLOCK));
    }

    /**
     * The AI crawlers that somebody typed rules for, which count instead of the choice for their kind.
     *
     * @return string[]
     */
    public function typedAi(Site $site): array
    {
        $typed = RobotsTxt::agents((string)$this->text($site, 'robotsTxt'));

        return array_values(array_filter(array_keys(AiCrawlers::all()), static fn(string $name): bool => in_array(strtolower($name), $typed, true)));
    }

    /**
     * Keeps the AI crawlers out that shouldn't come in, and says so in a line for everyone too: that's all there is
     * for crawlers that aren't known by name.
     */
    private function withAiRules(Site $site, string $text): string
    {
        $blocked = $this->blockedAi($site);
        $typed = $this->typedAi($site);
        $signals = $groups = [];
        if (in_array(AiCrawlers::SEARCH, $blocked, true)) {
            $signals[] = 'ai-input';
        }
        if (in_array(AiCrawlers::TRAINING, $blocked, true)) {
            $signals[] = 'ai-train';
        }
        foreach ($blocked as $kind) {
            $names = array_diff(AiCrawlers::ofKind($kind), $typed);
            if ($names !== []) {
                $groups[] = self::AI_COMMENTS[$kind] . "\n" . implode("\n", array_map(static fn(string $name): string => "User-agent: $name", $names)) . "\nDisallow: /\n\n";
            }
        }

        // They come first: after a typed name without rules, they would count for that one too.
        return implode('', $groups) . RobotsTxt::withoutUses($text, $signals);
    }

    /**
     * The line that says where the sitemap is; null when there is none.
     */
    public function sitemapLine(Site $site): ?string
    {
        return Plugin::getInstance()->getSettings()->sitemap ? 'Sitemap: ' . Plugin::getInstance()->getSitemaps()->indexUrl($site) : null;
    }

    public function ads(Site $site): ?string
    {
        $text = $this->text($site, 'adsTxt');

        return $text !== null ? "$text\n" : null;
    }

    /**
     * security.txt, as RFC 9116 has it. It has to say until when it's good; without a date of its own, that's half
     * a year ahead.
     */
    public function security(Site $site): ?string
    {
        $text = $this->text($site, 'securityTxt');
        if ($text === null) {
            return null;
        }
        if (!preg_match('/^expires\s*:/mi', $text)) {
            $text .= "\nExpires: " . (new DateTimeImmutable('first day of this month midnight UTC'))->modify('+7 months')->format('Y-m-d\TH:i:s\Z');
        }
        if (!preg_match('/^canonical\s*:/mi', $text)) {
            $text .= "\nCanonical: " . Hosts::root($site) . '.well-known/security.txt';
        }

        return "$text\n";
    }

    /**
     * What was typed for a file, for the site its host's files are set up on.
     */
    public function text(Site $site, string $key): ?string
    {
        $text = Plugin::getInstance()->getDefaults()->forSite((int)Hosts::main($site)->id)->text($key);

        return $text !== '' ? $text : null;
    }

    /**
     * What's wrong with the files somebody typed, by their key.
     *
     * @param array<string, mixed> $values
     * @return array<string, string>
     */
    public function problems(array $values): array
    {
        $text = static fn(string $key): string => is_string($values[$key] ?? null) ? trim($values[$key]) : '';
        $problems = [];
        $robots = RobotsTxt::problem($text('robotsTxt'));
        if ($robots !== null) {
            $problems['robotsTxt'] = $robots;
        }
        foreach (explode("\n", $text('adsTxt')) as $i => $line) {
            $line = RobotsTxt::withoutComment($line);
            if ($line !== '' && !preg_match('/^([^,\s]+\s*,\s*[^,]+,\s*(DIRECT|RESELLER)\b.*|[a-z]+\s*=.+)$/i', $line)) {
                $problems['adsTxt'] = Craft::t('quick-seo', 'Line {number} isn’t a record: “{line}”. Records look like “google.com, pub-1234567890, DIRECT, f08c47fec0942fa0”.', ['number' => $i + 1, 'line' => mb_strimwidth($line, 0, 60, '…')]);
                break;
            }
        }
        if ($text('securityTxt') !== '' && !preg_match('/^contact\s*:\s*(mailto:|https:|tel:)\S+/mi', $text('securityTxt'))) {
            $problems['securityTxt'] = Craft::t('quick-seo', 'It needs a way to reach you, such as “Contact: mailto:security@example.com”.');
        }

        return $problems;
    }

    /**
     * Whether a file in the web folder is served instead of the plugin's.
     */
    public function isOnDisk(string $name): bool
    {
        $folder = Craft::getAlias('@webroot', false);

        return is_string($folder) && $folder !== '' && is_file("$folder/$name");
    }

    /**
     * Opens a host's robots.txt and sitemap as a search engine would, and says what's wrong with them. A web
     * server can answer for either before Craft hears about it.
     *
     * @return array{robots: ?string, sitemap: ?string}
     */
    public function check(Site $site): array
    {
        $settings = Plugin::getInstance()->getSettings();
        $problems = ['robots' => null, 'sitemap' => null];
        $url = Hosts::root($site) . 'robots.txt';
        $answer = $settings->robotsTxt ? $this->fetch($url) : null;
        if ($answer !== null) {
            $line = $this->sitemapLine($site);
            $problems['robots'] = match (true) {
                $answer['status'] !== 200 && !$this->isOnDisk('robots.txt') => Craft::t('quick-seo', 'Your web server answers for {url} itself, with status {status}. Set it up to pass requests for robots.txt on to Craft.', ['url' => $url, 'status' => $answer['status']]),
                !Indexing::isAllowed() => null,
                !RobotsTxt::allows($answer['body'], 'Googlebot', '/') => Craft::t('quick-seo', 'It keeps Google out of the whole site.'),
                $line !== null && !str_contains($answer['body'], $line) => $this->isOnDisk('robots.txt')
                    ? Craft::t('quick-seo', 'A file robots.txt in the web folder is served instead of the plugin’s. Delete it, or add the line “{line}” to it.', ['line' => $line])
                    : Craft::t('quick-seo', 'Something else answers for {url}, without the line “{line}”. Look for a route or an entry with that address.', ['url' => $url, 'line' => $line]),
                default => null,
            };
        }
        $url = Plugin::getInstance()->getSitemaps()->indexUrl($site);
        $answer = $settings->sitemap ? $this->fetch($url) : null;
        if ($answer !== null && ($answer['status'] !== 200 || !str_contains($answer['body'], '/sitemap.css'))) {
            $problems['sitemap'] = $this->isOnDisk('sitemap.xml')
                ? Craft::t('quick-seo', 'A file sitemap.xml in the web folder is served instead of the plugin’s. Delete it.')
                : Craft::t('quick-seo', 'Something else answers for {url}, with status {status}. Look for a route or a web server rule for that address.', ['url' => $url, 'status' => $answer['status']]);
        }

        return $problems;
    }

    /**
     * Opens an address of the install's own. It can lead on to another one, such as from http to https, but not to
     * other hosts.
     *
     * @return array{status: int, body: string}|null Null when the server didn't answer
     */
    private function fetch(string $url, int $redirects = 3): ?array
    {
        try {
            $response = Compat::httpClient()->request('GET', $url, [
                RequestOptions::HTTP_ERRORS => false,
                RequestOptions::ALLOW_REDIRECTS => false,
                RequestOptions::TIMEOUT => 15,
                RequestOptions::CONNECT_TIMEOUT => 5,
                RequestOptions::STREAM => true,
            ]);
            $next = $response->getStatusCode() >= 300 && $response->getStatusCode() < 400 ? Probe::join($url, $response->getHeaderLine('Location')) : null;
            if ($next !== null && $redirects > 0 && (new Probe(array_map(Hosts::name(...), Hosts::all())))->isOwn($next)) {
                return $this->fetch($next, $redirects - 1);
            }
            $body = '';
            while (!$response->getBody()->eof() && strlen($body) < self::MAX_BYTES) {
                $body .= $response->getBody()->read(16384);
            }
        } catch (GuzzleException) {
            return null;
        }

        return ['status' => $response->getStatusCode(), 'body' => $body];
    }
}
