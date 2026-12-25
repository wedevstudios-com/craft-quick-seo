<?php

use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Source;
use Twig\Token;
use wedevstudios\quickseo\tests\Support\Strings;

const LANGUAGES = ['de', 'es', 'fr', 'nl'];

/** @return array<string, string> */
function translations(string $language): array
{
    return require Strings::root() . "/translations/$language/quick-seo.php";
}

/**
 * The placeholders of a message with their kind: “count,plural”. What's inside the branches of a plural isn't one.
 *
 * @return list<string>
 */
function placeholdersOf(string $message): array
{
    $message = preg_replace('/(?<=[\s}])(one|other|many|few|zero|two|=\d+)\s*\{/', '(', $message);
    preg_match_all('/\{\s*([\w.:]+)\s*(?:,\s*(number|plural|select|date|time))?/', $message, $found, PREG_SET_ORDER);
    $names = array_unique(array_map(static fn(array $one): string => $one[1] . (isset($one[2]) ? ",$one[2]" : ''), $found));
    sort($names);

    return $names;
}

it('knows every text that’s translated', function() {
    // A new call that passes on a text from somewhere else needs a place in Strings, or its texts get no translation.
    expect(Strings::unknownCalls())->toBe([])->and(count(Strings::all()))->toBeGreaterThan(1500);
});

it('has every text in each language, and none that’s gone', function(string $language) {
    $texts = array_map(strval(...), array_keys(Strings::all()));
    $translated = array_map(strval(...), array_keys(translations($language)));

    expect(array_values(array_diff($texts, $translated)))->toBe([])
        ->and(array_values(array_diff($translated, $texts)))->toBe([])
        ->and(array_keys(translations($language), '', true))->toBe([]);
})->with(LANGUAGES);

it('keeps the placeholders and plurals of each text', function(string $language) {
    $wrong = [];
    foreach (translations($language) as $text => $translation) {
        $text = (string)$text;
        if (placeholdersOf($text) !== placeholdersOf($translation)) {
            $wrong[$text] = $translation;
        }
        if (preg_match('/\{\s*(\w+)\s*,\s*plural/', $text, $name)) {
            $values = array_fill_keys(array_map(static fn(string $one): string => explode(',', $one)[0], placeholdersOf($text)), 5);
            foreach ([0, 1, 2, 5, 1000000] as $number) {
                $made = MessageFormatter::formatMessage($language, $translation, [$name[1] => $number] + $values);
                if ($made === false || preg_match('/[{}#]/', $made)) {
                    $wrong[$text] = $translation;
                }
            }
        }
    }

    expect($wrong)->toBe([]);
})->with(LANGUAGES);

it('uses each language’s own quotes and spaces', function(string $language) {
    $foreign = ['de' => '/[”"«»]|(?<=\pL)\'(?=\pL)/u', 'es' => '/[“”"„]/u', 'fr' => '/[“”"„]|«(?!\x{A0})|(?<!\x{A0})»|(?<=\pL)\'(?=\pL)/u', 'nl' => '/[“”"„«»]|(?<=\pL)\'(?=\pL)/u'][$language];
    // JSON in an example has straight quotes.
    $wrong = array_filter(translations($language), static fn(string $translation, string|int $text): bool => !str_contains((string)$text, '"') && preg_match($foreign, $translation) === 1, ARRAY_FILTER_USE_BOTH);

    expect($wrong)->toBe([]);
})->with(LANGUAGES);

it('speaks a user’s language', function(string $language) {
    $translate = static fn(string $text, array $values = []): string => Craft::t('quick-seo', $text, $values, $language);

    expect($translate('Search title'))->toBe(translations(substr($language, 0, 2))['Search title'])
        ->and($translate('Search title'))->not->toBe('Search title')
        ->and(Craft::t('quick-seo', 'Search title', [], 'pl'))->toBe('Search title');
})->with([...LANGUAGES, 'de-AT', 'nl-BE']);

