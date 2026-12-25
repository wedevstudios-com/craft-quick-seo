<?php

namespace wedevstudios\quickseo\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\db\Table as CraftTable;
use craft\helpers\Json;
use craft\models\Site;
use wedevstudios\quickseo\fields\SeoField;
use wedevstudios\quickseo\helpers\Csv;
use wedevstudios\quickseo\helpers\Urls;
use wedevstudios\quickseo\models\SeoValue;
use wedevstudios\quickseo\Plugin;

/**
 * What editors have set for pages, as a CSV file: out for a spreadsheet, and back in. Rows belong to pages by their ID
 * and site, and a file that nobody has changed changes nothing.
 */
class PageFiles extends Component
{
    public const MAX_ROWS = 20000;
    public const MAX_BYTES = 10 * 1024 * 1024;

    /** Columns that only say what a row is about. */
    public const ABOUT = ['id', 'site', 'url', 'name'];

    /** Columns with values, by the names they have everywhere else. An empty cell is a value that isn't set. */
    public const VALUES = [
        'title', 'description', 'keywords', 'socialTitle', 'socialDescription', 'socialImage', 'noindex', 'nofollow', 'noimageindex',
        'nosnippet', 'canonical', 'sitemap', 'schemaType', 'customSchema', 'breadcrumbTitle',
    ];

    private const CHUNK = 500;

    /**
     * @param array{filter?: ?string, search?: string, source?: ?string, sort?: string, sources?: string[]|null} $criteria
     * Of {@see PageIndex::find()}
     */
    public function csv(Site $site, array $criteria = []): string
    {
        $index = Plugin::getInstance()->getPageIndex();
        $lines = [[...self::ABOUT, ...self::VALUES]];
        for ($offset = 0; ; $offset += self::CHUNK) {
            $rows = $index->find($site->id, $criteria, self::CHUNK, $offset)['rows'];
            $values = $this->values(array_map(intval(...), array_column($rows, 'elementId')), $site->id);
            foreach ($rows as $row) {
                $lines[] = [
                    $row['elementId'],
                    $site->handle,
                    Urls::page((string)$row['uri'], $site->id),
                    $row['name'],
                    ...self::cells($values[(int)$row['elementId']] ?? new SeoValue()),
                ];
            }
            if (count($rows) < self::CHUNK) {
                return Csv::encode($lines);
            }
        }
    }

    /**
     * The rows of a file, for {@see \wedevstudios\quickseo\import\Pages}.
     *
     * @param Site $site The site of rows that don't say one
     * @return array{rows: array<int, array{line: int, id: int, site: int, values: array<string, string>}>, problems: array<int, array{line: int, message: string}>}
     */
    public function read(string $csv, Site $site): array
    {
        $result = ['rows' => [], 'problems' => []];
        $problem = static function(int $line, string $message) use (&$result): void {
            $result['problems'][] = ['line' => $line, 'message' => $message];
        };
        $rows = Csv::decode($csv, self::MAX_ROWS + 2);
        $columns = [];
        foreach ($rows !== [] ? reset($rows) : [] as $i => $heading) {
            foreach ([...self::ABOUT, ...self::VALUES] as $name) {
                if (strcasecmp((string)preg_replace('/[^a-z]+/i', '', $heading), $name) === 0) {
                    $columns[$name] ??= $i;
                }
            }
        }
        $names = array_values(array_intersect(self::VALUES, array_keys($columns)));
        if (!isset($columns['id']) || $names === []) {
            $problem(1, Craft::t('quick-seo', 'The first row must have the names of the columns: “id”, and at least one of those with values, such as “title”. Export a file to see them all.'));

            return $result;
        }
        unset($rows[array_key_first($rows)]);
        if (count($rows) > self::MAX_ROWS) {
            $problem(self::MAX_ROWS + 1, Craft::t('quick-seo', 'Only the first {number, number} rows are read. Split the file to import the rest.', ['number' => self::MAX_ROWS]));
            $rows = array_slice($rows, 0, self::MAX_ROWS, true);
        }
        $sites = array_column(Craft::$app->getSites()->getAllSites(true), 'id', 'handle');
        $seen = [];
        foreach ($rows as $line => $row) {
            $cell = static fn(string $name): string => isset($columns[$name]) ? (string)($row[$columns[$name]] ?? '') : '';
            $id = trim($cell('id'));
            $handle = trim($cell('site'));
            $siteId = $handle !== '' ? $sites[$handle] ?? null : $site->id;
            if (!ctype_digit($id) || strlen($id) > 10) {
                $problem($line, Craft::t('quick-seo', 'The row has no ID.'));
            } elseif ($siteId === null) {
                $problem($line, Craft::t('quick-seo', 'There’s no site “{site}”.', ['site' => $handle]));
            } elseif (isset($seen["$id $siteId"])) {
                $problem($line, Craft::t('quick-seo', 'Line {line} is for the same page.', ['line' => $seen["$id $siteId"]]));
            } else {
                $seen["$id $siteId"] = $line;
                $result['rows'][] = ['line' => $line, 'id' => (int)$id, 'site' => (int)$siteId, 'values' => array_combine($names, array_map($cell, $names))];
            }
        }

        return $result;
    }

    /**
     * @return array<int, scalar|null> In the order of the columns
     */
    private static function cells(SeoValue $value): array
    {
        return array_map(static function(string $name) use ($value): string|int|null {
            $cell = $value->$name;

            return match (true) {
                is_bool($cell) => $cell ? 'yes' : 'no',
                is_array($cell) => implode(', ', $cell),
                default => $cell,
            };
        }, self::VALUES);
    }

    /**
     * What's stored for some pages. This doesn't load the pages: a site can have very many.
     *
     * @param int[] $ids
     * @return array<int, SeoValue>
     */
    private function values(array $ids, int $siteId): array
    {
        $values = $uids = [];
        $rows = (new Query())
            ->select(['es.elementId', 'es.content', 'e.fieldLayoutId'])
            ->from(['es' => CraftTable::ELEMENTS_SITES])
            ->innerJoin(['e' => CraftTable::ELEMENTS], '[[e.id]] = [[es.elementId]]')
            ->where(['es.elementId' => $ids, 'es.siteId' => $siteId])
            ->all();
        foreach ($rows as $row) {
            $layoutId = (int)$row['fieldLayoutId'];
            $uids[$layoutId] ??= SeoField::layoutElementUid($layoutId) ?? '';
            $content = is_string($row['content']) ? Json::decodeIfJson($row['content']) : $row['content'];
            if ($uids[$layoutId] !== '' && is_array($content)) {
                $values[(int)$row['elementId']] = SeoValue::from($content[$uids[$layoutId]] ?? null);
            }
        }

        return $values;
    }
}
