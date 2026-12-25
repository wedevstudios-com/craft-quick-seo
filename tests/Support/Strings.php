<?php

namespace wedevstudios\quickseo\tests\Support;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Every text the plugin has translated, read from its source.
 */
final class Strings
{
    /**
     * Calls that pass on a text from somewhere else, and why that's fine: where the texts come from is read below.
     */
    private const PASSED_ON = [
        'analysis/Messages.php' => 1,
        'controllers/DefaultsController.php' => 1,
        'helpers/Names.php' => 1,
        'helpers/Permissions.php' => 1,
        'mcp/Tools.php' => 1,
        'models/Redirect.php' => 2,
        'schema/Catalogue.php' => 2,
        'schema/MainItem.php' => 2,
        'schema/Mapping.php' => 1,
        'services/Activity.php' => 2,
        'templates/_redirects/_parts.twig' => 1,
    ];

    /**
     * @return array<string, list<string>> The files each text is in
     */
    public static function all(): array
    {
        [$texts] = self::read();
        foreach (self::labels(require self::root() . '/data/schema.php') as $label) {
            $texts[$label][] = 'data/schema.php';
        }
        ksort($texts);

        return $texts;
    }

    /**
     * Calls whose text can't be read from the source, and that aren't known.
     *
     * @return array<string, int>
     */
    public static function unknownCalls(): array
    {
        [, $calls] = self::read();

        return array_diff_assoc($calls, self::PASSED_ON) + array_diff_assoc(self::PASSED_ON, $calls);
    }

    public static function root(): string
    {
        return dirname(__DIR__, 2) . '/src';
    }

    /**
     * @return array{array<string, list<string>>, array<string, int>}
     */
    private static function read(): array
    {
        $texts = [];
        $calls = [];
        $root = self::root();
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
            $path = substr((string)$file, strlen($root) + 1);
            [$found, $unread] = match (true) {
                str_starts_with($path, 'translations/') => [[], 0],
                str_ends_with($path, '.php') => self::fromPhp((string)file_get_contents((string)$file)),
                str_ends_with($path, '.twig') => self::fromTwig((string)file_get_contents((string)$file)),
                default => [[], 0],
            };
            foreach (array_unique($found) as $text) {
                $texts[$text][] = $path;
            }
            if ($unread > 0) {
                $calls[$path] = $unread;
            }
        }
        ksort($calls);

        return [$texts, $calls];
    }

    /**
     * `Craft::t('quick-seo', '…')`, `Craft::t(self::HANDLE, '…')`, `$t('…')` and the titles of the tools for assistants.
     *
     * @return array{list<string>, int}
     */
    private static function fromPhp(string $code): array
    {
        $tokens = array_values(array_filter(token_get_all($code), static fn(array|string $token): bool => !is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
        $text = static fn(int $at): string => is_array($tokens[$at] ?? '') ? $tokens[$at][1] : ($tokens[$at] ?? '');
        $isTool = str_contains($code, '#[McpTool(');
        $texts = [];
        $unread = 0;
        foreach (array_keys($tokens) as $i) {
            $start = match (true) {
                $text($i) === 't' && $text($i - 1) === '::' && $text($i + 1) === '(' && $text($i + 2) === "'quick-seo'" => $i + 4,
                $text($i) === 't' && $text($i - 1) === '::' && $text($i + 1) === '(' && $text($i + 2) === 'self' && $text($i + 4) === 'HANDLE' => $i + 6,
                $text($i) === '$t' && $text($i + 1) === '(' => $i + 2,
                $text($i) === 'inLanguage' && $text($i + 1) === '(' && $text($i + 4) === "'quick-seo'" => $i + 6,
                $isTool && $text($i) === 'title' && $text($i + 1) === ':' => $i + 2,
                default => null,
            };
            if ($start === null) {
                continue;
            }
            $isText = is_array($tokens[$start]) && $tokens[$start][0] === T_CONSTANT_ENCAPSED_STRING;
            if ($isText && in_array($text($start + 1), [')', ','], true)) {
                $texts[] = self::unquote($text($start));
            } else {
                $unread++;
            }
        }

        return [$texts, $unread];
    }

    /**
     * `'…'|t('quick-seo')`, and what the pagination of a list says.
     *
     * @return array{list<string>, int}
     */
    private static function fromTwig(string $template): array
    {
        $string = '(\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*")';
        preg_match_all("/$string\s*\|\s*t\(\s*'quick-seo'/s", $template, $filters);
        $calls = preg_match_all("/\|\s*t\(\s*'quick-seo'/", $template);
        preg_match_all("/\.pagination\([^\n]*,\s*$string\)/", $template, $lists);

        return [array_map(self::unquote(...), [...$filters[1], ...$lists[1]]), $calls - count($filters[1])];
    }

    private static function unquote(string $literal): string
    {
        $text = substr($literal, 1, -1);

        return $literal[0] === '"' ? stripcslashes($text) : strtr($text, ['\\\\' => '\\', "\\'" => "'"]);
    }

    /**
     * @param array<string, mixed> $data
     * @return list<string>
     */
    private static function labels(array $data): array
    {
        $labels = array_values($data['businesses']);
        foreach ($data['types'] as $type) {
            array_push($labels, $type['label'], ...array_column($type['properties'] ?? [], 'label'));
        }

        return $labels;
    }
}
