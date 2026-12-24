<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Canonical;

use InventoryApp\Infrastructure\Canonical\CanonicalReportRepository;
use InventoryApp\Infrastructure\Http\Controllers\CanonicalReportController;
use InventoryApp\Infrastructure\Http\FileResponse;
use InventoryApp\Infrastructure\Http\Response;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\TestCase;

/**
 * Statuses and how the schema's report functions are called. The functions themselves, forced RLS
 * and the exported bytes are proven against PostgreSQL 16 by the parent repository's
 * tests/harness/test_canonical_reports.py and test_canonical_report_backends.py.
 */
class CanonicalReportTest extends TestCase
{
    /** @var list<array{0: string, 1: array}> */
    private array $calls = [];

    /** @param array<string, list<string|null>|\Throwable> $answers rows by schema function */
    private function controller(array $answers = []): CanonicalReportController
    {
        $open = false;
        $pdo = $this->createStub(PDO::class);
        $pdo->method('beginTransaction')->willReturnCallback(function () use (&$open) {
            return $open = true;
        });
        $pdo->method('inTransaction')->willReturnCallback(function () use (&$open) {
            return $open;
        });
        $pdo->method('commit')->willReturnCallback(function () use (&$open) {
            $this->calls[] = ['commit', []];
            $open = false;
            return true;
        });
        $pdo->method('rollBack')->willReturnCallback(function () use (&$open) {
            $this->calls[] = ['rollback', []];
            $open = false;
            return true;
        });
        $pdo->method('prepare')->willReturnCallback(function (string $sql) use ($answers) {
            $name = preg_match('/"inventory"\.(\w+)\(/', $sql, $m) === 1 ? $m[1] : 'set_config';
            $answer = $answers[$name] ?? [null];
            $statement = $this->createStub(PDOStatement::class);
            $statement->method('execute')->willReturnCallback(function (?array $args) use ($name, $answer) {
                $this->calls[] = [$name, $args];
                return $answer instanceof \Throwable ? throw $answer : true;
            });
            $statement->method('fetchAll')->willReturn($answer instanceof \Throwable ? [] : $answer);
            return $statement;
        });
        return new CanonicalReportController(new CanonicalReportRepository($pdo));
    }

    private function argsOf(string $function): array
    {
        return array_values(array_filter($this->calls, static fn (array $c): bool => $c[0] === $function))[0][1];
    }

    private static function refused(string $state, string $detail): PDOException
    {
        $e = new class ("SQLSTATE[{$state}]") extends PDOException {
            public function setState(string $state): void
            {
                $this->code = $state;
            }
        };
        $e->setState($state);
        $e->errorInfo = [$state, 7, $detail];
        return $e;
    }

    public function testCreatorComesFromTheTokenAndEmptyFiltersStayAnObject(): void
    {
        $response = $this->controller(['create_report' => ['{"id":"r1","filters":{}}']])
            ->create('t1', 'u1', ['name' => 'Stock', 'type' => 'STOCK', 'filters' => [], 'createdBy' => 'spoof']);
        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame('{"success":true,"report":{"id":"r1","filters":{}}}', $response->getContent());
        $this->assertSame(['set_config', 'create_report', 'commit'], array_column($this->calls, 0));
        $this->assertSame(['t1'], $this->argsOf('set_config'));
        $this->assertSame(['Stock', null, 'STOCK', '{}', 'u1'], array_slice($this->argsOf('create_report'), 1));
    }

    public function testIdentityIsCheckedBeforeTheDatabase(): void
    {
        $controller = $this->controller();
        foreach ([[401, '', 'u1', []], [401, 't1', ' ', []], [403, 't1', 'u1', ['tenantId' => 't2']], [403, 't1', 'u1', ['tenant_id' => 't2']]] as [$status, $tenant, $user, $input]) {
            $this->assertSame($status, $controller->create($tenant, $user, $input)->getStatusCode());
            $this->assertSame($status, $controller->execute($tenant, $user, 'r1', $input)->getStatusCode());
            $this->assertSame($status, $controller->schedule($tenant, $user, 'r1', $input)->getStatusCode());
        }
        $this->assertSame(403, $controller->setScheduleActive('t1', 's1', ['tenantId' => 't2'])->getStatusCode());
        $this->assertSame([], $this->calls);
    }

