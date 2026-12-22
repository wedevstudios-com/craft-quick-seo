<?php

namespace wedevstudios\quickseo\analysis;

/**
 * The checks of a page's text: how long and how readable it is, its headings, links and images, and whether
 * someone who looks for an answer finds one. Each only runs where the entry's fields make it possible to pass.
 */
final class TextChecks
{
    /** Shorter texts don't need headings, lists or sources. */
    private const LONG_TEXT = 300;
    private const SHORT_TEXT = 200;

    private const MIN_READABLE_WORDS = 50;
    private const MIN_READABLE_SENTENCES = 3;
    private const LONG_ANSWER = 60;
    private const LONG_PARAGRAPH = 150;
    private const LONG_SECTION = 300;
    private const LONG_ALT = 125;
    private const OLD_MONTHS = 12;

    private const NOBODY = ['admin', 'administrator', 'author', 'editor', 'user', 'webmaster', 'redaktion', 'autor', 'autorin', 'auteur', 'redactie', 'team'];

    /** The reading ease of the text, once the checks ran. */
    private ?int $ease = null;

    /**
     * @param string[]|null $authors The names of the authors, for a kind of page that has some
     * @param int $months How long ago the page changed
     */
    public function __construct(
        private readonly Structure $structure,
        private readonly Language $language,
        private readonly ?array $authors = null,
        private readonly int $months = 0,
    ) {
    }

    /**
     * @return Check[]
     */
    public function run(): array
    {
        $isLong = $this->structure->words >= self::LONG_TEXT;
        $checks = [];
        if ($this->structure->hasTextField) {
            $checks = [
                $this->length(),
                ...$this->structure->hasMarkupField ? $this->links($isLong) : [],
                ...$this->headings(),
                ...$isLong ? $this->answers() : [],
                ...$this->readability(),
            ];
        }

        return [...$checks, ...$this->images(), ...$this->author(), ...$this->age()];
    }

    /**
     * How easy the text is to read, from 0 to 100. Null when that can't be said.
     */
    public function ease(): ?int
    {
        return $this->ease;
    }

    private function length(): Check
    {
        $words = $this->structure->words;

        return match (true) {
            $words === 0 => new Check('length', Check::BAD, 'empty'),
            $words < self::SHORT_TEXT => new Check('length', Check::BAD, 'short', ['words' => $words]),
            $words < self::LONG_TEXT => new Check('length', Check::WARN, 'short', ['words' => $words]),
            default => new Check('length', Check::GOOD, 'good', ['words' => $words]),
        };
    }

    /**
     * @return Check[]
     */
    private function links(bool $isLong): array
    {
        if ($this->structure->words === 0) {
            return [];
        }
        $pages = count($this->structure->internalLinks);
        $sites = count($this->structure->externalLinks);
        $checks = [$pages > 0 ? new Check('links', Check::GOOD, 'good', ['number' => $pages]) : new Check('links', Check::WARN, 'none')];
        if ($isLong) {
            $checks[] = $sites > 0 ? new Check('sources', Check::GOOD, 'good', ['number' => $sites]) : new Check('sources', Check::WARN, 'none');
        }

        return $checks;
    }

    /**
     * @return Check[]
     */
    private function headings(): array
    {
        $headings = array_filter($this->structure->headings(), static fn(array $heading): bool => $heading['level'] > 0);
        if ($headings === []) {
            return [];
        }
        // The page's title is the first heading.
        $before = 1;
        foreach ($headings as $heading) {
            if ($heading['level'] === 1) {
                return [new Check('headings', Check::WARN, 'main', ['heading' => $heading['text']])];
            }
            if ($heading['level'] > $before + 1) {
                return [new Check('headings', Check::WARN, 'skipped', ['heading' => $heading['text'], 'level' => $heading['level'], 'before' => $before])];
            }
            $before = $heading['level'];
        }

        return [new Check('headings', Check::GOOD, 'good')];
    }

    /**
     * Whether a long text gives an answer that search results and AI assistants can quote.
     *
     * @return Check[]
     */
    private function answers(): array
    {
        $checks = [];
        $intro = $this->structure->intro();
        if ($intro !== '') {
            $words = Words::count($intro);
            $sentences = Words::sentences($intro, $this->language);
            $checks[] = match (true) {
                $words > self::LONG_ANSWER => new Check('answer', Check::WARN, 'long', ['words' => $words, 'limit' => self::LONG_ANSWER]),
                count($sentences) === 1 && preg_match('/[?？؟]\s*$/u', $intro) => new Check('answer', Check::WARN, 'question'),
                default => new Check('answer', Check::GOOD, 'good'),
            };
        }
        $headings = $this->structure->headings();
        if ($headings !== []) {
            $questions = array_filter($headings, fn(array $heading): bool => $this->language->isQuestion($heading['text']));
            $checks[] = $questions !== [] ? new Check('questions', Check::GOOD, 'good') : new Check('questions', Check::WARN, 'none');
        }
        if ($this->structure->hasMarkupField) {
            $checks[] = $this->structure->lists + $this->structure->tables > 0 ? new Check('lists', Check::GOOD, 'good') : new Check('lists', Check::WARN, 'none');
        }

        return $checks;
    }

