<?php

namespace wedevstudios\quickseo\compat\craft6;

use CraftCms\Cms\Support\Facades\ResponseHeaders;
use Symfony\Component\HttpFoundation\Response;

/**
 * Headers of the response Craft 6 is about to send.
 */
final class Headers
{
    public static function set(string $name, string $value): void
    {
        ResponseHeaders::set($name, $value);
    }

    public static function add(string $name, string $value): void
    {
        ResponseHeaders::set($name, $value, false);
    }

    /**
     * Craft adds a script that runs the queue to pages, before it looks at the type that was set for them.
     */
    public static function onlyBody(string $body): void
    {
        ResponseHeaders::modify(static function(Response $response) use ($body): void {
            $response->setContent($body);
            if ($response->headers->has('Content-Length')) {
                $response->headers->set('Content-Length', (string)strlen($body));
            }
        });
    }
}