it('has no text in a template that isn’t translated', function() {
    $twig = new Environment(new ArrayLoader());
    $root = Strings::root() . '/templates';
    // Names of products and files, and what stands for a language, a key or a unit.
    $names = '/^(robots\.txt|ads\.txt|security\.txt|llms\.txt|IndexNow|OpenAI|Anthropic|Google Gemini|Mistral|X|JSON-LD|px|ms|URL|ID|HTML|AI|SEO|SEOmatic|Retour|Google|Bing|Yandex|Pinterest|Facebook|PageSpeed|PageSpeed Insights|Search Console|craft-cloud\.yaml|Quick SEO|warn)$/u';
    $isText = static fn(string $text): bool => preg_match('/\p{L}{2,}/u', $text) === 1 && preg_match($names, $text) !== 1;
    $found = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
        $path = substr((string)$file, strlen($root) + 1);
        $stream = $twig->tokenize(new Source((string)file_get_contents((string)$file), $path));
        $html = '';
        $tokens = [];
        while (!$stream->isEOF()) {
            $token = $stream->next();
            $tokens[] = $token;
            $html .= $token->test(Token::TEXT_TYPE) ? $token->getValue() : ($token->test(Token::VAR_START_TYPE) ? "\u{1}" : '');
        }
        // What's between the tags, and the attributes that people read or hear.
        $html = (string)preg_replace(['#<(script|style|code|svg)\b.*?</\1>#s', '/^data-for="\x{1}"| hidden(?=\s*$)/mu'], '', $html);
        preg_match_all('/\b(?:aria-label|aria-description|title|placeholder|alt)="([^"]*)"/', $html, $attributes);
        foreach ([...preg_split('/<[^>]*>|\x{1}/u', $html), ...$attributes[1]] as $text) {
            $text = trim(html_entity_decode((string)$text));
            if ($isText($text)) {
                $found[] = "$path: $text";
            }
        }
        // What's given to Craft's form fields.
        foreach ($tokens as $i => $token) {
            $isLabel = $token->test(Token::NAME_TYPE, ['label', 'instructions', 'tip', 'warning', 'title', 'heading', 'selectionLabel', 'help', 'empty', 'addRowLabel'])
                && ($tokens[$i + 1] ?? $token)->test(Token::PUNCTUATION_TYPE, ':')
                && ($tokens[$i + 2] ?? $token)->test(Token::STRING_TYPE);
            $after = [($tokens[$i + 3] ?? $token)->getValue(), ($tokens[$i + 4] ?? $token)->getValue()];
            // `warning: 'name' in fromFile ? …` asks about a name.
            if ($isLabel && $after !== ['|', 't'] && $after[0] !== 'in' && $isText((string)$tokens[$i + 2]->getValue())) {
                $found[] = "$path: {$tokens[$i + 2]->getValue()}";
            }
        }
    }

    expect($found)->toBe([]);
});

it('has no text in a script', function() {
    $found = [];
    foreach (glob(Strings::root() . '/web/assets/cp/dist/*.js') as $file) {
        if (basename($file) === 'letter-widths.js') {
            continue;
        }
        $code = preg_replace(['#/\*.*?\*/#s', '#^\s*//.*$#m', '#console\.\w+\([^)]*\)#'], '', (string)file_get_contents($file));
        preg_match_all('/([\'"`])((?:(?!\1)[^\\\\\n]|\\\\.)*)\1/', (string)$code, $literals);
        foreach ($literals[2] as $text) {
            // Several words that aren't a selector, or a word that starts a sentence.
            if (preg_match('/^\p{L}+[’\p{L}]* \p{L}+ \p{L}+|^\p{Lu}\p{Ll}+[.!?…]$/u', $text)) {
                $found[] = basename($file) . ": $text";
            }
        }
    }

    expect($found)->toBe([]);
});
