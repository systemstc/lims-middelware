<?php

namespace App\Jobs;

use App\Models\SwiftBeHeader;
use App\Models\SwiftBeItem;
use App\Services\Lims\LimsIntegrationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;

class ProcessBeIngestionJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public string $requestId;
    public int $beCount;
    public array $beDetails;

    public function __construct(string $requestId, int $beCount, array $beDetails)
    {
        $this->requestId = $requestId;
        $this->beCount = $beCount;
        $this->beDetails = $beDetails;
    }

    public function handle(LimsIntegrationService $limsService): void
    {
        Log::info("ProcessBeIngestionJob: Processing Request {$this->requestId} with {$this->beCount} BE records");

        $records = $this->beDetails['allBeData'] ?? $this->beDetails['beDetails'] ?? $this->beDetails;
        if (!is_array($records) || isset($records['boeNo']) || isset($records['beMast'])) {
            $records = [$records];
        }

        $generatedArns = [];

        foreach ($records as $be) {
            if (!is_array($be)) continue;

            // Support official ICEGATE nested structure (beMast[0], beItem) as well as flat structure
            $mast = isset($be['beMast'][0]) && is_array($be['beMast'][0]) ? $be['beMast'][0] : $be;

            $boeNo = $mast['boeNo'] ?? $mast['beNo'] ?? null;
            $rawBoeDate = $mast['boeDate'] ?? $mast['beDate'] ?? date('Y-m-d');
            if (preg_match('/^(\d{2})(\d{2})(\d{4})$/', (string) $rawBoeDate, $m)) {
                $boeDate = "{$m[3]}-{$m[2]}-{$m[1]}";
            } else {
                $boeDate = date('Y-m-d', strtotime((string) $rawBoeDate));
            }
            $siteId = $mast['siteId'] ?? $mast['customSite'] ?? $mast['chaCode'] ?? config('swift.default_site_id', 'INMAA1');
            $uniqueId = $mast['uniqueId'] ?? null;

            if (!$boeNo) continue;

            DB::transaction(function () use ($boeNo, $boeDate, $siteId, $uniqueId, $be, $mast, $limsService, &$generatedArns) {
                $header = SwiftBeHeader::updateOrCreate(
                    [
                        'boe_no'   => (string) $boeNo,
                        'boe_date' => $boeDate,
                        'site_id'  => $siteId,
                    ],
                    [
                        'request_id'  => $this->requestId,
                        'unique_id'   => $uniqueId,
                        'be_count'    => $this->beCount,
                        'status'      => 'PROCESSED',
                        'raw_payload' => $be,
                    ]
                );

                // Process child items (beItem for ICEGATE format, or items/itemDetails)
                $items = $be['beItem'] ?? $be['items'] ?? $be['itemDetails'] ?? [
                    [
                        'itemNo'       => 1,
                        'invoiceSrNo'  => '1',
                        'cthNo'        => $mast['cthNo'] ?? $mast['cth'] ?? null,
                    ]
                ];

                foreach ($items as $itemData) {
                    $itemNo = (int) ($itemData['itemNo'] ?? $itemData['itemNumber'] ?? 1);
                    $invSr = (string) ($itemData['invoiceSrNo'] ?? $itemData['invoiceSrNumber'] ?? '1');
                    $cth = $itemData['cthNo'] ?? $itemData['cthCode'] ?? $itemData['cth'] ?? null;

                    $item = SwiftBeItem::updateOrCreate(
                        [
                            'boe_no'        => (string) $boeNo,
                            'boe_date'      => $boeDate,
                            'site_id'       => $siteId,
                            'item_no'       => $itemNo,
                            'invoice_sr_no' => $invSr,
                        ],
                        [
                            'be_header_id'  => $header->id,
                            'cth_no'        => $cth,
                            'status'        => 'PENDING_ARN',
                        ]
                    );

                    // Generate standard ARN
                    $arn = $limsService->generateArnForItem($item);

                    $generatedArns[] = [
                        'arn'       => $arn,
                        'uniqueId'  => $uniqueId ?? '',
                        'boeNo'     => (string) $boeNo,
                        'boeDate'   => date('Y-m-d', strtotime($boeDate)),
                        'invoiceNo' => $invSr,
                        'itemNo'    => $itemNo,
                        'siteId'    => $siteId,
                        'cthNo'     => $cth ?? '',
                    ];
                }

                // Sync to LIMS database
                $limsService->syncBeToLims($header);
            });
        }

        // If ARNs were generated, dispatch them immediately to SWIFT via API 2.8
        if (!empty($generatedArns)) {
            Log::info("ProcessBeIngestionJob: Dispatching " . count($generatedArns) . " ARNs to SWIFT");
            dispatch(new TransmitArnJob('arn_' . date('YmdHis'), date('Y-m-d'), $generatedArns, 'F'));
        }
    }
}
