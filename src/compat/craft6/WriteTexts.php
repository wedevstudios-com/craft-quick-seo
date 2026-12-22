<?php

namespace wedevstudios\quickseo\compat\craft6;

use Craft;
use CraftCms\Cms\Ai\Enums\Capability;
use CraftCms\Cms\Ai\Task;

/**
 * The plugin's entry in Craft 6's AI settings, where admins choose which provider and model does it.
 */
final class WriteTexts extends Task
{
    public const HANDLE = 'quick-seo:page-text';

    public static function handle(): string
    {
        return self::HANDLE;
    }

    public static function label(): string
    {
        return Craft::t('quick-seo', 'Write search titles and descriptions');
    }

    public static function description(): ?string
    {
        return Craft::t('quick-seo', 'Suggests search titles, descriptions and social texts for pages. Somebody reads them before they’re saved. It’s off until it’s switched on in the SEO settings.');
    }

    /**
     * @return Capability[]
     */
    public static function requirements(): array
    {
        return [Capability::StructuredOutput];
    }
}