    /**
     * @return Check[]
     */
    private function readability(): array
    {
        $text = $this->structure->text(true);
        $sentences = array_map(Words::of(...), $plain = Words::sentences($text, $this->language));
        $words = array_sum(array_map(count(...), $sentences));
        $count = count($sentences);
        $checks = [];
        if ($words >= self::MIN_READABLE_WORDS && $count >= self::MIN_READABLE_SENTENCES) {
            if (!$this->language->isKnown()) {
                $checks[] = new Check('ease', Check::INFO, 'language');
            } else {
                $checks = [...$this->easeOf($sentences, $words), $this->sentences($sentences, $plain), ...$this->wording($sentences, $plain), $this->openings($sentences)];
            }
            $checks[] = $this->paragraphs();
        }
        if ($this->structure->words > self::LONG_SECTION) {
            $checks[] = $this->sections();
        }

        return $checks;
    }

    /**
     * @param string[][] $sentences
     * @return Check[]
     */
    private function easeOf(array $sentences, int $words): array
    {
        $syllables = 0;
        foreach ($sentences as $sentence) {
            foreach ($sentence as $word) {
                $syllables += $this->language->syllables($word);
            }
        }
        $ease = $this->language->readingEase($words, count($sentences), $syllables);
        if ($ease === null) {
            return [];
        }
        $this->ease = max(0, min(100, (int)round($ease)));
        $values = ['ease' => $this->ease];

        return [ match (true) {
            $this->ease >= 60 => new Check('ease', Check::GOOD, 'good', $values),
            $this->ease >= 50 => new Check('ease', Check::WARN, 'fair', $values),
            default => new Check('ease', Check::BAD, 'hard', $values),
        }];
    }

    /**
     * @param string[][] $sentences
     * @param string[] $plain The same sentences as they're written
     */
    private function sentences(array $sentences, array $plain): Check
    {
        $limit = $this->language->longSentence();
        $lengths = array_map(count(...), $sentences);
        $share = self::share(count(array_filter($lengths, static fn(int $words): bool => $words > $limit)), count($sentences));
        if ($share <= 25) {
            return new Check('sentences', Check::GOOD, 'good');
        }
        $longest = Words::of($plain[(int)array_search(max($lengths), $lengths, true)]);

        return new Check('sentences', $share > 30 ? Check::BAD : Check::WARN, 'long', ['share' => $share, 'limit' => $limit, 'start' => implode(' ', array_slice($longest, 0, 6))]);
    }

    /**
     * @param string[][] $sentences
     * @param string[] $plain
     * @return Check[]
     */
    private function wording(array $sentences, array $plain): array
    {
        $checks = [];
        if ($this->language->isPassive([]) !== null) {
            $share = self::share(count(array_filter($sentences, fn(array $words): bool => (bool)$this->language->isPassive($words))), count($sentences));
            $checks[] = $share > 10
                ? new Check('passive', $share > 15 ? Check::BAD : Check::WARN, 'many', ['share' => $share])
                : new Check('passive', Check::GOOD, 'good');
        }
        if ($this->language->hasTransition('') !== null) {
            $share = self::share(count(array_filter($plain, fn(string $sentence): bool => (bool)$this->language->hasTransition($sentence))), count($sentences));
            [$first, $second] = $this->language->transitionExamples();
            $checks[] = $share < 30
                ? new Check('transitions', $share < 20 ? Check::BAD : Check::WARN, 'few', ['share' => $share, 'first' => $first, 'second' => $second])
                : new Check('transitions', Check::GOOD, 'good');
        }

        return $checks;
    }

    /**
     * @param string[][] $sentences
     */
    private function openings(array $sentences): Check
    {
        $before = '';
        $run = 0;
        foreach ($sentences as $words) {
            $first = mb_strtolower($words[0] ?? '');
            $run = $first !== '' && $first === $before ? $run + 1 : 1;
            $before = $first;
            if ($run === 3) {
                return new Check('openings', Check::WARN, 'same', ['word' => $words[0]]);
            }
        }

        return new Check('openings', Check::GOOD, 'good');
    }

    private function paragraphs(): Check
    {
        $long = count(array_filter($this->structure->blocks, static fn(array $block): bool => $block['kind'] === Structure::PROSE && $block['words'] > self::LONG_PARAGRAPH));

        return $long > 0
            ? new Check('paragraphs', Check::WARN, 'long', ['number' => $long, 'limit' => self::LONG_PARAGRAPH])
            : new Check('paragraphs', Check::GOOD, 'good');
    }

