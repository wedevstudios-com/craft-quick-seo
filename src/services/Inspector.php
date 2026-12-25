<?php

namespace wedevstudios\quickseo\services;

use Craft;
use craft\base\Component;
use craft\base\ElementInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\RequestOptions;
use Psr\Http\Message\ResponseInterface;
use wedevstudios\quickseo\fields\SeoField;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\helpers\HeadHtml;
use wedevstudios\quickseo\helpers\Indexing;
use wedevstudios\quickseo\helpers\PublicPages;
use wedevstudios\quickseo\helpers\Text;
use wedevstudios\quickseo\helpers\Urls;
use wedevstudios\quickseo\models\PageSeo;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\schema\Catalogue;

/**
 * Compares what the plugin says about a page with what the page really sends, and says where each value comes
 * from. It only opens pages of this install's own sites, as a visitor would.
 */
class Inspector extends Component
{
    private const MAX_BYTES = 3000000;

    /**
     * @return array{
     *     url: string,
     *     error: ?string,
     *     status: ?int,
     *     redirect: ?string,
     *     element: ?ElementInterface,
     *     page: ?PageSeo,
     *     sources: array<string, string>,
     *     tags: array<int, array{tag: string, attributes: array<string, string>, content: string}>,
     *     issues: array<int, array{level: string, message: string}>
     * }
     */
    public function inspect(string $url): array
    {
        $result = ['url' => $url, 'error' => null, 'status' => null, 'redirect' => null, 'element' => null, 'page' => null, 'sources' => [], 'tags' => [], 'issues' => []];
        $place = preg_match('#^https?://#i', $url) ? PublicPages::locate($url) : null;
        if ($place === null) {
            $result['error'] = Craft::t('quick-seo', 'That isn’t a page of one of this install’s sites. Enter its full URL.');

            return $result;
        }

        $plugin = Plugin::getInstance();
        $element = PublicPages::find($place['uri'], $place['site']);
        if ($element !== null) {
            $result['element'] = $element;
            $page = $plugin->getPages()->forElement($element, $place['page']);
            $result['page'] = Indexing::isAllowed() ? $page : $page->with(['noindex' => true, 'nofollow' => true]);
            $result['sources'] = $this->sources($element);
            $plugin->getCurrentPage()->forgetOwnTitle(CurrentPage::templateOf($element));
        }

        try {
            $response = Compat::httpClient()->request('GET', $url, [
                RequestOptions::ALLOW_REDIRECTS => false,
                RequestOptions::HTTP_ERRORS => false,
                RequestOptions::TIMEOUT => 15,
                RequestOptions::CONNECT_TIMEOUT => 5,
                RequestOptions::STREAM => true,
                RequestOptions::HEADERS => ['Accept' => 'text/html'],
            ]);
        } catch (GuzzleException) {
            $result['error'] = Craft::t('quick-seo', 'The page didn’t answer, so only what Quick SEO would say is shown. The server may not be able to open its own address.');

            return $result;
        }

        return $this->read($result, $response);
    }

    /**
     * Where the main values of an element's page come from.
     *
     * @return array<string, string> `field`, `entryType`, `section` and so on (with `:site` for one site only),
     * or `content`. A page that says something else gets it from its `template`.
     */
    public function sources(ElementInterface $element): array
    {
        $value = SeoField::valueOf($element);
        $defaults = Plugin::getInstance()->getDefaults()->forElement($element);
        $from = static fn(bool $set, string $name, string $otherwise): string => match (true) {
            $set => 'field',
            $defaults->source($name) !== 'builtIn' => $defaults->source($name),
            default => $otherwise,
        };

        return [
            'title' => $from($value->title !== null, 'title', 'content'),
            'description' => $from($value->description !== null, 'description', 'content'),
            'robots' => $from($value->noindex !== null || $value->nofollow !== null, 'noindex', 'builtIn'),
            'canonical' => $value->canonical !== null ? 'field' : 'url',
            'socialImage' => $from($value->socialImage !== null, 'socialImage', 'content'),
            'schemaType' => $from($value->schemaType !== null, 'schemaType', 'builtIn'),
        ];
    }

