<?php

namespace wedevstudios\quickseo\services;

use craft\base\Component;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\helpers\HeadHtml;
use wedevstudios\quickseo\helpers\Markdown;
use wedevstudios\quickseo\helpers\PublicPages;
use wedevstudios\quickseo\helpers\Requests;
use wedevstudios\quickseo\helpers\Urls;
use wedevstudios\quickseo\Plugin;

/**
 * Pages as Markdown, for programs that ask for it: at the page's own address, with `Accept: text/markdown`.
 *
 * It's made from the page the template rendered for the same request. So it has what the page shows, and where a
 * template only lets some visitors in, that's still true.
 */
class MarkdownViews extends Component
{
    /** Pages larger than this are only there as HTML. */
    private const MAX_BYTES = 3000000;

    /**
     * Whether whoever asks would rather have Markdown than HTML.
     */
    public function isWanted(): bool
    {
        return Plugin::getInstance()->getSettings()->markdownViews && self::prefersMarkdown((string)Requests::web()?->getHeaders()->get('Accept'));
    }

    /**
     * Whether an `Accept` header names Markdown, and doesn't rank it below HTML.
     */
    public static function prefersMarkdown(string $accept): bool
    {
        $weights = [];
        foreach (explode(',', strtolower($accept)) as $range) {
            $parts = array_map(trim(...), explode(';', $range));
            $weight = 1.0;
            foreach (array_slice($parts, 1) as $parameter) {
                if (preg_match('/^q\s*=\s*([\d.]+)$/', $parameter, $match)) {
                    $weight = (float)$match[1];
                }
            }
            $weights[$parts[0]] = max($weights[$parts[0]] ?? 0.0, $weight);
        }
        $wanted = $weights['text/markdown'] ?? 0.0;

        return $wanted > 0 && $wanted >= ($weights['text/html'] ?? 0.0);
    }

    /**
     * Whether this request shows a page that's also there as Markdown: an element's, at its own address, which anyone
     * can open and search engines may index.
     */
    public function isOffered(): bool
    {
        if (!Plugin::getInstance()->getSettings()->markdownViews || !Requests::isVisit()) {
            return false;
        }
        $element = Requests::element();
        // A template can show another element instead, whose page is somewhere else.
        if ($element === null || Plugin::getInstance()->getCurrentPage()->element() !== $element || !PublicPages::isPublic($element) || !$element->getSite()->getEnabled()) {
            return false;
        }
        $page = Plugin::getInstance()->getCurrentPage()->page();

        return !$page->noindex && ($page->canonical === null || Urls::same($page->canonical, $page->url));
    }

    /**
     * The page as it was asked for.
     */
    public function answer(string $html, int $status = 200): string
    {
        if ($status !== 200 || !$this->isOffered() || strlen($html) > self::MAX_BYTES || HeadHtml::in($html) === null) {
            return $html;
        }
        Compat::addHeader('Vary', 'Accept');
        if (!$this->isWanted()) {
            return $html;
        }

        $page = Plugin::getInstance()->getCurrentPage()->page();
        $content = Markdown::fromPage($html, $page->url);
        if (!preg_match('/^# /m', $content)) {
            $content = '# ' . Markdown::escape((string)(Plugin::getInstance()->getCurrentPage()->element()?->title ?: $page->title)) . "\n\n$content";
        }
        $about = array_filter(['title' => $page->title, 'description' => $page->description, 'url' => $page->url, 'language' => $page->language], static fn(string $text): bool => $text !== '');
        $lines = array_map(static fn(string $name, string $text): string => "$name: " . json_encode($text, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), array_keys($about), $about);

        // A cache that doesn't look at `Vary` would show it to people.
        Compat::setHeader('Cache-Control', 'private, no-store');
        Compat::addHeader('Link', "<$page->url>; rel=\"canonical\"");

        return Compat::answerAs('text/markdown', "---\n" . implode("\n", $lines) . "\n---\n\n" . trim($content) . "\n");
    }
}
