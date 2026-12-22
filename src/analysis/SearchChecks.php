<?php

namespace wedevstudios\quickseo\analysis;

/**
 * The checks that depend on what's typed in the SEO field: the title, the description and the focus keywords.
 * The field runs them in the browser with every letter (web/assets/cp/dist/analysis.js); this does the same for
 * scores that are stored. tests/fixtures/analysis.json holds both to the same cases.
 */
final class SearchChecks
{
    /** How much room search results have, in pixels: one line for the title, two for the description. */
    public const TITLE_WIDTH = 580;
    public const DESCRIPTION_WIDTH = 920;

    private const SHORT_TITLE = 200;
    private const SHORT_DESCRIPTION = 450;
    private const LONG_KEYWORD = 4;

    /**
     * What these checks need to know about the page's text: for each part, the words to compare with a space
     * between them.
     *
     * @return array{address: ?string, intro: string, sentences: string[], headings: string[], alts: string[], forms: array<int, array{string, string}>}
     */
    public static function facts(Structure $structure, ?string $address, Language $language): array
    {
        $fold = static fn(string $text): string => implode(' ', Words::tokens($text));
        $alts = array_map(static fn(array $image): string => $fold((string)$image['alt']), $structure->images);

        return [
            'address' => $address !== null ? $fold(rawurldecode($address)) : null,
            'intro' => $fold($structure->intro()),
            'sentences' => array_values(array_filter(array_map($fold, Words::sentences($structure->text(), $language)))),
            'headings' => array_values(array_filter(array_map(static fn(array $heading): string => $fold($heading['text']), $structure->headings()))),
            'alts' => array_values(array_filter($alts)),
            'forms' => $language->forms(),
        ];
    }

    /**
     * @param array{title: string, description: string, descriptionSource: string, keywords: string[]} $page
     * @param array{address: ?string, intro: string, sentences: string[], headings: string[], alts: string[], forms: array<int, array{string, string}>} $facts
     * @return Check[]
     */
    public static function run(array $page, array $facts): array
    {
        return [
            self::title($page['title']),
            self::description($page['description'], $page['descriptionSource']),
            ...self::keyword($page, $facts),
        ];
    }

    /**
     * Where the other focus keywords are missing. They don't count in the score.
     *
     * @param array{title: string, description: string, descriptionSource: string, keywords: string[]} $page
     * @param array{address: ?string, intro: string, sentences: string[], headings: string[], alts: string[], forms: array<int, array{string, string}>} $facts
     * @return array<int, array{keyword: string, missing: string[]}>
     */
    public static function others(array $page, array $facts): array
    {
        $others = [];
        foreach (array_slice($page['keywords'], 1) as $keyword) {
            $phrase = new Phrase($keyword, $facts['forms']);
            $places = ['title' => Words::tokens($page['title']), 'description' => Words::tokens($page['description'])];
            if ($facts['sentences'] !== []) {
                $places['text'] = array_merge(...array_map(self::split(...), [...$facts['sentences'], ...$facts['headings']]));
            }
            $others[] = ['keyword' => $keyword, 'missing' => array_keys(array_filter($places, static fn(array $tokens): bool => $phrase->in($tokens) === Phrase::NONE))];
        }

        return $others;
    }

    private static function title(string $title): Check
    {
        $width = Widths::of($title, Widths::TITLE_SIZE);

        return match (true) {
            $width > self::TITLE_WIDTH => new Check('title', Check::WARN, 'long', ['width' => $width, 'limit' => self::TITLE_WIDTH]),
            $width < self::SHORT_TITLE => new Check('title', Check::WARN, 'short'),
            default => new Check('title', Check::GOOD, 'good'),
        };
    }

