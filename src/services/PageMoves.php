<?php

namespace wedevstudios\quickseo\services;

use Craft;
use craft\base\Component;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\db\Query;
use craft\db\Table as CraftTable;
use craft\elements\Entry;
use craft\helpers\Db;
use craft\helpers\ElementHelper;
use DateTime;
use wedevstudios\quickseo\db\Table;
use wedevstudios\quickseo\helpers\Addresses;
use wedevstudios\quickseo\helpers\PublicPages;
use wedevstudios\quickseo\models\Redirect;
use wedevstudios\quickseo\models\Settings;
use wedevstudios\quickseo\Plugin;

/**
 * Redirects the plugin makes by itself: from the old address of a page that moved, and for pages that were deleted.
 *
 * Only pages that visitors could open are redirected, each on its own site. Rules that people made always stay as they
 * are, and nothing is ever sent to the home page.
 */
class PageMoves extends Component
{
    /** @var array<string, string> The addresses that public pages had before a change, by element and site */
    private array $before = [];

    /** @var array<int, array<int, string>> The addresses of public pages about to be deleted, by element and site */
    private array $deleting = [];

    /**
     * Before an element is saved or gets its new address: notes the one it has.
     */
    public function noteBefore(ElementInterface $element): void
    {
        if (!self::hasPages($element)) {
            return;
        }
        $key = "$element->id:$element->siteId";
        $uri = self::publicUris($element, (int)$element->siteId)[(int)$element->siteId] ?? null;
        if ($uri !== null) {
            $this->before[$key] = $uri;
        } else {
            unset($this->before[$key]);
        }
    }

    /**
     * After an element was saved or got its new address: redirects the old one when they differ.
     */
    public function noteAfter(ElementInterface $element): void
    {
        $key = "$element->id:$element->siteId";
        $old = $this->before[$key] ?? null;
        unset($this->before[$key]);
        if ($old === null || (string)$element->uri === '' || Addresses::hash(Addresses::ofUri($old)) === Addresses::hash(Addresses::ofUri((string)$element->uri))) {
            return;
        }
        if (!PublicPages::isPublic($element)) {
            return;
        }
        $siteId = (int)$element->siteId;
        // The page is there now, so what the plugin made for this address is over.
        $this->forget((string)$element->uri, $siteId);
        if ($element->uri === Element::HOMEPAGE_URI || !Plugin::getInstance()->getDefaults()->forElement($element)->flag('redirects')) {
            return;
        }
        $isSameName = basename($old) === basename((string)$element->uri);
        $this->redirect($old, $siteId, Addresses::ofUri((string)$element->uri), 301, $isSameName ? Redirect::MOVED : Redirect::CHANGED);
    }

    /**
     * Before an element is deleted: notes its public pages, on all sites or one.
     */
    public function noteDeletion(ElementInterface $element, bool $everywhere = true): void
    {
        if (self::hasPages($element) && $element->dateDeleted === null) {
            $this->deleting[(int)$element->id] = self::publicUris($element, $everywhere ? null : (int)$element->siteId);
        }
    }

    /**
     * After an element was deleted: says that its pages are gone, or sends visitors to the page above, as the
     * settings say.
     */
    public function handleDeletion(ElementInterface $element): void
    {
        $uris = $this->deleting[(int)$element->id] ?? [];
        unset($this->deleting[(int)$element->id]);
        $mode = Plugin::getInstance()->getSettings()->deletedPages;
        if ($mode === Settings::DELETED_NOTHING || $uris === [] || !Plugin::getInstance()->getDefaults()->forElement($element)->flag('redirects')) {
            return;
        }
        foreach ($uris as $siteId => $uri) {
            $parent = $mode === Settings::DELETED_PARENT ? self::pageAbove($uri, $siteId) : null;
            $this->redirect($uri, $siteId, $parent, $parent !== null ? 301 : 410, Redirect::DELETED);
        }
    }

    /**
     * After an element was restored: its pages are back.
     */
    public function handleRestore(ElementInterface $element): void
    {
        if (self::hasPages($element)) {
            foreach (self::publicUris($element) as $siteId => $uri) {
                $this->forget($uri, $siteId, [Redirect::DELETED]);
            }
        }
    }

