<?php

namespace wedevstudios\quickseo\services;

use Craft;
use craft\base\Component;
use craft\models\Site;
use Locale;
use wedevstudios\quickseo\helpers\Hosts;
use wedevstudios\quickseo\helpers\Markdown;
use wedevstudios\quickseo\helpers\Text;
use wedevstudios\quickseo\helpers\Urls;
use wedevstudios\quickseo\Plugin;

/**
 * llms.txt: a site's pages as a short list in Markdown, for AI tools that look for one. Google says it doesn't, and
 * no AI company says that its crawler does.
 */
class LlmsTxt extends Component
{
    /** Pages of each section, those that changed last, and in all. */
    public const EACH = 100;
    public const PAGES = 500;

    /** The whole file, in bytes. */
    public const MAX_BYTES = 100000;

    public function text(Site $site): ?string
    {
        if (!Plugin::getInstance()->getSettings()->llmsTxt || !$site->getEnabled() || !$site->hasUrls) {
            return null;
        }

        return Plugin::getInstance()->getSitemaps()->keep($site, 'llms', fn(): string => $this->write($site));
    }

    private function write(Site $site): string
    {
        $plugin = Plugin::getInstance();
        $text = '# ' . Markdown::escape($plugin->getPlaceholders()->siteName((int)$site->id)) . "\n";
        $description = $plugin->getIdentities()->get((int)$site->id)->description;
        if ($description !== '') {
            $text .= "\n> " . Markdown::escape($description) . "\n";
        }

        $end = $this->languages($site);
        if ($plugin->getSettings()->sitemap) {
            // By its name, this part may be left out by whoever has little room.
            $end .= "\n## Optional\n\n- " . Markdown::link(Craft::t('quick-seo', 'All pages', [], $site->language), $plugin->getSitemaps()->indexUrl($site)) . "\n";
        }
        $room = self::MAX_BYTES - strlen($text) - strlen($end);
        foreach ($plugin->getSitemaps()->newest($site, self::EACH, self::PAGES) as $name => $pages) {
            $part = "\n## " . Markdown::escape($name !== '' ? $name : Craft::t('quick-seo', 'Pages', [], $site->language)) . "\n\n";
            $lines = '';
            foreach ($pages as $page) {
                $line = '- ' . Markdown::link($page['title'] !== '' ? $page['title'] : $page['url'], $page['url'])
                    . ($page['description'] !== '' ? ': ' . Markdown::escape(Text::truncate($page['description'], 200)) : '') . "\n";
                if (strlen($part) + strlen($lines) + strlen($line) > $room) {
                    break;
                }
                $lines .= $line;
            }
            if ($lines !== '') {
                $text .= $part . $lines;
                $room -= strlen($part) + strlen($lines);
            }
        }

        return $text . $end;
    }

    /**
     * The lists of the other sites on the same host.
     */
    private function languages(Site $site): string
    {
        $lines = '';
        foreach (Hosts::sites($site) as $other) {
            if ($other->id !== $site->id) {
                $name = Craft::t('site', (string)$other->getName());
                $language = Locale::getDisplayLanguage($other->language, $other->language) ?: $other->language;
                $lines .= '- ' . Markdown::link(mb_stripos($name, $language) === false ? "$name ($language)" : $name, Urls::page('llms.txt', (int)$other->id)) . "\n";
            }
        }

        return $lines !== '' ? "\n## " . Craft::t('quick-seo', 'Other sites', [], $site->language) . "\n\n$lines" : '';
    }
}
