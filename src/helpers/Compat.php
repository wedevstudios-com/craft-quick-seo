<?php

namespace wedevstudios\quickseo\helpers;

use BackedEnum;
use Closure;
use Craft;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\db\mysql\QueryBuilder as MysqlQueryBuilder;
use craft\db\pgsql\QueryBuilder as PgsqlQueryBuilder;
use craft\elements\db\ElementQueryInterface;
use craft\elements\User;
use craft\events\ExceptionEvent;
use craft\helpers\ArrayHelper;
use craft\helpers\MoneyHelper;
use craft\models\Section;
use craft\web\ErrorHandler;
use craft\web\View;
use DateTime;
use GuzzleHttp\Client;
use GuzzleHttp\Utils as GuzzleUtils;
use RuntimeException;
use Twig\Error\RuntimeError as TwigRuntimeError;
use wedevstudios\quickseo\compat\craft5\Cache as Craft5Cache;
use wedevstudios\quickseo\compat\craft5\EditorSidebar as Craft5EditorSidebar;
use wedevstudios\quickseo\compat\craft5\Mcp as Craft5Mcp;
use wedevstudios\quickseo\compat\craft5\Migrations as Craft5Migrations;
use wedevstudios\quickseo\compat\craft5\MissingPages as Craft5MissingPages;
use wedevstudios\quickseo\compat\craft5\QueueJob as Craft5QueueJob;
use wedevstudios\quickseo\compat\craft5\TemplateRoots as Craft5TemplateRoots;
use wedevstudios\quickseo\compat\craft6\Assistant;
use wedevstudios\quickseo\compat\craft6\Authorization;
use wedevstudios\quickseo\compat\craft6\Cache;
use wedevstudios\quickseo\compat\craft6\EditorSidebar;
use wedevstudios\quickseo\compat\craft6\Encryption;
use wedevstudios\quickseo\compat\craft6\Environment;
use wedevstudios\quickseo\compat\craft6\Headers;
use wedevstudios\quickseo\compat\craft6\Locale;
use wedevstudios\quickseo\compat\craft6\Mcp;
use wedevstudios\quickseo\compat\craft6\Migrations;
use wedevstudios\quickseo\compat\craft6\MissingPages;
use wedevstudios\quickseo\compat\craft6\QueueJob;
use wedevstudios\quickseo\compat\craft6\Scheduling;
use wedevstudios\quickseo\compat\craft6\TaskGenerator;
use wedevstudios\quickseo\compat\craft6\TemplateRoots;
use wedevstudios\quickseo\compat\craft6\Transforms;
use wedevstudios\quickseo\elements\Asset;
use wedevstudios\quickseo\fields\FieldInterface;
use wedevstudios\quickseo\Plugin;
use yii\db\Expression;
use yii\web\HttpException;

/**
 * The few things that differ between Craft 5 and Craft 6 (through its Yii 2 adapter).
 *
 * Everything version-specific is decided here or in a class it chooses, so the rest of the plugin is
 * written once.
 */
final class Compat
{
    /**
     * What answers the plugin's HTTP requests instead of the network: a Guzzle handler. Only for tests.
     *
     * @var callable|null
     */
    public static $httpHandler = null;

    private static ?bool $craft6 = null;

    public static function isCraft6(): bool
    {
        return self::$craft6 ??= class_exists(\CraftCms\Cms\Cms::class);
    }

    /**
     * The file that can override the plugin's settings, as people find it in their project.
     */
    public static function configFile(): string
    {
        return (self::isCraft6() ? 'config/craft/' : 'config/') . Plugin::HANDLE . '.php';
    }

    /**
     * Whether the site runs in dev mode: Craft 5's devMode setting, or Laravel's APP_DEBUG on Craft 6.
     */
    public static function isDevMode(): bool
    {
        return self::isCraft6()
            ? Environment::isDebug()
            : Craft::$app->getConfig()->getGeneral()->devMode;
    }

    /**
     * The name of the environment the site runs in, such as `production`: CRAFT_ENVIRONMENT on Craft 5,
     * APP_ENV on Craft 6.
     */
    public static function environment(): string
    {
        return self::isCraft6() ? Environment::name() : (string)(Craft::$app->env ?? '');
    }

    /**
     * Returns cached data, or makes it and caches it until something it was made from changes. See
     * {@see \wedevstudios\quickseo\services\Caches}.
     *
     * @param callable(): mixed $make
     * @param string[] $tags
     */
    public static function remember(string $key, callable $make, array $tags): mixed
    {
        return self::isCraft6() ? Cache::remember($key, $make, $tags) : Craft5Cache::remember($key, $make, $tags);
    }

