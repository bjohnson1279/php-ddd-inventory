<?php

require_once __DIR__ . '/../vendor/autoload.php';

$once = in_array('--once', $argv);

// On canonical storage the reports are built by the shared schema. Forced RLS hides the list of
// tenants from the runtime role, so the operator names them.
if (strtolower(trim((string)getenv('STORAGE_MODE'))) === 'canonical') {
    $tenants = array_filter(array_map('trim', explode(',', (string)getenv('REPORTING_WORKER_TENANT'))));
    if ($tenants === []) {
        fwrite(STDERR, "[ReportWorker] REPORTING_WORKER_TENANT is required when STORAGE_MODE=canonical\n");
        exit(1);
    }
    $runtimeClass = \InventoryApp\Infrastructure\Canonical\CanonicalStorageRuntime::class;
    $reports = $runtimeClass::fromConfig($runtimeClass::loadConfig())->reports;
    do {
        foreach ($tenants as $tenant) {
            try {
                foreach ($reports->runDue($tenant) as $execution) {
                    echo "[ReportWorker] Report execution {$execution->id}: {$execution->status}\n";
                }
            } catch (\Throwable $e) {
                fwrite(STDERR, '[ReportWorker] Scheduled reports failed: ' . $e->getMessage() . "\n");
            }
        }
        if (!$once) {
            sleep(60);
        }
    } while (!$once);
    exit(0);
}

$capsule = require_once __DIR__ . '/../src/Infrastructure/Persistence/bootstrap_database.php';

use Illuminate\Database\Capsule\Manager as DB;

echo "[ReportWorker] Starting PHP report worker...\n";

do {
    // 1. Process Scheduler
    try {
        $now = date('Y-m-d H:i:s');
        $dueSchedules = DB::table('report_schedules')->where('next_run_at', '<=', $now)->get();
        foreach ($dueSchedules as $schedule) {
            // Update next run at
            // Mock cron parser by simply adding 24 hours
            $nextRun = date('Y-m-d H:i:s', strtotime('+24 hours'));
            DB::table('report_schedules')->where('id', $schedule->id)->update([
                'next_run_at' => $nextRun,
                'updated_at' => date('Y-m-d H:i:s')
            ]);

            // Queue Execution
            $execId = \Ramsey\Uuid\Uuid::uuid4()->toString();
            DB::table('report_executions')->insert([
                'id' => $execId,
                'report_definition_id' => $schedule->report_definition_id,
                'status' => 'PENDING',
                'format' => 'csv',
                'created_at' => date('Y-m-d H:i:s'),
                'updated_at' => date('Y-m-d H:i:s')
            ]);
            echo "[ReportWorker] Scheduled report {$schedule->report_definition_id} queued for execution.\n";
        }
    } catch (\Throwable $e) {
        echo "[ReportWorker] Scheduler error: " . $e->getMessage() . "\n";
    }

    // 2. Process Executions
    try {
        $pendingExecs = DB::table('report_executions')->where('status', 'PENDING')->get();
        foreach ($pendingExecs as $exec) {
            // Legacy storage has no report builder. Say so instead of reporting a file that does not exist.
            DB::table('report_executions')->where('id', $exec->id)->update([
                'status' => 'FAILED',
                'updated_at' => date('Y-m-d H:i:s')
            ]);
            echo "[ReportWorker] Report {$exec->id} failed: report exports need STORAGE_MODE=canonical\n";
        }
    } catch (\Throwable $e) {
        echo "[ReportWorker] Execution error: " . $e->getMessage() . "\n";
    }

    if ($once) {
        break;
    }
    usleep(5000000); // 5s

} while (!$once);

echo "[ReportWorker] Finished.\n";