    private static function description(string $description, string $source): Check
    {
        $width = Widths::of($description, Widths::DESCRIPTION_SIZE);

        return match (true) {
            $description === '' => new Check('description', Check::BAD, 'missing'),
            $source === 'content' => new Check('description', Check::WARN, 'content'),
            $width > self::DESCRIPTION_WIDTH => new Check('description', Check::WARN, 'long', ['width' => $width, 'limit' => self::DESCRIPTION_WIDTH]),
            $width < self::SHORT_DESCRIPTION => new Check('description', Check::WARN, 'short'),
            default => new Check('description', Check::GOOD, 'good'),
        };
    }

    /**
     * @param array{title: string, description: string, descriptionSource: string, keywords: string[]} $page
     * @param array{address: ?string, intro: string, sentences: string[], headings: string[], alts: string[], forms: array<int, array{string, string}>} $facts
     * @return Check[]
     */
    private static function keyword(array $page, array $facts): array
    {
        $keyword = $page['keywords'][0] ?? '';
        $phrase = new Phrase($keyword, $facts['forms']);
        if ($phrase->tokens === []) {
            return [new Check('keyword', Check::BAD, 'none')];
        }
        $values = ['keyword' => $keyword];
        $states = [Phrase::WHOLE => [Check::GOOD, 'good'], Phrase::WORDS => [Check::WARN, 'words'], Phrase::NONE => [Check::BAD, 'none']];
        $checks = [];
        if (count($phrase->tokens) > self::LONG_KEYWORD) {
            $checks[] = new Check('keyword-length', Check::WARN, 'long', $values);
        }
        [$state, $finding] = $states[$phrase->in(Words::tokens($page['title']))];
        $checks[] = new Check('keyword-title', $state, $finding, $values);
        if ($page['description'] !== '') {
            $checks[] = self::oneOf('keyword-description', $phrase->in(Words::tokens($page['description'])) !== Phrase::NONE, $values);
        }
        if ($facts['intro'] !== '') {
            [$state, $finding] = $states[$phrase->in(self::split($facts['intro']))];
            $checks[] = new Check('keyword-intro', $state, $finding, $values);
        }
        if ($facts['address'] !== null) {
            $checks[] = self::oneOf('keyword-address', $phrase->in(self::split($facts['address'])) !== Phrase::NONE, $values);
        }
        if ($facts['sentences'] !== []) {
            $checks[] = self::text($phrase, $facts, $values);
        }
        if ($facts['alts'] !== []) {
            $checks[] = self::oneOf('keyword-image', self::isInOne($phrase, $facts['alts']), $values);
        }

        return $checks;
    }

    /**
     * Whether the text uses the keyword, and as people would: a share of all words says little about that.
     *
     * @param array{sentences: string[], headings: string[]} $facts
     * @param array<string, string> $values
     */
    private static function text(Phrase $phrase, array $facts, array $values): Check
    {
        $counts = array_map(static fn(string $sentence): int => $phrase->countIn(self::split($sentence)), $facts['sentences']);
        $with = count(array_filter($counts));

        return match (true) {
            $with === 0 && !self::isInOne($phrase, $facts['headings']) => new Check('keyword-text', Check::BAD, 'none', $values),
            max($counts) >= 3 || (count($counts) >= 6 && $with * 2 > count($counts)) => new Check('keyword-text', Check::BAD, 'repeated', $values),
            $facts['headings'] !== [] && !self::isInOne($phrase, $facts['headings']) => new Check('keyword-text', Check::WARN, 'headings', $values),
            default => new Check('keyword-text', Check::GOOD, 'good', $values),
        };
    }

    /**
     * @param array<string, string> $values
     */
    private static function oneOf(string $id, bool $isThere, array $values): Check
    {
        return $isThere ? new Check($id, Check::GOOD, 'good', $values) : new Check($id, Check::WARN, 'none', $values);
    }

    /**
     * @param string[] $parts
     */
    private static function isInOne(Phrase $phrase, array $parts): bool
    {
        foreach ($parts as $part) {
            if ($phrase->in(self::split($part)) !== Phrase::NONE) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return string[]
     */
    private static function split(string $tokens): array
    {
        return explode(' ', $tokens);
    }
}