    public function testOnlyTheSchemasOwnRefusalIsShown(): void
    {
        $response = $this->controller(['run_report' => self::refused('22023', "ERROR:  Report format must be csv or json\nCONTEXT:  PL/pgSQL")])
            ->execute('t1', 'u1', 'r1', ['format' => 'pdf']);
        $this->assertSame([400, '{"error":"Report format must be csv or json"}'], [$response->getStatusCode(), $response->getContent()]);
        $this->assertContains('rollback', array_column($this->calls, 0));

        $previous = ini_set('error_log', '/dev/null');
        $response = $this->controller(['run_report' => self::refused('42501', 'ERROR:  secret')])->execute('t1', 'u1', 'r1', []);
        ini_set('error_log', (string)$previous);
        $this->assertSame([500, '{"error":"Internal server error"}'], [$response->getStatusCode(), $response->getContent()]);
    }

    public function testAnythingTheTenantDoesNotHaveIsNotFound(): void
    {
        $controller = $this->controller();
        $responses = [
            $controller->execute('t1', 'u1', 'x', []), $controller->execution('t1', 'x'), $controller->content('t1', 'x'),
            $controller->schedule('t1', 'u1', 'x', []), $controller->setScheduleActive('t1', 'x', ['active' => true]),
        ];
        $this->assertSame([404, 404, 404, 404, 404], array_map(static fn (Response $r): int => $r->getStatusCode(), $responses));
    }

    public function testRunAndDownload(): void
    {
        $response = $this->controller(['run_report' => ['{"id":"e1"}']])->execute('t1', 'u1', 'r1', []);
        $this->assertSame([202, '{"success":true,"executionId":"e1","execution":{"id":"e1"}}'], [$response->getStatusCode(), $response->getContent()]);
        [$report, , $format, $actor] = $this->argsOf('run_report');
        $this->assertSame(['r1', 'csv', 'u1'], [$report, $format, $actor]);

        foreach (['csv' => 'text/csv; charset=utf-8', 'json' => 'application/json; charset=utf-8'] as $format => $type) {
            $file = $this->controller(['get_report_execution' => ['{"id":"e1","format":"' . $format . '"}'], 'report_content' => ["a\r\n"]])->content('t1', 'e1');
            $this->assertInstanceOf(FileResponse::class, $file);
            $this->assertSame([200, "a\r\n"], [$file->getStatusCode(), $file->getContent()]);
            $this->assertSame($type, $file->getHeaders()['Content-Type']);
            $this->assertSame("attachment; filename=\"report-e1.{$format}\"", $file->getHeaders()['Content-Disposition']);
        }

        $failed = $this->controller(['get_report_execution' => ['{"id":"e1","format":"csv","error":"Too many rows"}']])->content('t1', 'e1');
        $this->assertSame([409, '{"error":"Too many rows"}'], [$failed->getStatusCode(), $failed->getContent()]);
    }

    public function testSchedulesAndListings(): void
    {
        $controller = $this->controller([
            'schedule_report' => ['{"id":"s1"}'], 'list_report_schedules' => ['{"id":"s1"}'], 'set_report_schedule_active' => ['{"id":"s1"}'],
            'run_due_reports' => ['{"id":"e1"}'], 'list_report_executions' => ['{"id":"e1"}'], 'get_report_execution' => ['{"id":"e1"}'],
            'list_reports' => [],
        ]);
        $this->assertSame(201, $controller->schedule('t1', 'u1', 'r1', ['cronExpression' => '0 9 * * *'])->getStatusCode());
        $this->assertSame(['0 9 * * *', 'csv', 'INTERNAL', 'u1'], array_slice($this->argsOf('schedule_report'), 2));
        $this->assertSame('{"schedules":[{"id":"s1"}]}', $controller->schedules('t1')->getContent());
        $this->assertSame('{"schedule":{"id":"s1"}}', $controller->setScheduleActive('t1', 's1', ['active' => false])->getContent());
        $this->assertSame(['s1', 'false'], $this->argsOf('set_report_schedule_active'));
        $this->assertSame('{"executions":[{"id":"e1"}]}', $controller->runDue('t1')->getContent());
        $this->assertSame('{"executions":[{"id":"e1"}]}', $controller->executions('t1')->getContent());
        $this->assertSame('{"execution":{"id":"e1"}}', $controller->execution('t1', 'e1')->getContent());
        $this->assertSame('{"reports":[]}', $controller->list('t1')->getContent());
    }

    public function testUnusableSchemasAreRejected(): void
    {
        foreach (['public', 'bad-name'] as $schema) {
            try {
                new CanonicalReportRepository($this->createStub(PDO::class), $schema);
                $this->fail("{$schema} must be rejected");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('Invalid canonical schema name', $e->getMessage());
            }
        }
    }
}