    /**
     * How long the text goes on without a heading.
     */
    private function sections(): Check
    {
        $longest = $run = 0;
        foreach ($this->structure->blocks as $block) {
            $run = $block['kind'] === 'heading' ? 0 : $run + $block['words'];
            $longest = max($longest, $run);
        }

        return $longest > self::LONG_SECTION
            ? new Check('sections', $longest > self::LONG_SECTION + 50 ? Check::BAD : Check::WARN, 'long', ['words' => $longest])
            : new Check('sections', Check::GOOD, 'good');
    }

    /**
     * @return Check[]
     */
    private function images(): array
    {
        $images = $this->structure->images;
        if ($images === []) {
            return $this->structure->hasImageField ? [new Check('images', Check::WARN, 'none')] : [];
        }
        $checks = [new Check('images', Check::GOOD, 'good', ['number' => count($images)])];
        $missing = array_filter($images, static fn(array $image): bool => $image['alt'] === null);
        $checks[] = $missing !== []
            ? new Check('alt', Check::BAD, 'missing', ['number' => count($missing)], self::named($missing))
            : new Check('alt', Check::GOOD, 'good');
        // An empty alternative text in rich text says that the image is only decoration.
        $described = array_filter($images, static fn(array $image): bool => (string)$image['alt'] !== '');

        return $described !== [] ? [...$checks, $this->altQuality($described)] : $checks;
    }

    /**
     * @param array<int, array{id: ?int, name: string, place: string, alt: ?string, inText: bool}> $images
     */
    private function altQuality(array $images): Check
    {
        $isRepeating = static function(string $alt): bool {
            $words = array_filter(Words::tokens($alt), static fn(string $word): bool => mb_strlen($word) > 3);

            return $words !== [] && max(array_count_values($words)) >= 3;
        };
        $count = array_count_values(array_map(static fn(array $image): string => Words::plain((string)$image['alt']), $images));
        $problems = [
            'words' => $isRepeating,
            'file' => static fn(string $alt): bool => (bool)preg_match('/\.(?:jpe?g|png|gif|webp|avif|svg|tiff?|heic)$/i', $alt) || (bool)preg_match('/^(?:img|dsc|dscn|image|photo|screenshot)[\s_-]*\d+$/i', $alt) || (bool)preg_match('/^\S+[_-]\S+[_-]\S+$/', $alt),
            'phrase' => $this->language->startsLikeImage(...),
            'short' => static fn(string $alt): bool => mb_strlen($alt) < 4 && !preg_match('/[' . Words::RUNS . ']/u', $alt),
            'long' => static fn(string $alt): bool => mb_strlen($alt) > self::LONG_ALT,
        ];
        foreach ($problems as $finding => $has) {
            $found = array_filter($images, static fn(array $image): bool => $has((string)$image['alt']));
            if ($found !== []) {
                return new Check('alt-quality', $finding === 'words' ? Check::BAD : Check::WARN, $finding, ['number' => count($found), 'limit' => self::LONG_ALT], self::named($found));
            }
        }
        // The same image twice may have the same text.
        $same = array_filter($images, static fn(array $image): bool => $count[Words::plain((string)$image['alt'])] > 1);
        if (count(array_unique(array_map(static fn(array $image): string => $image['id'] . $image['name'], $same))) > 1) {
            return new Check('alt-quality', Check::WARN, 'same', ['number' => count($same)], self::named($same));
        }

        return new Check('alt-quality', Check::GOOD, 'good');
    }

    /**
     * @return Check[]
     */
    private function author(): array
    {
        if ($this->authors === null) {
            return [];
        }
        $names = array_filter($this->authors, static fn(string $name): bool => !in_array(Words::plain($name), self::NOBODY, true));

        return [ match (true) {
            $names !== [] => new Check('author', Check::GOOD, 'good'),
            $this->authors !== [] => new Check('author', Check::WARN, 'nobody', ['name' => $this->authors[0]]),
            default => new Check('author', Check::WARN, 'none'),
        }];
    }

    /**
     * Time alone doesn't make a page worse, so its age is only mentioned.
     *
     * @return Check[]
     */
    private function age(): array
    {
        return $this->authors !== null && $this->months >= self::OLD_MONTHS ? [new Check('age', Check::INFO, 'old', ['months' => $this->months])] : [];
    }

    /**
     * The images a check is about. `id` is the asset to open, for those whose alternative text is there.
     *
     * @param array<int, array{id: ?int, name: string, place: string, alt: ?string, inText: bool}> $images
     * @return array<int, array{id: ?int, name: string, place: string}>
     */
    private static function named(array $images): array
    {
        return array_values(array_map(static fn(array $image): array => ['id' => $image['inText'] ? null : $image['id'], 'name' => $image['name'], 'place' => $image['place']], array_slice($images, 0, 10)));
    }

    private static function share(int $part, int $of): int
    {
        return (int)round($part * 100 / max(1, $of));
    }
}
