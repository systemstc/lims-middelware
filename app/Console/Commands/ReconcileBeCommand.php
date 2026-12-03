<?php

namespace App\Console\Commands;

use App\Models\SwiftBeHeader;
use App\Models\SwiftReconciliationLog;
use App\Services\Swift\SwiftBeClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class ReconcileBeCommand extends Command
{
    protected $signature = 'swift:reconcile-be {--date= : Transmission date in YYYY-MM-DD}';
    protected $description = 'Nightly cron: Reconcile BE records with SWIFT (API 2.3) and request repush for missing BEs (API 2.4)';

    public function handle(SwiftBeClient $beClient): int
    {
        $date = $this->option('date') ?: now()->subDay()->toDateString();
        $requestId = 'recon_be_' . date('Ymd_His');

        $this->info("Running BE Reconciliation for date: {$date}");

        $response = $beClient->reconcileBe($requestId, $date);

        if ($response['status'] !== 200 || empty($response['body'])) {
            $this->error("Failed to fetch reconciliation records from SWIFT");
            return 1;
        }

        $data = $response['body'];
        $swiftBeList = $data['boeNo'] ?? $data['List BE number'] ?? [];
        if (!is_array($swiftBeList)) {
            $swiftBeList = [$swiftBeList];
        }

        $missingBes = [];
        foreach ($swiftBeList as $beItem) {
            $boeNo = is_array($beItem) ? ($beItem['boeNo'] ?? null) : $beItem;
            if (!$boeNo) continue;

            $exists = SwiftBeHeader::where('boe_no', (string) $boeNo)->exists();
            if (!$exists) {
                $missingBes[] = $beItem;
            }
        }

        $this->info("Found " . count($missingBes) . " missing BE records locally.");

        // Automatically trigger repush via API 2.4
        $repushTriggered = false;
        foreach ($missingBes as $missing) {
            if (is_array($missing)) {
                $beClient->pushMissingBe(
                    $missing['uniqueId'] ?? '',
                    (string) ($missing['boeNo'] ?? ''),
                    $missing['boeDate'] ?? $date,
                    $missing['siteId'] ?? config('swift.default_site_id', 'INMAA1')
                );
                $repushTriggered = true;
            }
        }

        SwiftReconciliationLog::create([
            'entity_type'         => 'BE',
            'request_id'          => $requestId,
            'transmission_date'   => $date,
            'expected_count'      => count($swiftBeList),
            'actual_count'        => count($swiftBeList) - count($missingBes),
            'missing_count'       => count($missingBes),
            'repush_triggered'    => $repushTriggered,
            'discrepancy_details' => $missingBes,
        ]);

        $this->info("BE Reconciliation finished successfully.");
        return 0;
    }
}
