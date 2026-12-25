<?php

namespace wedevstudios\quickseo\services;

use Craft;
use craft\base\Component;
use craft\base\ElementInterface;
use craft\elements\User;
use wedevstudios\quickseo\fields\SeoField;
use wedevstudios\quickseo\helpers\Compat;
use wedevstudios\quickseo\Plugin;

/**
 * Changes the SEO of existing pages from outside their own edit screen: the Content table, AI suggestions
 * someone accepted, and AI assistants.
 */
class PageEditor extends Component
{
    /**
     * Whether a user may change the SEO of a page here.
     */
    public function canEdit(ElementInterface $element, User $user): bool
    {
        return SeoField::of($element) !== null && Compat::canSave($element, $user);
    }

    /**
     * Saves values of the SEO field. Values the user has no permission for stay as they are, like in the field.
     *
     * @param array<string, mixed> $input
     * @param User|null $user Whose permissions count; null for the system, which may change everything
     * @param bool $isDryRun Whether to only check the values, and save nothing
     * @return string|null What went wrong, if anything
     */
    public function save(ElementInterface $element, array $input, ?User $user, bool $isDryRun = false): ?string
    {
        $field = SeoField::of($element);
        if ($field === null) {
            return Craft::t('quick-seo', 'This page has no SEO field.');
        }
        if ($user !== null && !Compat::canSave($element, $user)) {
            return Craft::t('quick-seo', 'You can’t change this page.');
        }
        $current = SeoField::valueOf($element);
        $value = $user !== null ? $field->applyInput($input, $current, $user) : $current->with($input);
        if ($value->toArray() === $current->toArray()) {
            return null;
        }
        $problems = Plugin::getInstance()->getPages()->problems($value);
        if ($problems !== []) {
            return implode(' ', $problems);
        }

        if ($isDryRun) {
            return null;
        }
        $element->setFieldValue($field->handle, $value);
        // Something else that's incomplete on the page is no reason to refuse a better description.
        if (!Craft::$app->getElements()->saveElement($element, false)) {
            return Craft::t('quick-seo', 'This page couldn’t be saved.');
        }
        Plugin::getInstance()->getPageIndex()->update($element::class, [(int)$element->id]);

        return null;
    }
}
