<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class AuditQueryPerformanceCommand extends Command
{
    protected $signature = 'audit:query-performance';

    protected $description = 'Run EXPLAIN on critical queries and assert index usage';

    private array $queries = [
        'bay_overlap' => [
            'sql' => 'EXPLAIN SELECT * FROM appointments WHERE service_bay_id = 1 AND scheduled_start_at < ? AND scheduled_end_at > ?',
            'bindings' => ['2026-01-01 10:00:00', '2026-01-01 09:00:00'],
            'expected_key' => 'idx_bay_window',
        ],
        'tech_overlap' => [
            'sql' => 'EXPLAIN SELECT * FROM appointments WHERE technician_id = 1 AND scheduled_start_at < ? AND scheduled_end_at > ?',
            'bindings' => ['2026-01-01 10:00:00', '2026-01-01 09:00:00'],
            'expected_key' => 'idx_tech_window',
        ],
        'customer_status' => [
            'sql' => 'EXPLAIN SELECT * FROM appointments WHERE customer_id = 1 AND status = ?',
            'bindings' => ['confirmed'],
            'expected_key' => 'idx_customer_appt',
        ],
        'dealership_date' => [
            'sql' => 'EXPLAIN SELECT * FROM appointments WHERE dealership_id = 1 AND scheduled_start_at >= ? AND status = ?',
            'bindings' => ['2026-01-01 00:00:00', 'confirmed'],
            'expected_key' => 'idx_dealer_date',
        ],
    ];

    public function handle(): int
    {
        $headers = ['Query', 'Index Used', 'Scan Type', 'Result'];
        $rows = [];
        $failed = false;

        foreach ($this->queries as $name => $query) {
            $result = DB::select($query['sql'], $query['bindings']);
            $row = (array) $result[0];

            $keyUsed = $row['key'] ?? 'NULL';
            $scanType = $row['type'] ?? 'unknown';
            $pass = $scanType !== 'ALL';

            if (! $pass) {
                $failed = true;
            }

            $rows[] = [
                $name,
                $keyUsed,
                $scanType,
                $pass ? '<info>PASS</info>' : '<error>FAIL (full scan)</error>',
            ];
        }

        $this->table($headers, $rows);

        if ($failed) {
            $this->error('One or more queries are performing full table scans!');

            return self::FAILURE;
        }

        $this->info('All queries use indexes.');

        return self::SUCCESS;
    }
}
