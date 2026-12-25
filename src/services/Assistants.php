<?php

namespace wedevstudios\quickseo\services;

use Craft;
use craft\base\Component;
use craft\base\ElementInterface;
use DateTime;
use wedevstudios\quickseo\fields\SeoField;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\helpers\Permissions;
use wedevstudios\quickseo\helpers\State;
use wedevstudios\quickseo\models\SeoValue;
use wedevstudios\quickseo\Plugin;

/**
 * What AI assistants may do. They act for a user through Craft's MCP server and have that user's permissions, and
 * somebody can stop all of them at once.
 */
class Assistants extends Component
{
    public const STATE = 'assistantsPaused';

    /**
     * Whether assistants can't use the plugin's tools or change SEO values for now, and no texts are written by AI.
     * It's in the database, so it works where administrative changes are off.
     */
    public function isPaused(): bool
    {
        return $this->pause() !== null;
    }

    /**
     * Since when it's paused, and who did it.
     *
     * @return array{date: DateTime, userId: ?int}|null
     */
    public function pause(): ?array
    {
        $state = State::get(self::STATE);
        if (!is_array($state) || !isset($state['date'])) {
            return null;
        }

        return ['date' => new DateTime('@' . (int)$state['date']), 'userId' => isset($state['userId']) ? (int)$state['userId'] : null];
    }

    public function setPaused(bool $isPaused): void
    {
        if ($isPaused === $this->isPaused()) {
            return;
        }
        State::set(self::STATE, $isPaused ? ['date' => time(), 'userId' => Craft::$app->getUser()->getId()] : null);
        Plugin::getInstance()->getActivity()->log(Activity::ASSISTANTS, $isPaused ? Activity::DISABLED : Activity::ENABLED, Compat::withLanguage('en', static fn(): string => Craft::t('quick-seo', 'Everything AI does')));
    }

    /**
     * What assistants are told while they're paused.
     */
    public static function pausedMessage(): string
    {
        return Craft::t('quick-seo', 'AI is paused for SEO on this site. Somebody who manages the SEO settings can switch it on again.');
    }

    /**
     * Why an assistant can't save this element as it is now; null when it can.
     *
     * Craft's own tools for entries write the SEO field without going through a form, so what a form refuses is
     * refused here. Values that were there already, or are in the draft that's applied, are somebody else's doing.
     */
    public function problemWith(ElementInterface $element, SeoField $field): ?string
    {
        if ($element->propagating || $element->resaving) {
            return null;
        }
        $value = SeoField::valueOf($element)->all();
        $known = array_filter([
            Activity::stored($element, $field, $element->id),
            $element->getCanonicalId() !== $element->id ? Activity::stored($element, $field, $element->getCanonicalId()) : null,
            $element->duplicateOf !== null && SeoField::of($element->duplicateOf) !== null ? SeoField::valueOf($element->duplicateOf) : null,
        ]) ?: [new SeoValue()];
        $changed = array_filter(array_keys($value), static function(string $key) use ($value, $known): bool {
            foreach ($known as $other) {
                if ($other->all()[$key] === $value[$key]) {
                    return false;
                }
            }

            return true;
        });
        if ($changed === []) {
            return null;
        }
        if ($this->isPaused()) {
            return self::pausedMessage();
        }
        foreach ([Permissions::EDIT_ADVANCED => SeoValue::ADVANCED, Permissions::EDIT_CUSTOM_SCHEMA => SeoValue::CUSTOM_SCHEMA] as $permission => $keys) {
            $refused = array_intersect($changed, $keys);
            if ($refused !== [] && !Permissions::can($permission)) {
                return Craft::t('quick-seo', 'You don’t have permission to change these values of the SEO field: {names}.', ['names' => implode(', ', $refused)]);
            }
        }

        return null;
    }
}
