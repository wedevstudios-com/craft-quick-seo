<?php

namespace wedevstudios\quickseo\compat\craft6;

use CraftCms\Cms\Asset\AssetTransformers;
use wedevstudios\quickseo\elements\Asset;

/**
 * Craft 6's image transforms.
 */
final class Transforms
{
    /**
     * @param array<string, mixed> $transform
     */
    public static function url(Asset $asset, array $transform): string
    {
        $transformers = app(AssetTransformers::class);

        return $transformers->withImmediateTransforms(static fn(): string => $transformers->transform($asset, $transform)->url);
    }
}
