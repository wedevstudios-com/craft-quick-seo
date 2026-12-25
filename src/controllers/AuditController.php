<?php

namespace wedevstudios\quickseo\controllers;

use Craft;
use craft\base\Element;
use craft\helpers\Html;
use craft\helpers\UrlHelper;
use craft\models\Site;
use DateTime;
use DateTimeZone;
use wedevstudios\quickseo\audit\Kinds;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\helpers\Csv;
use wedevstudios\quickseo\helpers\ElementRows;
use wedevstudios\quickseo\helpers\Permissions;
use wedevstudios\quickseo\helpers\PublicHosts;
use wedevstudios\quickseo\helpers\Urls;
use wedevstudios\quickseo\Plugin;
use wedevstudios\quickseo\services\AuditIssues;
use wedevstudios\quickseo\services\Audits;
use wedevstudios\quickseo\services\Links;
use wedevstudios\quickseo\services\PageSpeed;
use yii\base\Action;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * What the last audit found, how the site's links are, and how fast its pages are.
 */
class AuditController extends BaseCpController
{
    /** How many findings of a kind are listed at first, and with each “Show more”. */
    private const ROWS = 10;
    private const MOST = 500;
    private const LINKS = 50;
    private const EXPORT = 20000;

    /**
     * @param Action<static> $action
     */
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        $this->requirePermission(Permissions::VIEW_OVERVIEW);

