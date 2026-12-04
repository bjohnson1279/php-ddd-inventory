<?php

declare(strict_types=1);

namespace InventoryApp\Infrastructure\Canonical;

class CanonicalHttpHandler
{
    public static function encodeHs256Jwt(array $payload, string $secret): string
    {
        $b64 = static fn (string $raw): string => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
        $header = $b64((string)json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $claims = $b64((string)json_encode($payload));
        $sig = $b64(hash_hmac('sha256', "{$header}.{$claims}", $secret, true));
        return "{$header}.{$claims}.{$sig}";
    }

    public static function decodeHs256Jwt(string $token, string $secret): ?array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            return null;
        }
        [$headerB64, $payloadB64, $sigB64] = $parts;
        $b64d = static function (string $in): ?string {
            $pad = strlen($in) % 4;
            if ($pad > 0) {
                $in .= str_repeat('=', 4 - $pad);
            }
            $decoded = base64_decode(strtr($in, '-_', '+/'), true);
            return $decoded === false ? null : $decoded;
        };
        $headerJson = $b64d($headerB64);
        $payloadJson = $b64d($payloadB64);
        $sigRaw = $b64d($sigB64);
        if ($headerJson === null || $payloadJson === null || $sigRaw === null) {
            return null;
        }
        $header = json_decode($headerJson, true);
        $payload = json_decode($payloadJson, true);
        if (!is_array($header) || ($header['alg'] ?? null) !== 'HS256' || !is_array($payload)) {
            return null;
        }
        $expected = hash_hmac('sha256', "{$headerB64}.{$payloadB64}", $secret, true);
        if (!hash_equals($expected, $sigRaw)) {
            return null;
        }
        if (isset($payload['exp']) && is_numeric($payload['exp']) && (int)$payload['exp'] < time()) {
            return null;
        }
        return $payload;
    }
    private static function getJwtSecret(): string
    {
        $secret = getenv('JWT_SECRET');
        if ($secret === false || trim($secret) === '') {
            if (getenv('APP_ENV') === 'production') {
                throw new \RuntimeException('FATAL: JWT_SECRET environment variable is not set.');
            }
            return 'fallback-jwt-secret-key-123!';
        }
        return $secret;
    }

    private static function headerValue(array $headers, string $name): ?string
    {
        $target = strtolower($name);
        foreach ($headers as $k => $v) {
            if (strtolower((string)$k) === $target) {
                return is_array($v) ? (string)($v[0] ?? '') : (string)$v;
            }
        }
        return null;
    }

    /**
     * Dispatches `/api/v1/canonical/*` requests and returns ['status' => int, 'body' => array],
     * or null if the URI is not a canonical route.
     */
    public static function handle(
        string $method,
        string $uri,
        array $headers,
        array $body,
        ?CanonicalStorageRuntime $runtimeOverride = null,
        ?array $envOverride = null
    ): ?array {
        $prefix = '/api/v1/canonical';
        if (!str_starts_with($uri, $prefix . '/')) {
            return null;
        }
        $subPath = substr($uri, strlen($prefix));

        $authHeader = self::headerValue($headers, 'Authorization') ?? '';
        if (!str_starts_with($authHeader, 'Bearer ')) {
            return ['status' => 401, 'body' => ['error' => 'Invalid or missing bearer token']];
        }
        $token = trim(substr($authHeader, 7));
        $decoded = self::decodeHs256Jwt($token, self::getJwtSecret());
        if ($decoded === null) {
            return ['status' => 401, 'body' => ['error' => 'Invalid or expired bearer token']];
        }

        $tenantId = isset($decoded['tenantId']) && is_string($decoded['tenantId']) ? trim($decoded['tenantId']) : '';
        if ($tenantId === '') {
            return ['status' => 401, 'body' => ['error' => 'Token missing tenantId claim']];
        }

        $headerTenant = self::headerValue($headers, 'X-Tenant-Id');
        if ($headerTenant !== null && $headerTenant !== '' && $headerTenant !== $tenantId) {
            return ['status' => 403, 'body' => ['error' => 'Tenant ID mismatch']];
        }

        $config = CanonicalStorageRuntime::loadConfig($envOverride);
        if (!$config['isCanonical']) {
            return ['status' => 503, 'body' => ['error' => 'Canonical storage mode is not enabled (STORAGE_MODE!=canonical)']];
        }

        $runtime = $runtimeOverride ?? CanonicalStorageRuntime::fromConfig($config);

        if ($method === 'GET' && $subPath === '/status') {
            return [
                'status' => 200,
                'body' => [
                    'storageMode' => $config['storageMode'],
                    'canonicalSchema' => $config['schema'],
                ],
            ];
        }

        if ($method === 'POST' && $subPath === '/tenants') {
            $name = (string)($body['name'] ?? '');
            $tenant = $runtime->identity->upsertTenant($tenantId, $name, $body['sourceMetadata'] ?? null);
            if (!empty($body['locationId'])) {
                $runtime->catalogStock->ensureTenantAndLocation(
                    $tenantId,
                    $name,
                    (string)$body['locationId'],
                    (string)($body['locationName'] ?? $body['locationId'])
                );
            }
            return ['status' => 200, 'body' => $tenant];
        }

        if ($method === 'POST' && $subPath === '/catalog/variants') {
            $variant = $runtime->catalogStock->upsertProductAndVariant(
                $tenantId,
                (string)$body['productId'],
                (string)$body['productName'],
                (string)$body['variantId'],
                (string)$body['sku'],
                (string)($body['variantName'] ?? $body['productName']),
                (int)($body['priceCents'] ?? 0),
                (string)($body['currency'] ?? 'USD'),
                (string)($body['baseUnit'] ?? 'each')
            );
            if (!empty($body['primaryBarcode'])) {
                $runtime->catalogStock->assignBarcode(
                    $tenantId,
                    (string)$body['variantId'],
                    (string)$body['primaryBarcode'],
                    true
                );
            }
            return ['status' => 200, 'body' => $variant];
        }

        if ($method === 'GET' && preg_match('#^/stock/sku/([^/]+)/([^/]+)$#', $subPath, $m)) {
            $stock = $runtime->catalogStock->getStockBySku($tenantId, urldecode($m[1]), urldecode($m[2]));
            if ($stock === null) {
                return ['status' => 404, 'body' => ['error' => 'Stock record not found']];
            }
            return ['status' => 200, 'body' => $stock];
        }

        if ($method === 'POST' && $subPath === '/stock/receive') {
            try {
                $stock = $runtime->catalogStock->receiveStock(
                    $tenantId,
                    (string)$body['variantId'],
                    (string)$body['locationId'],
                    $body['quantity'],
                    (string)$body['mutationId'],
                    (string)($body['reason'] ?? 'receive'),
                    isset($body['expectedVersion']) ? (int)$body['expectedVersion'] : null
                );
                return ['status' => 200, 'body' => $stock];
            } catch (OptimisticConcurrencyException $e) {
                return ['status' => 409, 'body' => ['error' => $e->getMessage()]];
            }
        }

        if ($method === 'POST' && $subPath === '/stock/dispatch') {
            try {
                $stock = $runtime->catalogStock->dispatchStock(
                    $tenantId,
                    (string)$body['variantId'],
                    (string)$body['locationId'],
                    $body['quantity'],
                    (string)$body['mutationId'],
                    (string)($body['reason'] ?? 'dispatch'),
                    isset($body['expectedVersion']) ? (int)$body['expectedVersion'] : null
                );
                return ['status' => 200, 'body' => $stock];
            } catch (OptimisticConcurrencyException | InsufficientStockException $e) {
                return ['status' => 409, 'body' => ['error' => $e->getMessage()]];
            }
        }

        if ($method === 'POST' && $subPath === '/journals') {
            try {
                $journal = $runtime->journalsOutbox->postJournal(
                    $tenantId,
                    (string)$body['journalId'],
                    (string)$body['entryDate'],
                    (string)$body['description'],
                    (string)($body['accountingMethod'] ?? 'ACCRUAL'),
                    (string)($body['currency'] ?? 'USD'),
                    (string)($body['actorId'] ?? 'system'),
                    (array)($body['lines'] ?? []),
                    (string)($body['kind'] ?? 'MANUAL'),
                    isset($body['sourceId']) ? (string)$body['sourceId'] : null,
                    isset($body['referenceId']) ? (string)$body['referenceId'] : null
                );
                return ['status' => 200, 'body' => $journal];
            } catch (JournalBalanceException $e) {
                return ['status' => 400, 'body' => ['error' => $e->getMessage()]];
            }
        }

        if ($method === 'GET' && preg_match('#^/journals/([^/]+)$#', $subPath, $m)) {
            $journal = $runtime->journalsOutbox->getJournal($tenantId, urldecode($m[1]));
            if ($journal === null) {
                return ['status' => 404, 'body' => ['error' => 'Journal not found']];
            }
            return ['status' => 200, 'body' => $journal];
        }

        if ($method === 'POST' && $subPath === '/outbox') {
            $ev = $runtime->journalsOutbox->appendOutboxEvent(
                $tenantId,
                (string)$body['streamId'],
                (string)$body['aggregateType'],
                (string)$body['aggregateId'],
                (string)$body['eventType'],
                (array)($body['payload'] ?? []),
                isset($body['eventId']) ? (string)$body['eventId'] : null
            );
            return ['status' => 200, 'body' => $ev];
        }

        if ($method === 'POST' && $subPath === '/identity/permissions') {
            $perm = $runtime->identity->upsertPermission($tenantId, (string)$body['id'], $body['sourceMetadata'] ?? null);
            return ['status' => 200, 'body' => $perm];
        }

        if ($method === 'POST' && $subPath === '/identity/roles') {
            $role = $runtime->identity->upsertRole($tenantId, (string)$body['id'], (string)$body['name'], $body['sourceMetadata'] ?? null);
            foreach ((array)($body['permissions'] ?? []) as $permId) {
                $runtime->identity->upsertPermission($tenantId, (string)$permId);
                $runtime->identity->grantPermissionToRole($tenantId, (string)$body['id'], (string)$permId);
            }
            return ['status' => 200, 'body' => $role];
        }

        if ($method === 'POST' && $subPath === '/identity/users') {
            $user = $runtime->identity->createUser(
                $tenantId,
                (string)$body['id'],
                (string)$body['email'],
                (string)$body['passwordHash'],
                'NONE',
                isset($body['active']) ? (bool)$body['active'] : true,
                isset($body['displayName']) ? (string)$body['displayName'] : null,
                $body['sourceMetadata'] ?? null
            );
            $projected = $user['role'];
            foreach ((array)($body['roleIds'] ?? []) as $roleId) {
                $projected = $runtime->identity->assignRoleToUser($tenantId, (string)$body['id'], (string)$roleId);
            }
            $user['role'] = $projected;
            return ['status' => 200, 'body' => $user];
        }

        if ($method === 'GET' && preg_match('#^/identity/users/([^/]+)/permissions/([^/]+)$#', $subPath, $m)) {
            $userId = urldecode($m[1]);
            $permId = urldecode($m[2]);
            $allowed = $runtime->identity->hasPermission($tenantId, $userId, $permId);
            return [
                'status' => 200,
                'body' => [
                    'tenantId' => $tenantId,
                    'userId' => $userId,
                    'permissionId' => $permId,
                    'allowed' => $allowed,
                ],
            ];
        }

        // ------------------------------------------------------------------
        // Migration 0004 Extended Feature Stores
        // ------------------------------------------------------------------

        if ($method === 'POST' && $subPath === '/periods') {
            $p = $runtime->extendedFeatures->createAccountingPeriod(
                $tenantId,
                (string)$body['id'],
                (string)$body['name'],
                (string)$body['startDate'],
                (string)$body['endDate']
            );
            return ['status' => 200, 'body' => $p];
        }

        if ($method === 'POST' && preg_match('#^/periods/([^/]+)/close$#', $subPath, $m)) {
            $p = $runtime->extendedFeatures->closeAccountingPeriod($tenantId, urldecode($m[1]), (string)$body['closedBy']);
            return $p === null ? ['status' => 404, 'body' => ['error' => 'Accounting period not found']] : ['status' => 200, 'body' => $p];
        }

        if ($method === 'GET' && preg_match('#^/periods/([^/]+)$#', $subPath, $m)) {
            $p = $runtime->extendedFeatures->getAccountingPeriod($tenantId, urldecode($m[1]));
            return $p === null ? ['status' => 404, 'body' => ['error' => 'Accounting period not found']] : ['status' => 200, 'body' => $p];
        }

        if ($method === 'POST' && $subPath === '/cost-layers') {
            $layer = $runtime->extendedFeatures->addCostLayer(
                $tenantId,
                (string)$body['id'],
                (string)$body['variantId'],
                (string)$body['locationId'],
                $body['quantity'],
                (int)$body['unitCostCents'],
                (string)($body['currency'] ?? 'USD'),
                (string)($body['method'] ?? 'FIFO'),
                isset($body['sourceMovementId']) ? (string)$body['sourceMovementId'] : null
            );
            return ['status' => 200, 'body' => $layer];
        }

        if ($method === 'POST' && $subPath === '/cost-layers/consume') {
            try {
                $res = $runtime->extendedFeatures->consumeCostLayers(
                    $tenantId,
                    (string)$body['variantId'],
                    (string)$body['locationId'],
                    $body['quantity'],
                    (string)($body['method'] ?? 'FIFO')
                );
                return ['status' => 200, 'body' => $res];
            } catch (InsufficientCostLayersException $e) {
                return ['status' => 409, 'body' => ['error' => $e->getMessage()]];
            }
        }

        if ($method === 'POST' && $subPath === '/lots') {
            $lot = $runtime->extendedFeatures->upsertLot(
                $tenantId,
                (string)$body['id'],
                (string)$body['variantId'],
                (string)$body['locationId'],
                (string)$body['lotNumber'],
                $body['quantity'],
                (string)($body['status'] ?? 'ACTIVE'),
                isset($body['manufacturedAt']) ? (string)$body['manufacturedAt'] : null,
                isset($body['expiresAt']) ? (string)$body['expiresAt'] : null
            );
            return ['status' => 200, 'body' => $lot];
        }

        if ($method === 'POST' && $subPath === '/serials') {
            $sn = $runtime->extendedFeatures->registerSerial(
                $tenantId,
                (string)$body['id'],
                (string)$body['variantId'],
                (string)$body['serialNumber'],
                isset($body['locationId']) ? (string)$body['locationId'] : null,
                isset($body['lotId']) ? (string)$body['lotId'] : null,
                (string)($body['status'] ?? 'AVAILABLE'),
                isset($body['unitCostCents']) ? (int)$body['unitCostCents'] : null,
                isset($body['currency']) ? (string)$body['currency'] : null
            );
            return ['status' => 200, 'body' => $sn];
        }

        if ($method === 'GET' && preg_match('#^/serials/([^/]+)$#', $subPath, $m)) {
            $sn = $runtime->extendedFeatures->getSerialByNumber($tenantId, urldecode($m[1]));
            return $sn === null ? ['status' => 404, 'body' => ['error' => 'Serial number not found']] : ['status' => 200, 'body' => $sn];
        }

        if ($method === 'POST' && $subPath === '/kits/components') {
            $comp = $runtime->extendedFeatures->setKitComponent(
                $tenantId,
                (string)$body['kitVariantId'],
                (string)$body['componentVariantId'],
                $body['quantity']
            );
            return ['status' => 200, 'body' => $comp];
        }

        if ($method === 'GET' && preg_match('#^/kits/([^/]+)/components$#', $subPath, $m)) {
            return ['status' => 200, 'body' => $runtime->extendedFeatures->listKitComponents($tenantId, urldecode($m[1]))];
        }

        if ($method === 'POST' && $subPath === '/suppliers') {
            $sup = $runtime->extendedFeatures->upsertSupplier(
                $tenantId,
                (string)$body['id'],
                (string)$body['code'],
                (string)$body['name'],
                isset($body['email']) ? (string)$body['email'] : null,
                (string)($body['currency'] ?? 'USD'),
                isset($body['active']) ? (bool)$body['active'] : true
            );
            return ['status' => 200, 'body' => $sup];
        }

        if ($method === 'POST' && $subPath === '/purchase-orders') {
            $po = $runtime->extendedFeatures->createPurchaseOrder(
                $tenantId,
                (string)$body['id'],
                (string)$body['supplierId'],
                (string)$body['locationId'],
                (string)$body['poNumber'],
                (string)($body['currency'] ?? 'USD'),
                (array)($body['lines'] ?? []),
                (string)($body['status'] ?? 'SUBMITTED')
            );
            return ['status' => 200, 'body' => $po];
        }

        if ($method === 'POST' && preg_match('#^/purchase-orders/([^/]+)/receive$#', $subPath, $m)) {
            try {
                $po = $runtime->extendedFeatures->receivePurchaseOrderLine(
                    $tenantId,
                    urldecode($m[1]),
                    (string)$body['variantId'],
                    $body['quantity']
                );
                return ['status' => 200, 'body' => $po];
            } catch (ExtendedEntityNotFoundException $e) {
                return ['status' => 404, 'body' => ['error' => $e->getMessage()]];
            }
        }

        if ($method === 'GET' && preg_match('#^/purchase-orders/([^/]+)$#', $subPath, $m)) {
            $po = $runtime->extendedFeatures->getPurchaseOrder($tenantId, urldecode($m[1]));
            return $po === null ? ['status' => 404, 'body' => ['error' => 'Purchase order not found']] : ['status' => 200, 'body' => $po];
        }

        if ($method === 'POST' && $subPath === '/transfers') {
            $tr = $runtime->extendedFeatures->createTransfer(
                $tenantId,
                (string)$body['id'],
                (string)$body['fromLocationId'],
                (string)$body['toLocationId'],
                (array)($body['lines'] ?? []),
                (string)($body['status'] ?? 'IN_TRANSIT')
            );
            return ['status' => 200, 'body' => $tr];
        }

        if ($method === 'POST' && preg_match('#^/transfers/([^/]+)/receive$#', $subPath, $m)) {
            try {
                $tr = $runtime->extendedFeatures->receiveTransferLine(
                    $tenantId,
                    urldecode($m[1]),
                    (string)$body['variantId'],
                    $body['quantity']
                );
                return ['status' => 200, 'body' => $tr];
            } catch (ExtendedEntityNotFoundException $e) {
                return ['status' => 404, 'body' => ['error' => $e->getMessage()]];
            }
        }

        if ($method === 'GET' && preg_match('#^/transfers/([^/]+)$#', $subPath, $m)) {
            $tr = $runtime->extendedFeatures->getTransfer($tenantId, urldecode($m[1]));
            return $tr === null ? ['status' => 404, 'body' => ['error' => 'Transfer not found']] : ['status' => 200, 'body' => $tr];
        }

        return ['status' => 404, 'body' => ['error' => 'Canonical route not found']];
    }
}
