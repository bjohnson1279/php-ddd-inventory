<?php

namespace Tests\Integration\Http;

require_once __DIR__ . '/../bootstrap.php';

use Illuminate\Database\Capsule\Manager as DB;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('integration')]
class SetupTokenTest extends TestCase
{
    private const ADDRESS = '127.0.0.1:8098';
    private static ?int $pid = null;
    private string $tenantId;

    public static function setUpBeforeClass(): void
    {
        $output = [];
        exec('ALLOW_PUBLIC_SIGNUP=false SETUP_TOKEN=setup-secret php -S ' . self::ADDRESS
            . ' public/index.php > /dev/null 2>&1 & echo $!', $output);
        self::$pid = (int) ($output[0] ?? 0);

        [$host, $port] = explode(':', self::ADDRESS);
        for ($i = 0; $i < 50; $i++) {
            if ($fp = @fsockopen($host, (int) $port, $errno, $errstr, 0.1)) {
                fclose($fp);
                break;
            }
            usleep(50000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$pid) {
            exec('kill ' . self::$pid . ' > /dev/null 2>&1');
        }
    }

    protected function setUp(): void
    {
        $this->tenantId = 'setup-token-' . bin2hex(random_bytes(4));
    }

    public function testRefusesSetupWithoutTheToken(): void
    {
        foreach ([null, 'guess'] as $token) {
            [$status, $body] = $this->createOrganization($token);
            $this->assertSame(403, $status, $body);
            $this->assertStringContainsString('Tenant registration is disabled', $body);
        }
        $this->assertSame(0, DB::table('tenants')->where('id', $this->tenantId)->count());
    }

    public function testAllowsSetupWithTheToken(): void
    {
        [$status, $body] = $this->createOrganization('setup-secret');
        $this->assertSame(200, $status, $body);
        $this->assertSame(1, DB::table('tenants')->where('id', $this->tenantId)->count());
    }

    /** @return array{int, string} */
    private function createOrganization(?string $token): array
    {
        $context = stream_context_create(['http' => [
            'method'        => 'POST',
            'header'        => "Content-Type: application/json\r\n" . ($token === null ? '' : "X-Setup-Token: {$token}\r\n"),
            'content'       => json_encode([
                'orgName' => 'Token Org', 'tenantId' => $this->tenantId, 'adminName' => 'Admin',
                'adminEmail' => "{$this->tenantId}@example.com", 'adminPassword' => 'SecurePassword123',
            ]),
            'ignore_errors' => true,
        ]]);
        $body = (string) @file_get_contents('http://' . self::ADDRESS . '/api/setup', false, $context);
        preg_match('{HTTP\/\S*\s(\d{3})}', http_get_last_response_headers()[0] ?? '', $match);

        return [(int) ($match[1] ?? 0), $body];
    }
}