        return true;
    }

    public function actionIndex(): Response
    {
        $site = $this->requestedSite();
        // The first kind is open from the start.
        $counts = $this->findings()['counts'];

        return $this->tab('findings', $site, 'quick-seo/_audit/index', $this->findings(array_slice(array_keys($counts), 0, 1)), $this->buttons($site, $counts !== []));
    }

    /**
     * The findings again, after something changed or a kind was opened.
     */
    public function actionFindings(): Response
    {
        $this->requireAcceptsJson();
        $open = $this->request->getParam('open');

        return $this->asJson(['html' => Compat::view()->renderTemplate('quick-seo/_audit/_findings', $this->findings(is_array($open) ? array_map(strval(...), $open) : []))]);
    }

    public function actionRun(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();
        $this->requirePermission(Permissions::RUN_AUDITS);
        $site = $this->requestedSite();
        if (Plugin::getInstance()->getAudits()->start($site) === null) {
            return $this->asFailure(Craft::t('quick-seo', 'An audit is already running.'));
        }

        return $this->asSuccess(Craft::t('quick-seo', 'The audit has started.'));
    }

    public function actionStop(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();
        $this->requirePermission(Permissions::RUN_AUDITS);
        Plugin::getInstance()->getAudits()->stop((int)$this->requestedSite()->id);

        return $this->asSuccess(Craft::t('quick-seo', 'The audit was stopped.'));
    }

    /**
     * How far an audit is, asked every few seconds while it runs.
     */
    public function actionProgress(): Response
    {
        $this->requireAcceptsJson();
        $site = $this->requestedSite();
        $audit = Plugin::getInstance()->getAudits()->running((int)$site->id);

        return $this->asJson([
            'isRunning' => $audit !== null,
            'done' => $audit['done'] ?? 0,
            'total' => $audit['total'] ?? 0,
            'text' => $audit !== null ? self::progress($audit) : '',
            'isMeasuring' => Plugin::getInstance()->getPageSpeed()->isRunning((int)$site->id),
        ]);
    }

    public function actionIgnore(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();
        $this->requirePermission(Permissions::RUN_AUDITS);
        $issues = Plugin::getInstance()->getAuditIssues();
        $issue = $issues->get((int)$this->request->getRequiredBodyParam('id'));
        if ($issue === null) {
            throw new NotFoundHttpException(Craft::t('quick-seo', 'It’s already gone.'));
        }
        $sources = $this->sources();
        $isMine = $issue['siteId'] === (int)$this->requestedSite()->id && ($sources === null || $issue['source'] === null || in_array($issue['source'], $sources, true));
        if (!$isMine) {
            throw new ForbiddenHttpException(Craft::t('quick-seo', 'User is not authorized to perform this action.'));
        }
        $isIgnored = (bool)$this->request->getBodyParam('ignored', true);
        $issues->ignore($issue['siteId'], [$issue['id']], $isIgnored);

        return $this->asSuccess($isIgnored ? Craft::t('quick-seo', 'Ignored. It no longer counts.') : Craft::t('quick-seo', 'It counts again.'));
    }

    /**
     * All findings as a CSV file.
     */
    public function actionExport(): Response
    {
        $site = $this->requestedSite();
        $issues = Plugin::getInstance()->getAuditIssues();
        $sources = $this->sources();
        $rows = [[
            Craft::t('quick-seo', 'Importance'),
            Craft::t('quick-seo', 'Finding'),
            Craft::t('quick-seo', 'Page'),
            Craft::t('quick-seo', 'Address'),
            Craft::t('quick-seo', 'Link'),
            Craft::t('quick-seo', 'Details'),
            Craft::t('quick-seo', 'Ignored'),
        ]];
        foreach ([false, true] as $isIgnored) {
            foreach (array_keys($issues->counts((int)$site->id, $sources, null, $isIgnored)) as $kind) {
                foreach ($issues->rows((int)$site->id, $kind, $sources, null, $isIgnored, max(0, self::EXPORT - count($rows))) as $row) {
                    $rows[] = [
                        Kinds::level($kind) === Kinds::BAD ? Craft::t('quick-seo', 'Important') : Craft::t('quick-seo', 'Worth fixing'),
                        Kinds::describe($kind)['title'],
                        $row['title'],
                        $row['url'] ?? ($row['data']['from'] ?? $row['data']['source'] ?? ''),
                        in_array($kind, ['broken-link', 'detour', 'broken-redirect'], true) ? (string)($row['data']['url'] ?? '') : '',
                        AuditIssues::detail($row),
                        $isIgnored ? Craft::t('quick-seo', 'Yes') : '',
                    ];
                }
            }
        }

        return $this->response->sendContentAsFile(Csv::encode($rows), "seo-audit-$site->handle-" . date('Y-m-d') . '.csv', ['mimeType' => 'text/csv']);
    }

    public function actionLinks(): Response
    {
        $plugin = Plugin::getInstance();
        $site = $this->requestedSite();
        $state = $this->request->getParam('state');
        $state = in_array($state, [Links::BROKEN, Links::UNSURE, Links::MOVED], true) ? $state : null;
        $page = max(1, (int)$this->request->getParam('page', 1));
        $counts = $plugin->getLinkChecks()->counts((int)$site->id);
        $rows = $plugin->getLinkChecks()->list((int)$site->id, $state, self::LINKS, ($page - 1) * self::LINKS);
        $from = $plugin->getLinks()->pagesWith(array_column($rows, 'id'), (int)$site->id, $this->sources());
        $names = ElementRows::describe(array_merge(...array_values($from)), (int)$site->id);

        return $this->tab('links', $site, 'quick-seo/_audit/links', [
            'counts' => $counts,
            'state' => $state,
            'rows' => array_map(static fn(array $row): array => $row + [
                'on' => array_map(static fn(array $place): array => $names[(int)$place['elementId']], array_filter($from[$row['id']] ?? [], static fn(array $place): bool => isset($names[(int)$place['elementId']]))),
                'answer' => self::linkAnswer($row),
            ], $rows),
            'page' => $page,
            'perPage' => self::LINKS,
            'total' => $state !== null ? $counts[$state] : $counts['total'],
            'hasAudit' => $plugin->getAudits()->last((int)$site->id) !== null,
            'canSetUp' => Permissions::can(Permissions::MANAGE_SETTINGS),
            'isOn' => $plugin->getSettings()->checkLinks,
            'few' => $this->fewest($site),
        ]);
    }

    public function actionPageSpeed(): Response
    {
        $site = $this->requestedSite();
        $speed = Plugin::getInstance()->getPageSpeed();
        $state = $speed->of((int)$site->id);
        $names = ElementRows::describe($state['pages'] ?? [], (int)$site->id);
        $isSetUp = $speed->isSetUp();
        $isMeasuring = $speed->isRunning((int)$site->id);
        $button = $isSetUp && Permissions::can(Permissions::RUN_AUDITS)
            ? Html::button(Craft::t('quick-seo', 'Measure now'), ['type' => 'button', 'class' => 'btn submit', 'aria' => ['disabled' => $isMeasuring ? 'true' : null], 'data' => ['audit-act' => 'quick-seo/audit/measure', 'site' => $site->handle]])
            : '';

        return $this->tab('pagespeed', $site, 'quick-seo/_audit/pagespeed', [
            'isSetUp' => $isSetUp,
            'isMeasuring' => $isMeasuring,
            'isPublic' => (PublicHosts::resolve(Urls::page(Element::HOMEPAGE_URI, (int)$site->id)) ?? []) !== [],
            'date' => isset($state['date']) ? (new DateTime())->setTimestamp((int)$state['date']) : null,
            'pages' => array_map(static fn(array $page): array => ($names[$page['elementId']] ?? ['title' => $page['url'], 'editUrl' => null]) + $page + ['view' => self::speed($page)], $state['pages'] ?? []),
            'canSetUp' => Permissions::can(Permissions::MANAGE_CONNECTIONS),
        ], $button);
    }

    public function actionMeasure(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();
        $this->requirePermission(Permissions::RUN_AUDITS);
        if (!Plugin::getInstance()->getPageSpeed()->start($this->requestedSite())) {
            return $this->asFailure(Craft::t('quick-seo', 'Google is already measuring, or there’s nothing to measure yet.'));
        }

        return $this->asSuccess(Craft::t('quick-seo', 'Google is measuring your pages. That takes some minutes.'));
    }

    /**
     * @param string[] $open The kinds whose rows are shown
     * @return array<string, mixed>
     */
    private function findings(array $open = []): array
    {
        $plugin = Plugin::getInstance();
        $site = $this->requestedSite();
        $siteId = (int)$site->id;
        $sources = $this->sources();
        $source = $this->request->getParam('source');
        $source = is_string($source) && $source !== '' && ($sources === null || in_array($source, $sources, true)) ? $source : null;
        $isIgnored = (bool)$this->request->getParam('ignored');
        $issues = $plugin->getAuditIssues();
        $audits = $plugin->getAudits();
        $counts = $issues->counts($siteId, $sources, $source, $isIgnored);
        $limits = $this->request->getParam('limits');
        $rows = [];
        foreach (array_intersect($open, array_keys($counts)) as $kind) {
            $limit = is_array($limits) ? min(self::MOST, max(self::ROWS, (int)($limits[$kind] ?? 0))) : self::ROWS;
            $rows[$kind] = array_map(static fn(array $row): array => $row + ['detail' => AuditIssues::detail($row)], $issues->rows($siteId, $kind, $sources, $source, $isIgnored, $limit));
        }
        $last = $audits->last($siteId);
        $running = $audits->running($siteId);
        $scores = $audits->scores($siteId, 2);

        return [
            'site' => $site,
            'counts' => $counts,
            'levels' => array_filter([Kinds::BAD => array_intersect(Kinds::all(Kinds::BAD), array_keys($counts)), Kinds::WARN => array_intersect(Kinds::all(Kinds::WARN), array_keys($counts))]),
            'words' => array_map(static fn(string $kind): array => Kinds::describe($kind) + ['count' => Kinds::count($kind, $counts[$kind]['number'], $counts[$kind]['pages'])], array_combine(array_keys($counts), array_keys($counts))),
            'rows' => $rows,
            'most' => self::MOST,
            'places' => $plugin->getPageIndex()->places($sources),
            'source' => $source,
            'isIgnored' => $isIgnored,
            'ignored' => $isIgnored ? null : array_sum(array_column($issues->counts($siteId, $sources, $source, true), 'rows')),
            'last' => $last,
            'date' => $last !== null ? self::date((string)$last['finished']) : null,
            'before' => count($scores) === 2 ? $scores[0] + ['day' => self::date($scores[0]['date'])] : null,
            'running' => $running !== null ? $running + ['text' => self::progress($running)] : null,
            'problem' => $running === null ? self::explain($audits->problem($siteId)) : null,
            'next' => $audits->next($last !== null ? (int)self::date((string)$last['date'])->getTimestamp() : null),
            'canRun' => Permissions::can(Permissions::RUN_AUDITS),
            'canSetUp' => Permissions::can(Permissions::MANAGE_SETTINGS),
            'canRedirect' => Permissions::can(Permissions::MANAGE_REDIRECTS),
        ];
    }

    /**
     * @param array<string, mixed> $variables
     */
    private function tab(string $tab, Site $site, string $template, array $variables, string $buttons = ''): Response
    {
        $running = Plugin::getInstance()->getAudits()->running((int)$site->id);
        $screen = $this->asCpScreen()
            ->title(Craft::t('quick-seo', 'Audit'))
            ->selectedSubnavItem('audit')
            ->crumbs([['label' => Craft::t('quick-seo', 'SEO'), 'url' => 'quick-seo']])
            ->contentTemplate($template, $variables + [
                'tab' => $tab,
                'site' => $site,
                'sites' => $this->editableSites(),
                'running' => $running !== null ? $running + ['text' => self::progress($running)] : null,
                'config' => ['site' => $site->handle, 'hasAudit' => ($variables['last'] ?? null) !== null, 'isRunning' => $running !== null, 'isMeasuring' => $tab === 'pagespeed' && ($variables['isMeasuring'] ?? false)],
            ]);

        return $buttons !== '' ? $screen->additionalButtonsHtml($buttons) : $screen;
    }

    private function buttons(Site $site, bool $hasFindings): string
    {
        // The script shows the one that fits.
        $html = $hasFindings ? Html::a(Craft::t('quick-seo', 'Export'), UrlHelper::actionUrl('quick-seo/audit/export', ['site' => $site->handle]), ['class' => 'btn', 'download' => true]) : '';
        if (Permissions::can(Permissions::RUN_AUDITS)) {
            $isRunning = Plugin::getInstance()->getAudits()->running((int)$site->id) !== null;
            $button = static fn(string $label, string $class, string $action, bool $isShown): string => Html::button($label, ['type' => 'button', 'class' => $class, 'hidden' => !$isShown, 'data' => ['audit-act' => "quick-seo/audit/$action", 'site' => $site->handle]]);
            $html .= $button(Craft::t('quick-seo', 'Stop'), 'btn', 'stop', $isRunning) . $button(Craft::t('quick-seo', 'Check now'), 'btn submit', 'run', !$isRunning);
        }

        return $html;
    }

    /**
     * The pages with the fewest links to them.
     *
     * @return array<int, array<string, mixed>>|null
     */
    private function fewest(Site $site): ?array
    {
        $rows = Plugin::getInstance()->getLinks()->fewest((int)$site->id, $this->sources());
        if ($rows === null) {
            return null;
        }
        $names = ElementRows::describe($rows, (int)$site->id);

        return array_map(static fn(array $row): array => ($names[(int)$row['elementId']] ?? ['title' => (string)$row['title'], 'editUrl' => null]) + ['to' => (int)$row['to'], 'url' => Urls::page((string)$row['uri'], (int)$site->id)], $rows);
    }

    /**
     * What the user may see.
     *
     * @return string[]|null
     */
    private function sources(): ?array
    {
        $user = Craft::$app->getUser()->getIdentity();

        return $user !== null ? Plugin::getInstance()->getPageIndex()->sourcesFor($user) : [];
    }

    /**
     * @param array<string, mixed> $audit
     */
    private static function progress(array $audit): string
    {
        return $audit['done'] < $audit['total'] && $audit['phase'] === 'pages'
            ? Craft::t('quick-seo', 'Checking pages: {done, number} of {total, number}', ['done' => $audit['done'], 'total' => $audit['total']])
            : Craft::t('quick-seo', 'Checking links');
    }

    private static function explain(?string $problem): ?string
    {
        return match ($problem) {
            Audits::UNREACHABLE => Craft::t('quick-seo', 'The last audit stopped: the server can’t open the site’s own pages. A firewall, a password for the whole site or a missing DNS entry on the server can cause this.'),
            Audits::STALLED => Craft::t('quick-seo', 'The last audit stopped halfway. Check that Craft’s queue is running.'),
            default => null,
        };
    }

    /**
     * What came back from a link to another website, as a state in words.
     *
     * @param array<string, mixed> $row
     * @return array{kind: string, label: string, detail: string}
     */
    private static function linkAnswer(array $row): array
    {
        $words = $row['status'] !== null || $row['problem'] !== null ? AuditIssues::answer($row['status'], $row['problem']) : '';

        return match ($row['state']) {
            Links::BROKEN => ['kind' => 'bad', 'label' => Craft::t('quick-seo', 'Broken'), 'detail' => $words],
            Links::UNSURE => ['kind' => 'info', 'label' => Craft::t('quick-seo', 'Couldn’t check'), 'detail' => $words],
            Links::MOVED => ['kind' => 'warn', 'label' => Craft::t('quick-seo', 'Moved'), 'detail' => Craft::t('quick-seo', 'Now at {url}', ['url' => (string)$row['target']])],
            Links::FINE => ['kind' => 'good', 'label' => Craft::t('quick-seo', 'Works'), 'detail' => ''],
            default => ['kind' => 'open', 'label' => Craft::t('quick-seo', 'Not checked yet'), 'detail' => ''],
        };
    }

    /**
     * A page's result in words.
     *
     * @param array<string, mixed> $page
     * @return array<string, mixed>
     */
    private static function speed(array $page): array
    {
        $now = $page['now'] ?? $page['last'] ?? null;
        if ($now === null) {
            return ['isWaiting' => true];
        }
        if (isset($now['problem'])) {
            return ['problem' => PageSpeed::explain((string)$now['problem'])];
        }
        $format = Craft::$app->getFormatter();
        $seconds = static fn(?float $ms): ?string => $ms !== null ? Craft::t('quick-seo', '{number} s', ['number' => $format->asDecimal($ms / 1000, 1)]) : null;
        $milliseconds = static fn(?float $ms): ?string => $ms !== null ? Craft::t('quick-seo', '{number} ms', ['number' => $format->asInteger((int)round($ms))]) : null;
        $field = $now['field'];
        $metrics = [];
        foreach ([
            'lcp' => [Craft::t('quick-seo', 'Main content shows'), $seconds],
            'inp' => [Craft::t('quick-seo', 'Reacts to a tap'), $milliseconds],
            'cls' => [Craft::t('quick-seo', 'Content jumps'), static fn(?float $value): ?string => $value !== null ? $format->asDecimal($value, 2) : null],
        ] as $name => [$label, $write]) {
            if (isset($field[$name])) {
                $metrics[] = ['label' => $label, 'value' => $write((float)$field[$name]), 'kind' => PageSpeed::rate($name, (float)$field[$name])];
            }
        }

        return [
            'score' => $now['score'],
            'kind' => PageSpeed::rateScore($now['score']),
            'change' => isset($page['now'], $page['last']['score']) ? $now['score'] - $page['last']['score'] : null,
            'metrics' => $metrics,
            'isSite' => $field['isSite'] ?? false,
            'lab' => array_filter([
                Craft::t('quick-seo', 'Main content shows') => $seconds($now['lab']['lcp'] ?? null),
                Craft::t('quick-seo', 'Blocked while loading') => $milliseconds($now['lab']['tbt'] ?? null),
                Craft::t('quick-seo', 'Content jumps') => isset($now['lab']['cls']) ? $format->asDecimal((float)$now['lab']['cls'], 2) : null,
            ], static fn(?string $value): bool => $value !== null),
            'tips' => $now['tips'],
        ];
    }

    private static function date(string $date): DateTime
    {
        return new DateTime($date, new DateTimeZone('UTC'));
    }
}
