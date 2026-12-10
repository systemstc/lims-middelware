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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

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
        self::processRecords($this->requestId, $this->beCount, $this->beDetails, $limsService);
    }

    /**
     * Process BE records per-BE in isolated transactions and return truthful outcomes.
     *
     * @return array{numberOfBeRecords:int,successBoes:array<int,string>,failureBoes:array<int,string>,generatedArns:array<int,array<string,mixed>>}
     */
    public static function processRecords(
        string $requestId,
        int $beCount,
        array $beDetails,
        LimsIntegrationService $limsService
    ): array {
        $records = $beDetails['allBeData'] ?? $beDetails['beDetails'] ?? $beDetails;
        if (!is_array($records) || isset($records['boeNo']) || isset($records['beMast'])) {
            $records = [$records];
        }

        $successBoes = [];
        $failureBoes = [];
        $generatedArns = [];
        $processedCount = 0;

        foreach ($records as $be) {
            if (!is_array($be)) {
                continue;
            }
            $processedCount++;

            $mast = isset($be['beMast'][0]) && is_array($be['beMast'][0]) ? $be['beMast'][0] : $be;
            $boeNo = isset($mast['boeNo']) ? (string) $mast['boeNo'] : (isset($mast['beNo']) ? (string) $mast['beNo'] : '');

            if ($boeNo === '') {
                $failureBoes[] = 'UNKNOWN';
                Log::warning("BE ingestion skipped: missing boeNo", ['requestId' => $requestId]);
                continue;
            }

            try {
                $rawBoeDate = $mast['boeDate'] ?? $mast['beDate'] ?? date('Y-m-d');
                if (preg_match('/^(\d{2})(\d{2})(\d{4})$/', (string) $rawBoeDate, $m)) {
                    $boeDate = "{$m[3]}-{$m[2]}-{$m[1]}";
                } else {
                    $boeDate = date('Y-m-d', strtotime((string) $rawBoeDate));
                }

                $siteId = $mast['siteId'] ?? $mast['customSite'] ?? $mast['chaCode'] ?? config('swift.default_site_id', 'INMAA1');
                $uniqueId = $mast['uniqueId'] ?? null;

                DB::transaction(function () use ($requestId, $beCount, $boeNo, $boeDate, $siteId, $uniqueId, $be, $mast, $limsService, &$generatedArns) {
                    $header = SwiftBeHeader::updateOrCreate(
                        [
                            'boe_no'   => $boeNo,
                            'boe_date' => $boeDate,
                            'site_id'  => $siteId,
                        ],
                        [
                            'request_id'  => $requestId,
                            'unique_id'   => $uniqueId,
                            'be_count'    => $beCount,
                            'status'      => 'PROCESSED',
                            'raw_payload' => $be,
                        ]
                    );

                    $items = $be['beItem'] ?? $be['items'] ?? $be['itemDetails'] ?? [
                        [
                            'itemNo'      => 1,
                            'invoiceSrNo' => '1',
                            'cthNo'       => $mast['cthNo'] ?? $mast['cth'] ?? null,
                        ],
                    ];

                    foreach ($items as $itemData) {
                        if (!is_array($itemData)) {
                            continue;
                        }
                        $itemNo = (int) ($itemData['itemNo'] ?? $itemData['itemNumber'] ?? 1);
                        $invSr = (string) ($itemData['invoiceSrNo'] ?? $itemData['invoiceSrNumber'] ?? '1');
                        $cth = $itemData['cthNo'] ?? $itemData['cthCode'] ?? $itemData['cth'] ?? null;

                        $item = SwiftBeItem::updateOrCreate(
                            [
                                'boe_no'        => $boeNo,
                                'boe_date'      => $boeDate,
                                'site_id'       => $siteId,
                                'item_no'       => $itemNo,
                                'invoice_sr_no' => $invSr,
                            ],
                            [
                                'be_header_id' => $header->id,
                                'cth_no'       => $cth,
                            ]
                        );

                        $arn = $limsService->generateArnForItem($item);

                        $generatedArns[] = [
                            'arn'       => $arn,
                            'uniqueId'  => $uniqueId ?? '',
                            'boeNo'     => $boeNo,
                            'boeDate'   => date('Y-m-d', strtotime($boeDate)),
                            'invoiceNo' => $invSr,
                            'itemNo'    => $itemNo,
                            'siteId'    => $siteId,
                            'cthNo'     => $cth ?? '',
                        ];
                    }

                    $limsService->syncBeToLims($header);
                });

                $successBoes[] = $boeNo;
            } catch (Throwable $e) {
                $failureBoes[] = $boeNo;
                Log::error("BE ingestion failed for BOE {$boeNo}: " . $e->getMessage(), [
                    'requestId' => $requestId,
                    'boeNo'     => $boeNo,
                ]);
            }
        }

        if (!empty($generatedArns)) {
            Log::info("ProcessBeIngestionJob: Dispatching " . count($generatedArns) . " ARNs to SWIFT", [
                'requestId' => $requestId,
            ]);
            dispatch(new TransmitArnJob('arn_' . date('YmdHis'), date('Y-m-d'), $generatedArns, 'F'));
        }

        return [
            'numberOfBeRecords' => $processedCount,
            'successBoes'       => array_values(array_unique($successBoes)),
            'failureBoes'       => array_values(array_unique($failureBoes)),
            'generatedArns'     => $generatedArns,
        ];
    }
}