    /**
     * @template T of array
     * @param T $result
     * @return T
     */
    private function read(array $result, ResponseInterface $response): array
    {
        $issue = static function(string $level, string $message) use (&$result): void {
            $result['issues'][] = ['level' => $level, 'message' => $message];
        };
        $result['status'] = $response->getStatusCode();
        if ($result['status'] >= 300 && $result['status'] < 400) {
            $result['redirect'] = $response->getHeaderLine('Location');
            $issue('warning', Craft::t('quick-seo', 'The page redirects, so search engines look at the address it redirects to.'));

            return $result;
        }
        if ($result['status'] >= 400) {
            $issue('error', Craft::t('quick-seo', 'The page answers with an error, so search engines leave it out.'));
        }

        $html = '';
        $body = $response->getBody();
        while (!$body->eof() && strlen($html) < self::MAX_BYTES) {
            $html .= $body->read(65536);
        }
        $body->close();
        $head = HeadHtml::in($html);
        if ($head === null) {
            $issue('error', Craft::t('quick-seo', 'The page has no <head>, so no tags can be added.'));

            return $result;
        }
        $result['tags'] = $head->tags();

        $contents = static function(string $tag, string $attribute = '', string $value = '', string $wanted = 'content') use ($result): array {
            $matching = array_filter($result['tags'], static fn(array $found): bool => $found['tag'] === $tag && ($attribute === '' || strcasecmp($found['attributes'][$attribute] ?? '', $value) === 0));

            return array_values(array_map(static fn(array $found): string => $wanted === '' ? $found['content'] : ($found['attributes'][$wanted] ?? ''), $matching));
        };
        $titles = $contents('title', wanted: '');
        $descriptions = $contents('meta', 'name', 'description');
        $canonicals = $contents('link', 'rel', 'canonical', 'href');
        $robots = strtolower(implode(', ', $contents('meta', 'name', 'robots')) . ', ' . $response->getHeaderLine('X-Robots-Tag'));

        if ($titles === [] || $titles[0] === '') {
            $issue('error', Craft::t('quick-seo', 'The page has no title.'));
        }
        foreach ([[$titles, 'title'], [$descriptions, 'description'], [$canonicals, 'canonical']] as [$found, $name]) {
            if (count($found) > 1) {
                $issue('error', match ($name) {
                    'title' => Craft::t('quick-seo', 'The page has more than one title. Remove the one in your template.'),
                    'description' => Craft::t('quick-seo', 'The page has more than one description. Remove the one in your template.'),
                    'canonical' => Craft::t('quick-seo', 'The page has more than one canonical URL. Remove the one in your template.'),
                });
            }
        }
        if (str_contains($robots, 'noindex')) {
            $issue(Indexing::isAllowed() ? 'warning' : 'info', Indexing::isAllowed()
                ? Craft::t('quick-seo', 'The page asks search engines to leave it out (noindex).')
                : Craft::t('quick-seo', 'This environment isn’t the live site, so every page asks search engines to leave it out (noindex).'));
        }

        $this->checkStructuredData($html, $result['element'], $issue);

        $page = $result['page'];
        $changes = [];
        if ($page === null) {
            $issue('info', Craft::t('quick-seo', 'This page isn’t an element’s, so its title comes from its template and the rest from the site’s defaults.'));

            return $result;
        }
        // What a template says with craft.quickSeo.set() comes before the field and the defaults.
        foreach ([['title', $titles], ['description', $descriptions]] as [$name, $found]) {
            if (count($found) === 1 && $found[0] !== '' && Text::plain($found[0]) !== Text::plain((string)$page->$name)) {
                $changes[$name] = $found[0];
            }
        }
        if (isset($changes['title'])) {
            $issue('info', Craft::t('quick-seo', 'The page has another title than its SEO field and the defaults say. Its template sets it, or a static cache still has an old copy.'));
        }
        if ($canonicals === []) {
            $issue('error', Craft::t('quick-seo', 'Quick SEO’s tags aren’t in the page. Turn on “Add the tags to every page by itself”, or print them in your template with craft.quickSeo.head().'));
            $changes = [];
        } elseif ($page->canonical !== null && !Urls::same($canonicals[0], $page->canonical)) {
            $issue('warning', Craft::t('quick-seo', 'The page shows another canonical URL than Quick SEO’s.'));
            $changes['canonical'] = $canonicals[0];
        }
        if ($changes !== []) {
            $result['page'] = $page->with($changes);
            $result['sources'] = array_fill_keys(array_keys($changes), 'template') + $result['sources'];
        }
        $template = $result['element'] !== null ? CurrentPage::templateOf($result['element']) : '';
        if (isset(Plugin::getInstance()->getCurrentPage()->ownTitles()[$template])) {
            $issue('info', Craft::t('quick-seo', 'The template “{template}”, or one it extends, has a title of its own, which Quick SEO replaces. You can remove it.', ['template' => $template]));
        }

        return $result;
    }

    /**
     * @param callable(string, string): void $issue
     */
    private function checkStructuredData(string $html, ?ElementInterface $element, callable $issue): void
    {
        $retired = [];
        foreach (HeadHtml::structuredData($html) as $data) {
            if ($data === null) {
                $issue('error', Craft::t('quick-seo', 'The page has structured data that isn’t valid JSON, so search engines ignore it. It’s in your template.'));
                continue;
            }
            foreach (Catalogue::nodesIn($data) as $node) {
                $name = Catalogue::retired($node);
                if ($name !== null) {
                    $retired[$name] = true;
                }
            }
        }
        foreach (array_keys($retired) as $name) {
            $issue('info', Craft::t('quick-seo', 'Your template adds structured data for “{name}” results, which Google no longer shows. You can remove it.', ['name' => $name]));
        }
        foreach ($element !== null ? Plugin::getInstance()->getSchemas()->problems($element) : [] as $problem) {
            $issue($problem['level'] === 'required' ? 'error' : 'info', $problem['message']);
        }
    }
}
