<?php

namespace wedevstudios\quickseo\compat\craft6;

use Craft;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

/**
 * Craft 6 only: encrypts with the application key, through Laravel's encrypter.
 */
final class Encryption
{
    public static function key(): string
    {
        return (string)config('app.key');
    }

    public static function encrypt(string $value): string
    {
        return Crypt::encryptString($value);
    }

    public static function decrypt(string $value): ?string
    {
        try {
            return Crypt::decryptString($value);
        } catch (DecryptException) {
        }

        // Written on Craft 5 before an upgrade: base64 of Yii's encryptByKey() with the security key, which
        // the adapter still reads from CRAFT_SECURITY_KEY.
        $raw = base64_decode($value, true);
        if ($raw === false) {
            return null;
        }
        try {
            $decrypted = Craft::$app->getSecurity()->decryptByKey($raw, null);
        } catch (\Throwable) {
            return null;
        }

        return is_string($decrypted) && $decrypted !== '' ? $decrypted : null;
    }
}
