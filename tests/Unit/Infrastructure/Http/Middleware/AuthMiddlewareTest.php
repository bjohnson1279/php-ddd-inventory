<?php

namespace Tests\Unit\Infrastructure\Http\Middleware;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use InventoryApp\Infrastructure\Http\Middleware\AuthMiddleware;
use InventoryApp\Infrastructure\Identity\ApiTokenService;
use InventoryApp\Infrastructure\Http\Response;

/** Request surface AuthMiddleware uses; PHPUnit 12+ can no longer add methods to stdClass mocks. */
interface AuthRequestDouble
{
    public function header(string $name, mixed $default = null): mixed;

    public function merge(array $values): void;
}

class AuthMiddlewareTest extends TestCase
{
    private $tokenService;
    private $middleware;

    protected function setUp(): void
    {
        $this->tokenService = $this->createMock(ApiTokenService::class);
        $this->middleware = new AuthMiddleware($this->tokenService);
    }

    public function testMissingAuthHeaderReturns401(): void
    {
        $request = $this->createMock(AuthRequestDouble::class);
        $request->method('header')->with('Authorization', '')->willReturn('');

        $response = $this->middleware->handle($request, function() {});

        $this->assertInstanceOf(Response::class, $response);
        $this->assertEquals(401, $response->getStatusCode());
        $this->assertStringContainsString('Missing or malformed', $response->getContent());
    }

    public function testInvalidTokenReturns401(): void
    {
        $request = $this->createMock(AuthRequestDouble::class);
        $request->method('header')->with('Authorization', '')->willReturn('Bearer invalid-token');

        $this->tokenService->method('validate')->with('invalid-token')->willReturn(null);

        $response = $this->middleware->handle($request, function() {});

        $this->assertEquals(401, $response->getStatusCode());
        $this->assertStringContainsString('Invalid or expired token', $response->getContent());
    }

    public function testValidTokenCallsNext(): void
    {
        $request = $this->createMock(AuthRequestDouble::class);
        $request->method('header')->willReturn('Bearer valid-token');

        $tokenData = (object)['user_id' => 'u1', 'tenant_id' => 't1'];
        $this->tokenService->method('validate')->with('valid-token')->willReturn($tokenData);

        $request->expects($this->once())->method('merge')->with([
            '_auth_user_id' => 'u1',
            '_auth_tenant_id' => 't1',
            '_auth_roles' => [],
            '_auth_permissions' => []
        ]);

        $called = false;
        $this->middleware->handle($request, function($req) use (&$called) {
            $called = true;
            return 'OK';
        });

        $this->assertTrue($called);
    }

    #[DataProvider('tenantlessTokenProvider')]
    public function testTokenWithoutTenantIsRejectedWith401(object $tokenData): void
    {
        $request = $this->createMock(AuthRequestDouble::class);
        $request->method('header')->willReturn('Bearer tenantless-token');
        $request->expects($this->never())->method('merge');

        $this->tokenService->method('validate')->with('tenantless-token')->willReturn($tokenData);

        $called = false;
        $response = $this->middleware->handle($request, function () use (&$called) {
            $called = true;
            return 'OK';
        });

        $this->assertFalse($called, 'A tenantless token must never reach the controller');
        $this->assertInstanceOf(Response::class, $response);
        $this->assertEquals(401, $response->getStatusCode());
        $this->assertStringContainsString('no tenant', $response->getContent());
    }

    public static function tenantlessTokenProvider(): array
    {
        return [
            'missing tenant_id' => [(object) ['user_id' => 'u1']],
            'null tenant_id'    => [(object) ['user_id' => 'u1', 'tenant_id' => null]],
            'empty tenant_id'   => [(object) ['user_id' => 'u1', 'tenant_id' => '']],
            'blank tenant_id'   => [(object) ['user_id' => 'u1', 'tenant_id' => '   ']],
        ];
    }
}