    /**
     * Returns cached data, or makes and caches it, for data made from too many elements to depend on each one.
     *
     * @param callable(): array{0: mixed, 1: int} $make The data, and for how many seconds it's good
     * @param string[] $tags
     */
    public static function keep(string $key, callable $make, array $tags): mixed
    {
        return self::isCraft6() ? Cache::keep($key, $make, $tags) : Craft5Cache::keep($key, $make, $tags);
    }

    /**
     * Makes what's being cached, here or in a template, depend on tags, and expire at a time.
     *
     * @param string[] $tags
     */
    public static function dependOn(array $tags, ?DateTime $expires = null): void
    {
        if (self::isCraft6()) {
            Cache::depend($tags, $expires);
        } else {
            Craft5Cache::depend($tags, $expires);
        }
    }

    /**
     * @param string[] $tags
     */
    public static function invalidateTags(array $tags): void
    {
        if (self::isCraft6()) {
            Cache::invalidate($tags);
        } else {
            Craft5Cache::invalidate($tags);
        }
    }

    /**
     * Whether a field is one of Craft's own, by its name on Craft 5, such as `Assets`. Craft 6 moved them, and
     * its fields are only the old classes when a plugin made them.
     */
    public static function isField(FieldInterface $field, string $name): bool
    {
        return is_a($field, "craft\\fields\\$name") || is_a($field, "CraftCms\\Cms\\Field\\$name");
    }

    /**
     * The URL of an image transform, which is generated right away: social networks ask for the image once.
     *
     * @param array<string, mixed> $transform
     */
    public static function transformUrl(Asset $asset, array $transform): ?string
    {
        return self::isCraft6() ? Transforms::url($asset, $transform) : $asset->getUrl($transform, true);
    }

    /**
     * The amount of a money field's value, as a decimal number.
     */
    public static function decimalAmount(object $money): ?string
    {
        $amount = MoneyHelper::toDecimal($money);

        return $amount !== false ? $amount : null;
    }

    /**
     * Sets a header on the response to this request.
     */
    public static function setHeader(string $name, string $value): void
    {
        if (self::isCraft6()) {
            Headers::set($name, $value);
        } else {
            Craft::$app->getResponse()->getHeaders()->set($name, $value);
        }
    }

    /**
     * Adds a header to the response, beside others of that name.
     */
    public static function addHeader(string $name, string $value): void
    {
        if (self::isCraft6()) {
            Headers::add($name, $value);
        } else {
            Craft::$app->getResponse()->getHeaders()->add($name, $value);
        }
    }

    /**
     * Answers with a text that isn't HTML instead of the page a template made.
     */
    public static function answerAs(string $type, string $body): string
    {
        self::setHeader('Content-Type', "$type; charset=utf-8");
        self::setHeader('X-Content-Type-Options', 'nosniff');
        if (self::isCraft6()) {
            Headers::onlyBody($body);
        }

        return $body;
    }

    /**
     * SQL for one value in a JSON column, as text.
     *
     * @param string[] $path
     */
    public static function jsonValue(string $column, array $path): Expression
    {
        $builder = Craft::$app->getDb()->getQueryBuilder();
        if (!$builder instanceof MysqlQueryBuilder && !$builder instanceof PgsqlQueryBuilder) {
            throw new RuntimeException('Unknown database.');
        }

        return new Expression($builder->jsonExtract($column, $path));
    }

    /**
     * Adds HTML to the end of an element type's editor sidebar.
     *
     * @param class-string<Element> $elementType
     * @param Closure(Element): string $html
     */
    public static function appendEditorSidebar(string $elementType, Closure $html): void
    {
        if (self::isCraft6()) {
            EditorSidebar::append($elementType, $html);
        } else {
            Craft5EditorSidebar::append($elementType, $html);
        }
    }

    /**
     * A Guzzle client set up as Craft's own (config/guzzle.php and the HTTP proxy). Craft 5's
     * `Craft::createGuzzleClient()` calls a function Guzzle has deprecated, so it's built here.
     *
     * @param array<string, mixed> $config
     */
    public static function httpClient(array $config = []): Client
    {
        if (self::$httpHandler !== null) {
            $config['handler'] = self::$httpHandler;
        }
        if (self::isCraft6()) {
            return Craft::createGuzzleClient($config);
        }
        $configService = Craft::$app->getConfig();
        $merged = ArrayHelper::merge(
            ['headers' => ['User-Agent' => 'Craft/' . Craft::$app->getVersion() . ' ' . GuzzleUtils::defaultUserAgent()]],
            $configService->getConfigFromFile('guzzle'),
            $config,
        );
        if ($configService->getGeneral()->httpProxy) {
            $merged['proxy'] = $configService->getGeneral()->httpProxy;
        }

        return new Client($merged);
    }

