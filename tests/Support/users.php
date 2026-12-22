<?php

/**
 * Test helpers for users with given permissions. Loaded from tests/Pest.php.
 */

use craft\elements\User;
use wedevstudios\quickseo\helpers\Compat;

/**
 * A user who holds exactly the given permissions. It is never saved, so tests don't depend on the
 * edition's user limit.
 */
function userWith(string ...$permissions): User
{
    $user = new class() extends User {
        /** @var string[] */
        public array $granted = [];

        // Untyped like Laravel's can() on Craft 6; compatible with Craft 5's can(string): bool.
        public function can($abilities, $arguments = []): bool
        {
            return is_string($abilities) && in_array(strtolower($abilities), $this->granted, true);
        }
    };
    $user->granted = array_map('strtolower', $permissions);

    return $user;
}

function savedUserWith(string $username, string ...$permissions): User
{
    $user = new User(['username' => $username, 'email' => "$username@example.test"]);
    if (!Craft::$app->getElements()->saveElement($user, false)) {
        throw new RuntimeException('User could not be saved: ' . json_encode(Compat::errors($user)));
    }
    Craft::$app->getUserPermissions()->saveUserPermissions($user->id, array_map('strtolower', $permissions));

    return $user;
}

/**
 * Whether element search can find rows the test saved. Each test runs in a transaction, and MySQL's and
 * MariaDB's full-text indexes only see committed rows, so search terms are only checked on PostgreSQL.
 */
function searchSeesTestRows(): bool
{
    return getenv('QS_TEST_DB') !== 'mysql';
}
