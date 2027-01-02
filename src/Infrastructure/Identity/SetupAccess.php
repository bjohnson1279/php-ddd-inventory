<?php

namespace InventoryApp\Infrastructure\Identity;

/**
 * Creating an organization needs no login, so it is closed by default. It opens to callers who
 * send SETUP_TOKEN in the X-Setup-Token header, or to everyone with ALLOW_PUBLIC_SIGNUP=true.
 */
class SetupAccess
{
    /** @param array<string, mixed>|null $env Settings to use instead of the process environment */
    public static function isAllowed(mixed $setupToken, ?array $env = null): bool
    {
        if (strtolower(trim(self::setting('ALLOW_PUBLIC_SIGNUP', $env))) === 'true') {
            return true;
        }
        $expected = self::setting('SETUP_TOKEN', $env);

        return $expected !== '' && is_string($setupToken) && hash_equals($expected, $setupToken);
    }

    private static function setting(string $name, ?array $env): string
    {
        if ($env !== null) {
            return (string) ($env[$name] ?? '');
        }
        $value = getenv($name);

        // Dotenv puts values from .env in $_ENV only.
        return (string) ($value !== false ? $value : ($_ENV[$name] ?? ''));
    }
}
