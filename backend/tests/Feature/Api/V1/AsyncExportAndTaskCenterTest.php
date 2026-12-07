<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Domain\Export\AdExportDatasetBuilder;
use App\Domain\Export\AdExportWriterFactory;
use App\Domain\Tenancy\DataScopeResolver;
use App\Domain\Tenancy\TenantContext;
use App\Jobs\GenerateAdExportJob;
use App\Models\AsyncTask;
use App\Models\Scopes\TenantScope;
use App\Models\User;
use App\Support\ApiResponse;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;
use ZipArchive;

class AsyncExportAndTaskCenterTest extends TestCase
{
    use RefreshDatabase;

    private User $acmeAdmin;

    private User $acmeOperator;

    private User $acmeAnalyst;

    private User $novaAdmin;

    /**
     * @var array<int, string>
     */
    private array $tokenCache = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        app(TenantContext::class)->reset();

        $this->acmeAdmin = User::withoutGlobalScope(TenantScope::class)->where('email', 'admin@acme.test')->firstOrFail();
        $this->acmeOperator = User::withoutGlobalScope(TenantScope::class)->where('email', 'operator@acme.test')->firstOrFail();
        $this->acmeAnalyst = User::withoutGlobalScope(TenantScope::class)->where('email', 'analyst@acme.test')->firstOrFail();
        $this->novaAdmin = User::withoutGlobalScope(TenantScope::class)->where('email', 'admin@nova.test')->firstOrFail();
    }

    public function test_export_dispatches_to_exports_queue_deduplicates_idempotency_key_and_blocks_incomplete_download(): void
    {
        Queue::fake();

        $idempotencyKey = 'export-dedup-'.Str::uuid();

        $createResp = $this->postJson('/api/v1/exports', [
            'dataset' => 'campaigns',
            'format' => 'csv',
            'attribution_window' => '30d',
            'display_currency' => 'CAD',
        ], [
            ...$this->authHeaders($this->acmeOperator),
            'X-Idempotency-Key' => $idempotencyKey,
        ]);

        $createResp->assertStatus(202)
            ->assertJsonPath('code', ApiResponse::CODE_OK)
            ->assertJsonPath('data.task_type', 'export_campaigns')
            ->assertJsonPath('data.format', 'csv')
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.progress', 0);

        $taskId = (int) $createResp->json('data.id');
        $this->assertGreaterThan(0, $taskId);

        Queue::assertPushedOn(
            'exports',
            GenerateAdExportJob::class,
            static fn (GenerateAdExportJob $job): bool => $job->taskId === $taskId,
        );

        // Identical X-Idempotency-Key by same user returns existing AsyncTask without dispatching duplicate job
        $dedupResp = $this->postJson('/api/v1/exports', [
            'dataset' => 'campaigns',
            'format' => 'csv',
            'attribution_window' => '30d',
            'display_currency' => 'CAD',
        ], [
            ...$this->authHeaders($this->acmeOperator),
            'X-Idempotency-Key' => $idempotencyKey,
        ]);

        $dedupResp->assertStatus(200)
            ->assertJsonPath('code', ApiResponse::CODE_OK)
            ->assertJsonPath('data.id', $taskId);
        Queue::assertPushed(GenerateAdExportJob::class, 1);

        // Different non-admin user reusing the same X-Idempotency-Key gets 40901
        $this->postJson('/api/v1/exports', [
            'dataset' => 'campaigns',
            'format' => 'csv',
        ], [
            ...$this->authHeaders($this->acmeAnalyst),
            'X-Idempotency-Key' => $idempotencyKey,
        ])->assertStatus(409)->assertJsonPath('code', ApiResponse::CODE_CONFLICT);

        // Incomplete task cannot be downloaded -> 40901
        $this->getJson("/api/v1/tasks/{$taskId}/download", $this->authHeaders($this->acmeOperator))
            ->assertStatus(409)
            ->assertJsonPath('code', ApiResponse::CODE_CONFLICT);
    }

    public function test_csv_and_xlsx_exports_across_datasets_produce_valid_bom_headers_metrics_and_scoped_rows(): void
    {
        Storage::fake('local');
        Queue::fake();

        $datasets = [
            'campaigns' => 4,
            'keywords' => 10,
            'search_terms' => 10,
        ];

        $forbiddenAccounts = [
            'Acme Kitchen 3P',
            'Acme Pro 1P',
            'Acme Canada 3P',
            'Nova Essentials 3P',
            'Nova Mexico 3P',
        ];

        foreach ($datasets as $dataset => $expectedRows) {
            // 1. CSV export + download verification
            $csvTaskId = $this->createAndRunExportTask($this->acmeOperator, [
                'dataset' => $dataset,
                'format' => 'csv',
                'attribution_window' => '30d',
                'display_currency' => 'USD',
            ]);

            $csvTask = AsyncTask::withoutGlobalScopes()->findOrFail($csvTaskId);
            $this->assertSame('completed', $csvTask->status);
            $this->assertSame(100, (int) $csvTask->progress);
            $this->assertSame($expectedRows, (int) $csvTask->total_rows);
            $this->assertSame($expectedRows, (int) $csvTask->processed_rows);
            $this->assertGreaterThan(0, (int) $csvTask->file_size);

            $csvDownload = $this->get("/api/v1/tasks/{$csvTaskId}/download", $this->authHeaders($this->acmeOperator));
            $csvDownload->assertStatus(200);
            $this->assertStringContainsString('text/csv', (string) $csvDownload->headers->get('Content-Type'));

            $csvRaw = $csvDownload->streamedContent();
            $this->assertStringStartsWith("\xEF\xBB\xBF", $csvRaw);

            $csvRows = $this->parseCsvWithBom($csvRaw);
            $this->assertCount($expectedRows + 1, $csvRows);

            $csvHeaders = $csvRows[0];
            $this->assertContains('Advertised SKU Sales', $csvHeaders);
            $this->assertContains('Other SKU Sales', $csvHeaders);
            $this->assertContains('Total Sales', $csvHeaders);
            $this->assertContains('ROAS', $csvHeaders);
            $this->assertContains('Ad Account', $csvHeaders);

            $accountIdx = array_search('Ad Account', $csvHeaders, true);
            $advIdx = array_search('Advertised SKU Sales', $csvHeaders, true);
            $otherIdx = array_search('Other SKU Sales', $csvHeaders, true);
            $totalIdx = array_search('Total Sales', $csvHeaders, true);
            $windowIdx = array_search('Attribution Window', $csvHeaders, true);
            $currencyIdx = array_search('Display Currency', $csvHeaders, true);

            $this->assertIsInt($accountIdx);
            $this->assertIsInt($advIdx);
            $this->assertIsInt($otherIdx);
            $this->assertIsInt($totalIdx);
            $this->assertIsInt($windowIdx);
            $this->assertIsInt($currencyIdx);

            foreach (array_slice($csvRows, 1) as $row) {
                $this->assertSame('Acme Home 3P', $row[$accountIdx]);
                foreach ($forbiddenAccounts as $forbidden) {
                    $this->assertNotSame($forbidden, $row[$accountIdx]);
                }
                $this->assertSame('30D', $row[$windowIdx]);
                $this->assertSame('USD', $row[$currencyIdx]);
                $this->assertSame(
                    0,
                    bccomp((string) $row[$totalIdx], bcadd((string) $row[$advIdx], (string) $row[$otherIdx], 2), 2),
                );
            }

            // 2. XLSX export + ZipArchive + OpenSpout XLSX Reader verification
            $xlsxTaskId = $this->createAndRunExportTask($this->acmeOperator, [
                'dataset' => $dataset,
                'format' => 'xlsx',
                'attribution_window' => '14d',
                'display_currency' => 'USD',
            ]);

            $xlsxTask = AsyncTask::withoutGlobalScopes()->findOrFail($xlsxTaskId);
            $this->assertSame('completed', $xlsxTask->status);
            $this->assertSame(100, (int) $xlsxTask->progress);
            $this->assertSame($expectedRows, (int) $xlsxTask->total_rows);
            $this->assertGreaterThan(0, (int) $xlsxTask->file_size);

            $xlsxDownload = $this->get("/api/v1/tasks/{$xlsxTaskId}/download", $this->authHeaders($this->acmeOperator));
            $xlsxDownload->assertStatus(200);
            $this->assertStringContainsString(
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                (string) $xlsxDownload->headers->get('Content-Type'),
            );

            $xlsxBytes = $xlsxDownload->streamedContent();
            $storedPath = Storage::disk('local')->path((string) $xlsxTask->file_path);
            $this->assertSame($xlsxBytes, file_get_contents($storedPath));

            $tempXlsx = sys_get_temp_dir().'/export_verify_'.Str::uuid().'.xlsx';
            file_put_contents($tempXlsx, $xlsxBytes);

            try {
                $zip = new ZipArchive;
                $this->assertTrue($zip->open($tempXlsx) === true);
                $this->assertNotFalse($zip->locateName('xl/worksheets/sheet1.xml'));
                $this->assertNotFalse($zip->locateName('[Content_Types].xml'));
                $zip->close();

                $reader = new XlsxReader;
                $reader->open($tempXlsx);
                $xlsxRows = [];
                foreach ($reader->getSheetIterator() as $sheet) {
                    foreach ($sheet->getRowIterator() as $row) {
                        $xlsxRows[] = $row->toArray();
                    }
                    break;
                }
                $reader->close();

                $this->assertCount($expectedRows + 1, $xlsxRows);
                $xlsxHeaders = array_map(static fn (mixed $v): string => (string) $v, $xlsxRows[0]);
                $this->assertContains('Advertised SKU Sales', $xlsxHeaders);
                $this->assertContains('Other SKU Sales', $xlsxHeaders);
                $this->assertContains('Total Sales', $xlsxHeaders);
                $this->assertContains('ROAS', $xlsxHeaders);

                $xlsxAccountIdx = array_search('Ad Account', $xlsxHeaders, true);
                $this->assertIsInt($xlsxAccountIdx);
                foreach (array_slice($xlsxRows, 1) as $row) {
                    $this->assertSame('Acme Home 3P', (string) ($row[$xlsxAccountIdx] ?? ''));
                }
            } finally {
                @unlink($tempXlsx);
            }
        }

        // Analyst export includes US stores (WM-ACC-1001..1003 = 9 campaigns) and never CA/Nova
        $analystTaskId = $this->createAndRunExportTask($this->acmeAnalyst, [
            'dataset' => 'campaigns',
            'format' => 'csv',
            'attribution_window' => '14d',
            'display_currency' => 'USD',
        ]);
        $analystCsv = $this->get("/api/v1/tasks/{$analystTaskId}/download", $this->authHeaders($this->acmeAnalyst))
            ->assertStatus(200)
            ->streamedContent();
        $analystRows = $this->parseCsvWithBom($analystCsv);
        $this->assertCount(10, $analystRows);
        $analystAccountIdx = array_search('Ad Account', $analystRows[0], true);
        $this->assertIsInt($analystAccountIdx);
        $exportedAccounts = array_values(array_unique(array_map(
            static fn (array $r): string => (string) ($r[$analystAccountIdx] ?? ''),
            array_slice($analystRows, 1),
        )));
        $this->assertEqualsCanonicalizing(['Acme Home 3P', 'Acme Kitchen 3P', 'Acme Pro 1P'], $exportedAccounts);
        $this->assertNotContains('Acme Canada 3P', $exportedAccounts);
    }

    public function test_tasks_endpoints_enforce_tenant_isolation_owner_or_admin_checks_and_incomplete_40901(): void
    {
        Storage::fake('local');
        Queue::fake();

        $opTaskId = $this->createAndRunExportTask($this->acmeOperator, ['dataset' => 'campaigns', 'format' => 'csv']);
        $analystTaskId = $this->createAndRunExportTask($this->acmeAnalyst, ['dataset' => 'campaigns', 'format' => 'csv']);
        $novaTaskId = $this->createAndRunExportTask($this->novaAdmin, ['dataset' => 'campaigns', 'format' => 'csv']);

        // Pending/running task triggers 40901 on download
        $pendingResp = $this->postJson('/api/v1/exports', ['dataset' => 'keywords', 'format' => 'xlsx'], $this->authHeaders($this->acmeOperator))
            ->assertStatus(202);
        $pendingTaskId = (int) $pendingResp->json('data.id');
        $this->getJson("/api/v1/tasks/{$pendingTaskId}/download", $this->authHeaders($this->acmeOperator))
            ->assertStatus(409)
            ->assertJsonPath('code', ApiResponse::CODE_CONFLICT);

        // Operator lists ONLY own tasks (opTask + pendingTask = 2, never analystTask or novaTask)
        $opList = $this->getJson('/api/v1/tasks', $this->authHeaders($this->acmeOperator))->assertStatus(200);
        $opListIds = collect((array) $opList->json('data.items'))->pluck('id')->all();
        $this->assertEqualsCanonicalizing([$opTaskId, $pendingTaskId], $opListIds);

        // Owner can view & download own task
        $this->getJson("/api/v1/tasks/{$opTaskId}", $this->authHeaders($this->acmeOperator))->assertStatus(200)->assertJsonPath('data.id', $opTaskId);
        $this->get("/api/v1/tasks/{$opTaskId}/download", $this->authHeaders($this->acmeOperator))->assertStatus(200);

        // Non-owner non-admin receives 40301
        $this->getJson("/api/v1/tasks/{$analystTaskId}", $this->authHeaders($this->acmeOperator))->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);
        $this->getJson("/api/v1/tasks/{$analystTaskId}/download", $this->authHeaders($this->acmeOperator))->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);

        $this->getJson("/api/v1/tasks/{$opTaskId}", $this->authHeaders($this->acmeAnalyst))->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);
        $this->getJson("/api/v1/tasks/{$opTaskId}/download", $this->authHeaders($this->acmeAnalyst))->assertStatus(403)->assertJsonPath('code', ApiResponse::CODE_FORBIDDEN);

        // Tenant admin sees & downloads ALL Acme tenant tasks (3), never Nova task
        $adminList = $this->getJson('/api/v1/tasks', $this->authHeaders($this->acmeAdmin))->assertStatus(200);
        $adminListIds = collect((array) $adminList->json('data.items'))->pluck('id')->all();
        $this->assertEqualsCanonicalizing([$opTaskId, $pendingTaskId, $analystTaskId], $adminListIds);
        $this->assertNotContains($novaTaskId, $adminListIds);

        $this->getJson("/api/v1/tasks/{$opTaskId}", $this->authHeaders($this->acmeAdmin))->assertStatus(200);
        $this->get("/api/v1/tasks/{$opTaskId}/download", $this->authHeaders($this->acmeAdmin))->assertStatus(200);
        $this->getJson("/api/v1/tasks/{$analystTaskId}", $this->authHeaders($this->acmeAdmin))->assertStatus(200);
        $this->get("/api/v1/tasks/{$analystTaskId}/download", $this->authHeaders($this->acmeAdmin))->assertStatus(200);

        // Cross-tenant task access returns 40401 for both Acme admin and Acme operator
        foreach ([$this->acmeAdmin, $this->acmeOperator] as $acmeUser) {
            $this->getJson("/api/v1/tasks/{$novaTaskId}", $this->authHeaders($acmeUser))->assertStatus(404)->assertJsonPath('code', ApiResponse::CODE_NOT_FOUND);
            $this->getJson("/api/v1/tasks/{$novaTaskId}/download", $this->authHeaders($acmeUser))->assertStatus(404)->assertJsonPath('code', ApiResponse::CODE_NOT_FOUND);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function createAndRunExportTask(User $user, array $payload): int
    {
        $resp = $this->postJson('/api/v1/exports', $payload, [
            ...$this->authHeaders($user),
            'X-Idempotency-Key' => 'export-'.Str::uuid(),
        ]);
        $resp->assertStatus(202);
        $taskId = (int) $resp->json('data.id');

        (new GenerateAdExportJob($taskId))->handle(
            app(TenantContext::class),
            app(DataScopeResolver::class),
            app(AdExportDatasetBuilder::class),
            app(AdExportWriterFactory::class),
        );

        return $taskId;
    }

    /**
     * @return list<list<string>>
     */
    private function parseCsvWithBom(string $raw): array
    {
        $withoutBom = str_starts_with($raw, "\xEF\xBB\xBF") ? substr($raw, 3) : $raw;
        $lines = preg_split("/\r\n|\n|\r/", trim($withoutBom));
        if (! is_array($lines)) {
            return [];
        }

        $rows = [];
        foreach ($lines as $line) {
            if ($line === '') {
                continue;
            }
            $parsed = str_getcsv($line);
            $rows[] = array_map(static fn (mixed $v): string => (string) ($v ?? ''), $parsed);
        }

        return $rows;
    }

    /**
     * @return array<string, string>
     */
    private function authHeaders(User $user): array
    {
        app('auth')->forgetGuards();

        if (! isset($this->tokenCache[(int) $user->id])) {
            $this->tokenCache[(int) $user->id] = $user->createToken('async-export-task-test')->plainTextToken;
        }

        return [
            'Authorization' => 'Bearer '.$this->tokenCache[(int) $user->id],
        ];
    }
}
