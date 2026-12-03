<?php

namespace App\Console\Commands;

use App\Models\SwiftBeHeader;
use App\Models\SwiftSupportingDoc;
use App\Models\SwiftReconciliationLog;
use App\Services\Swift\SwiftDocClient;
use Illuminate\Console\Command;

class ReconcileDocsCommand extends Command
{
    protected $signature = 'swift:reconcile-docs';
    protected $description = 'Nightly cron: Reconcile documents with SWIFT (API 2.6) and request missing IRN repush (API 2.7)';

    public function handle(SwiftDocClient $docClient): int
    {
        $this->info("Running Supporting Document Reconciliation...");

        $headers = SwiftBeHeader::where('status', 'PROCESSED')->latest()->take(50)->get();

        foreach ($headers as $header) {
            $requestId = 'recon_doc_' . $header->boe_no . '_' . date('Ymd');
            $response = $docClient->reconcileDocuments(
                $requestId,
                $header->boe_no,
                $header->boe_date ? $header->boe_date->format('Y-m-d') : date('Y-m-d'),
                $header->site_id
            );

            if ($response['status'] === 200 && !empty($response['body'])) {
                $swiftIrns = $response['body']['irn'] ?? [];
                if (!is_array($swiftIrns)) $swiftIrns = [$swiftIrns];

                $localIrns = SwiftSupportingDoc::where('boe_no', $header->boe_no)->pluck('irn_num')->toArray();
                $missingIrns = array_diff($swiftIrns, $localIrns);

                if (!empty($missingIrns)) {
                    $this->warn("Found missing IRNs for BOE {$header->boe_no}: " . implode(',', $missingIrns));

                    // Request SWIFT to repush missing documents via API 2.7
                    $docClient->pushMissingDocuments(
                        $header->boe_no,
                        $header->boe_date ? $header->boe_date->format('Y-m-d') : date('Y-m-d'),
                        $header->site_id,
                        array_values($missingIrns)
                    );

                    SwiftReconciliationLog::create([
                        'entity_type'         => 'DOC',
                        'request_id'          => $requestId,
                        'transmission_date'   => now()->toDateString(),
                        'expected_count'      => count($swiftIrns),
                        'actual_count'        => count($localIrns),
                        'missing_count'       => count($missingIrns),
                        'repush_triggered'    => true,
                        'discrepancy_details' => ['boeNo' => $header->boe_no, 'missingIrns' => array_values($missingIrns)],
                    ]);
                }
            }
        }

        $this->info("Document reconciliation completed.");
        return 0;
    }
}