    /**
     * Craft's template view. Craft 6 declares the getter with Yii's base type; the object is Craft's.
     */
    public static function view(): View
    {
        $view = Craft::$app->getView();
        if (!$view instanceof View) {
            throw new RuntimeException('Craft’s view component is not a craft\\web\\View.');
        }

        return $view;
    }

    /**
     * Whether a section is for one entry. Craft 6 has an enum for what Craft 5 has as text.
     */
    public static function isSingle(Section $section): bool
    {
        return self::plain($section->type) === Section::TYPE_SINGLE;
    }

    private static function plain(mixed $value): mixed
    {
        return $value instanceof BackedEnum ? $value->value : $value;
    }

    /**
     * Sorts an element query by the date of the last change. Craft 5 takes an array, which Craft 6 deprecates.
     */
    public static function lastChangedFirst(ElementQueryInterface $query): ElementQueryInterface
    {
        if (method_exists($query, 'latest')) {
            return $query->latest('elements.dateUpdated');
        }

        return $query->orderBy(['elements.dateUpdated' => SORT_DESC]);
    }

    public static function isPgsql(): bool
    {
        return Craft::$app->getDb()->getDriverName() === 'pgsql';
    }

    /**
     * Runs a task (see `jobs\Tasks`) in the background: Craft's queue on Craft 5, Laravel's on Craft 6.
     *
     * @param array<string, scalar|null> $args IDs and other plain values only
     * @param int $delay Seconds to wait first
     */
    public static function queue(string $task, array $args, string $description, int $delay = 0): void
    {
        if (self::isCraft6()) {
            QueueJob::push($task, $args, $description, $delay);

            return;
        }

        $job = new Craft5QueueJob(['task' => $task, 'args' => $args, 'description' => $description]);
        $delay > 0 ? Craft::$app->getQueue()->delay($delay)->push($job) : Craft::$app->getQueue()->push($job);
    }

    /**
     * Registers a task with Craft 6's scheduler, every five minutes. Craft 5 has no scheduler of its own:
     * there the console command runs from cron.
     *
     * @param callable(): mixed $task
     */
    public static function scheduleEveryFiveMinutes(string $name, callable $task): void
    {
        if (self::isCraft6()) {
            Scheduling::everyFiveMinutes($name, $task);
        }
    }

    /**
     * Asks a callback what visitors get instead of a page that doesn't exist.
     *
     * @param callable(): (array{status: int, url: ?string}|null) $answer Null leaves it to Craft
     */
    public static function onMissingPage(callable $answer): void
    {
        ClassEvents::on(ErrorHandler::class, ErrorHandler::EVENT_BEFORE_HANDLE_EXCEPTION, static function(ExceptionEvent $event) use ($answer): void {
            $exception = $event->exception instanceof TwigRuntimeError ? $event->exception->getPrevious() : $event->exception;
            if (!$exception instanceof HttpException || $exception->statusCode !== 404 || (self::isCraft6() && MissingPages::isRendering())) {
                return;
            }
            $found = $answer();
            if ($found === null) {
                return;
            }
            // Browsers keep permanent redirects forever, and then wouldn't notice that a rule changed.
            Craft::$app->getResponse()->getHeaders()->set('Cache-Control', 'no-cache');
            if (self::isCraft6()) {
                MissingPages::answer($found['status'], $found['url']);
            } else {
                Craft5MissingPages::answer($exception, $found['status'], $found['url']);
            }
        });
    }

    /**
     * Treats a page of the site as missing when a callback says so, before Craft looks for it.
     *
     * @param callable(): bool $isMissing
     */
    public static function beforePages(callable $isMissing): void
    {
        self::isCraft6() ? MissingPages::before($isMissing) : Craft5MissingPages::before($isMissing);
    }

    /**
     * The key that's this site's own: Craft 5's security key, Craft 6's application key. Only for making others
     * from it that don't give it away.
     */
    public static function siteSecret(): string
    {
        return self::isCraft6() ? Encryption::key() : (string)Craft::$app->getConfig()->getGeneral()->securityKey;
    }

    /**
     * Encrypts a secret with the site's key (Craft 5's security key, Craft 6's application key), as text
     * that fits in a database column.
     */
    public static function encrypt(string $value): string
    {
        if (self::isCraft6()) {
            return Encryption::encrypt($value);
        }

        return base64_encode(Craft::$app->getSecurity()->encryptByKey($value, null));
    }

    /**
     * Decrypts what {@see encrypt()} made; null when it can't, such as after the key changed.
     */
    public static function decrypt(string $value): ?string
    {
        if (self::isCraft6()) {
            return Encryption::decrypt($value);
        }
        $raw = base64_decode($value, true);
        $decrypted = $raw !== false ? Craft::$app->getSecurity()->decryptByKey($raw, null) : false;

        return is_string($decrypted) ? $decrypted : null;
    }

