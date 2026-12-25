<?php

namespace wedevstudios\quickseo\events;

use craft\models\Site;
use yii\base\Event;

/**
 * An audit that's done.
 */
class AuditEvent extends Event
{
    public Site $site;

    public int $auditId;

    /** Out of 100; null when no page could be opened. */
    public ?int $score = null;
}
