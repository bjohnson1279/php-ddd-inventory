<?php

namespace Tests\Unit\Infrastructure\Identity;

use InventoryApp\Infrastructure\Identity\SetupAccess;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SetupAccessTest extends TestCase
{
    #[DataProvider('refused')]
    public function testRefusesSetup(mixed $token, array $env): void
    {
        $this->assertFalse(SetupAccess::isAllowed($token, $env));
    }

    public static function refused(): array
    {
        return [
            'nothing configured or sent'        => [null, []],
            'token sent but none configured'    => ['guess', []],
            'empty token configured and sent'   => ['', ['SETUP_TOKEN' => '']],
            'no token sent'                     => [null, ['SETUP_TOKEN' => 'setup-secret']],
            'wrong token'                       => ['setup-secreT', ['SETUP_TOKEN' => 'setup-secret']],
            'public sign-up explicitly off'     => ['guess', ['ALLOW_PUBLIC_SIGNUP' => 'false']],
        ];
    }

    public function testAllowsTheConfiguredToken(): void
    {
        $this->assertTrue(SetupAccess::isAllowed('setup-secret', ['SETUP_TOKEN' => 'setup-secret']));
    }

    public function testAllowsEveryoneWhenPublicSignupIsOn(): void
    {
        $this->assertTrue(SetupAccess::isAllowed(null, ['ALLOW_PUBLIC_SIGNUP' => 'true']));
    }

    public function testReadsTheProcessEnvironmentByDefault(): void
    {
        $open = getenv('ALLOW_PUBLIC_SIGNUP');
        $token = getenv('SETUP_TOKEN');
        putenv('ALLOW_PUBLIC_SIGNUP=false');
        putenv('SETUP_TOKEN=setup-secret');
        try {
            $this->assertFalse(SetupAccess::isAllowed('guess'));
            $this->assertTrue(SetupAccess::isAllowed('setup-secret'));
        } finally {
            putenv($open === false ? 'ALLOW_PUBLIC_SIGNUP' : "ALLOW_PUBLIC_SIGNUP={$open}");
            putenv($token === false ? 'SETUP_TOKEN' : "SETUP_TOKEN={$token}");
        }
    }
}
