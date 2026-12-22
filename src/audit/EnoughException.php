<?php

namespace wedevstudios\quickseo\audit;

use RuntimeException;

/**
 * Ends a request once its headers are there, when nobody needs the rest.
 */
final class EnoughException extends RuntimeException
{
}