    /**
     * Makes or renews a rule for an old address, and leads those that led there straight to the new one.
     */
    private function redirect(string $uri, int $siteId, ?string $target, int $statusCode, string $origin): void
    {
        if ($uri === Element::HOMEPAGE_URI) {
            return;
        }
        $redirect = new Redirect([
            'siteId' => $siteId,
            'source' => Addresses::ofUri($uri),
            'target' => $target,
            'statusCode' => $statusCode,
            'origin' => $origin,
        ]);
        $existing = (new Query())
            ->select(['id', 'origin', 'enabled', 'siteId'])
            ->from(Table::REDIRECTS)
            ->where(['sourceHash' => $redirect->sourceHash(), 'matchType' => Redirect::EXACT])
            ->andWhere(['or', ['siteId' => $siteId], ['siteId' => null]])
            ->all();
        foreach ($existing as $row) {
            // Somebody made it, or switched it off.
            if (in_array($row['origin'], Redirect::BY_HAND, true) || !$row['enabled']) {
                return;
            }
            $redirect->id = (int)$row['id'];
        }
        if ($target !== null) {
            $columns = Redirects::columns($redirect);
            Db::update(Table::REDIRECTS, ['target' => $target, 'targetHash' => $columns['targetHash']], [
                'and',
                ['siteId' => $siteId, 'targetHash' => $redirect->sourceHash()],
                ['not', ['origin' => Redirect::BY_HAND]],
                ['not', ['sourceHash' => $columns['targetHash']]],
            ]);
        }
        Plugin::getInstance()->getRedirects()->save($redirect, false);
    }

    /**
     * Deletes what the plugin made for an address that has a page again.
     *
     * @param string[]|null $origins
     */
    private function forget(string $uri, int $siteId, ?array $origins = null): void
    {
        $ids = (new Query())
            ->select(['id'])
            ->from(Table::REDIRECTS)
            ->where(['sourceHash' => Addresses::hash(Addresses::ofUri($uri)), 'siteId' => $siteId, 'matchType' => Redirect::EXACT])
            ->andWhere($origins !== null ? ['origin' => $origins] : ['not', ['origin' => Redirect::BY_HAND]])
            ->column();
        if ($ids !== []) {
            Plugin::getInstance()->getRedirects()->delete(array_map(intval(...), $ids), true);
        }
    }

    /**
     * The nearest public page above an address, except for the home page.
     */
    private static function pageAbove(string $uri, int $siteId): ?string
    {
        $site = Craft::$app->getSites()->getSiteById($siteId);
        while ($site !== null && str_contains($uri, '/')) {
            $uri = dirname($uri);
            if (PublicPages::find($uri, $site) !== null) {
                return Addresses::ofUri($uri);
            }
        }

        return null;
    }

    private static function hasPages(ElementInterface $element): bool
    {
        return $element->id !== null && $element::hasUris() && !ElementHelper::isDraftOrRevision($element);
    }

    /**
     * The addresses an element's public pages have in the database now, by site.
     *
     * @return array<int, string>
     */
    private static function publicUris(ElementInterface $element, ?int $siteId = null): array
    {
        $query = (new Query())
            ->select(['s.siteId', 's.uri'])
            ->from(['s' => CraftTable::ELEMENTS_SITES])
            ->innerJoin(['e' => CraftTable::ELEMENTS], '[[e.id]] = [[s.elementId]]')
            ->where(['s.elementId' => $element->id, 's.enabled' => true, 'e.enabled' => true])
            ->andFilterWhere(['s.siteId' => $siteId])
            ->andWhere(['not', ['s.uri' => null]]);
        if ($element instanceof Entry) {
            $now = Db::prepareDateForDb(new DateTime());
            $query
                ->innerJoin(['n' => CraftTable::ENTRIES], '[[n.id]] = [[e.id]]')
                ->andWhere(['<=', 'n.postDate', $now])
                ->andWhere(['or', ['n.expiryDate' => null], ['>', 'n.expiryDate', $now]]);
        }
        $uris = [];
        foreach ($query->all() as $row) {
            // Entries that were never saved have made-up addresses.
            if ($row['uri'] !== '' && !str_contains((string)$row['uri'], '__temp_')) {
                $uris[(int)$row['siteId']] = (string)$row['uri'];
            }
        }

        return $uris;
    }
}
