<?php

declare(strict_types=1);

namespace InventoryApp\Infrastructure\Canonical;

use InvalidArgumentException;
use PDO;
use RuntimeException;

class CanonicalStorageRuntime
{
    private const RESERVED_SCHEMAS = ['public', 'pg_catalog', 'information_schema'];
    private const VALID_MODES = ['legacy', 'canonical'];

    public string $schema;
    public CanonicalCatalogStockRepository $catalogStock;
    public CanonicalJournalsOutboxRepository $journalsOutbox;
    public CanonicalIdentityRepository $identity;
    public CanonicalExtendedFeaturesRepository $extendedFeatures;
    public CanonicalCycleCountRepository $cycleCounts;
    public CanonicalApprovalRepository $approvals;
    public CanonicalReportRepository $reports;

    public function __construct(PDO $pdo, string $schema = 'inventory')
    {
        $this->schema = $schema;
        $this->catalogStock = new CanonicalCatalogStockRepository($pdo, $schema);
        $this->journalsOutbox = new CanonicalJournalsOutboxRepository($pdo, $schema);
        $this->identity = new CanonicalIdentityRepository($pdo, $schema);
        $this->extendedFeatures = new CanonicalExtendedFeaturesRepository($pdo, $schema);
        $this->cycleCounts = new CanonicalCycleCountRepository($pdo, $schema);
        $this->approvals = new CanonicalApprovalRepository($pdo, $schema);
        $this->reports = new CanonicalReportRepository($pdo, $schema);
    }

    public static function loadConfig(?array $env = null): array
    {
        $get = static function (string $key) use ($env): string {
            if ($env !== null) {
                return (string)($env[$key] ?? '');
            }
            $val = getenv($key);
            return $val === false ? '' : (string)$val;
        };

        $dbUrl = trim($get('CANONICAL_DATABASE_URL') ?: $get('DATABASE_URL'));
        $explicitMode = strtolower(trim($get('STORAGE_MODE')));
        $isPostgresDsn = $dbUrl !== '' && preg_match('/^postgres(?:ql)?(?:\+[a-z0-9_]+)?:\/\//i', $dbUrl) === 1;
        $rawMode = $explicitMode !== '' ? $explicitMode : ($isPostgresDsn ? 'canonical' : 'legacy');
        if (!in_array($rawMode, self::VALID_MODES, true)) {
            throw new InvalidArgumentException("Unsupported STORAGE_MODE: {$rawMode} (expected 'legacy' or 'canonical')");
        }

        $schema = trim($get('CANONICAL_SCHEMA') ?: 'inventory');
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $schema) || in_array($schema, self::RESERVED_SCHEMAS, true)) {
            throw new InvalidArgumentException("Invalid CANONICAL_SCHEMA: {$schema}");
        }

        if ($rawMode === 'canonical' && $dbUrl === '') {
            throw new InvalidArgumentException('CANONICAL_DATABASE_URL (or DATABASE_URL) is required when STORAGE_MODE=canonical');
        }

        return [
            'storageMode' => $rawMode,
            'isCanonical' => $rawMode === 'canonical',
            'schema' => $schema,
            'databaseUrl' => $dbUrl !== '' ? $dbUrl : null,
        ];
    }

    public static function parsePdoDsn(string $url): array
    {
        $parts = parse_url($url);
        if ($parts === false || empty($parts['host']) || empty($parts['path'])) {
            throw new InvalidArgumentException('Invalid PostgreSQL connection URL');
        }
        $host = $parts['host'];
        $port = $parts['port'] ?? 5432;
        $dbname = ltrim((string)$parts['path'], '/');
        $user = isset($parts['user']) ? urldecode((string)$parts['user']) : '';
        $pass = isset($parts['pass']) ? urldecode((string)$parts['pass']) : '';
        return [
            'dsn' => "pgsql:host={$host};port={$port};dbname={$dbname}",
            'user' => $user,
            'pass' => $pass,
        ];
    }

    public static function fromConfig(array $config): self
    {
        if (empty($config['isCanonical']) || empty($config['databaseUrl'])) {
            throw new RuntimeException('CanonicalStorageRuntime requires STORAGE_MODE=canonical and a database URL');
        }
        $conn = self::parsePdoDsn((string)$config['databaseUrl']);
        $pdo = new PDO($conn['dsn'], $conn['user'], $conn['pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        return new self($pdo, (string)$config['schema']);
    }
}