    /**
     * Adds a class of MCP tools to Craft's MCP server.
     *
     * @param class-string $class
     */
    public static function registerMcpCapability(string $class): void
    {
        if (self::isCraft6()) {
            Mcp::register($class);
        } else {
            Craft5Mcp::register($class);
        }
    }

    /**
     * The address of Craft's MCP server, where AI assistants connect; null while it's off.
     */
    public static function mcpUrl(): ?string
    {
        return self::isCraft6() ? Assistant::serverUrl() : Craft5Mcp::url();
    }

    /**
     * Lets admins choose in Craft 6's own AI settings who writes the plugin's texts. Craft 5 has none.
     */
    public static function registerAiTask(): void
    {
        if (self::isCraft6()) {
            TaskGenerator::register();
        }
    }

    /**
     * Where the AI assistant that does this comes from; null when it's none.
     *
     * @return string|null `MCP`, or `AI assistant` for the one in Craft 6's control panel
     */
    public static function assistant(): ?string
    {
        if (self::isCraft6()) {
            return Assistant::origin();
        }

        return Craft5Mcp::isActing() ? 'MCP' : null;
    }

    /**
     * Makes a folder of templates available under a name, in site and control panel templates alike.
     */
    public static function registerTemplateRoot(string $name, string $path): void
    {
        if (self::isCraft6()) {
            TemplateRoots::register($name, $path);
        } else {
            Craft5TemplateRoots::register($name, $path);
        }
    }

    /**
     * Runs a callback with Craft translating and formatting in the given language (such as a site's), then
     * restores the language of the request.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public static function withLanguage(?string $language, callable $callback): mixed
    {
        if ($language === null || $language === '') {
            return $callback();
        }

        if (self::isCraft6()) {
            $previous = Locale::get();
            Locale::set($language);
            try {
                return $callback();
            } finally {
                Locale::set($previous);
            }
        }

        $previous = Craft::$app->language;
        Craft::$app->language = $language;
        try {
            return $callback();
        } finally {
            Craft::$app->language = $previous;
        }
    }

    /**
     * The language Craft currently translates into.
     */
    public static function language(): string
    {
        return self::isCraft6() ? Locale::get() : Craft::$app->language;
    }

    /**
     * The names of the plugin's migrations that have run, as Craft records them.
     *
     * @return string[]
     */
    public static function appliedMigrations(object $migrator): array
    {
        return self::isCraft6() ? Migrations::applied($migrator) : Craft5Migrations::applied($migrator);
    }

    /**
     * Runs the plugin's migrations that aren't among `$had`, leaving the others recorded as run.
     *
     * @param string[] $had
     */
    public static function runMigrationsExcept(object $migrator, array $had): void
    {
        if (self::isCraft6()) {
            Migrations::runExcept($migrator, $had);
        } else {
            Craft5Migrations::runExcept($migrator, $had);
        }
    }

    /**
     * Whether a user (the signed-in user by default) may view an element, after authorization events.
     */
    public static function canView(ElementInterface $element, ?User $user = null): bool
    {
        return self::authorize('view', $element, $user);
    }

    /**
     * Whether a user (the signed-in user by default) may save an element, after authorization events.
     */
    public static function canSave(ElementInterface $element, ?User $user = null): bool
    {
        return self::authorize('save', $element, $user);
    }

    /**
     * Says what's wrong with an element, for whoever tried to save it.
     */
    public static function addError(ElementInterface $element, string $attribute, string $message): void
    {
        if (method_exists($element, 'errors')) {
            $element->errors()->add($attribute, $message);
        } elseif (method_exists($element, 'addError')) {
            $element->addError($attribute, $message);
        }
    }

    /**
     * Validation errors of a model or element, as `attribute => messages`. Craft 6 elements keep them in a
     * Laravel message bag; everything else uses Yii's getErrors().
     *
     * @return array<string, string[]>
     */
    public static function errors(object $model): array
    {
        if (method_exists($model, 'errors')) {
            return $model->errors()->getMessages();
        }
        if (method_exists($model, 'getErrors')) {
            return $model->getErrors();
        }

        return [];
    }

    private static function authorize(string $ability, ElementInterface $element, ?User $user): bool
    {
        $user ??= Craft::$app->getUser()->getIdentity();
        if ($user === null) {
            return false;
        }
        if (self::isCraft6()) {
            return Authorization::check($ability, $element, $user);
        }
        $elements = Craft::$app->getElements();

        return $ability === 'view' ? $elements->canView($element, $user) : $elements->canSave($element, $user);
    }
}
