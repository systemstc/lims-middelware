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

                $boeYear = date('Y', strtotime($boeDate));
                $beGeneratedArns = [];

                DB::transaction(function () use ($requestId, $beCount, $boeNo, $boeDate, $boeYear, $siteId, $uniqueId, $be, $mast, $limsService, &$beGeneratedArns) {
                    $existingHeader = SwiftBeHeader::where('boe_no', $boeNo)
                        ->where('site_id', $siteId)
                        ->whereYear('boe_date', $boeYear)
                        ->first();

                    if ($existingHeader) {
                        $existingDate = date('Y-m-d', strtotime((string) $existingHeader->boe_date));
                        if ($existingDate !== $boeDate) {
                            throw new \RuntimeException(
                                "BOE identity conflict: BOE {$boeNo} at site {$siteId} already exists with boe_date {$existingDate}, received {$boeDate}"
                            );
                        }

                        if (!empty($existingHeader->unique_id) && !empty($uniqueId) && $existingHeader->unique_id !== $uniqueId) {
                            throw new \RuntimeException(
                                "BOE unique_id conflict: BOE {$boeNo} already exists with unique_id {$existingHeader->unique_id}, received {$uniqueId}"
                            );
                        }

                        $header = $existingHeader;
                    } else {
                        $header = SwiftBeHeader::create([
                            'boe_no'      => $boeNo,
                            'boe_date'    => $boeDate,
                            'site_id'     => $siteId,
                            'request_id'  => $requestId,
                            'unique_id'   => $uniqueId,
                            'be_count'    => $beCount,
                            'status'      => 'PROCESSED',
                            'raw_payload' => $be,
                        ]);
                    }

                    if (array_key_exists('beItem', $be)) {
                        $items = $be['beItem'];
                    } elseif (array_key_exists('items', $be)) {
                        $items = $be['items'];
                    } elseif (array_key_exists('itemDetails', $be)) {
                        $items = $be['itemDetails'];
                    } else {
                        $items = [
                            [
                                'itemNo'      => 1,
                                'invoiceSrNo' => '1',
                                'cthNo'       => $mast['cthNo'] ?? $mast['cth'] ?? null,
                            ],
                        ];
                    }

                    if (!is_array($items) || count($items) === 0) {
                        throw new \RuntimeException("Validation failed: beItem array cannot be empty for BOE {$boeNo}");
                    }

                    $seenItemKeys = [];

                    foreach ($items as $itemData) {
                        if (!is_array($itemData)) {
                            throw new \RuntimeException("Validation failed: invalid item entry for BOE {$boeNo}");
                        }

                        $rawItemNo = $itemData['itemNo'] ?? $itemData['itemNumber'] ?? null;
                        $rawInvSr = $itemData['invoiceSrNo'] ?? $itemData['invoiceSrNumber'] ?? null;

                        $itemNoStr = is_scalar($rawItemNo) ? trim((string) $rawItemNo) : '';
                        if ($itemNoStr === '' || !ctype_digit($itemNoStr) || (int) $itemNoStr <= 0) {
                            throw new \RuntimeException("Validation failed: invalid or missing itemNo for BOE {$boeNo}");
                        }
                        $itemNo = (int) $itemNoStr;

                        $invSrStr = is_scalar($rawInvSr) ? trim((string) $rawInvSr) : '';
                        $invSrClean = preg_replace('/[^A-Za-z0-9]/', '', $invSrStr);
                        if ($invSrStr === '' || $invSrClean === '') {
                            throw new \RuntimeException("Validation failed: invalid or missing invoiceSrNo for BOE {$boeNo}");
                        }
                        $invSr = $invSrStr;

                        $itemKey = "{$itemNo}::{$invSrClean}";
                        if (isset($seenItemKeys[$itemKey])) {
                            throw new \RuntimeException("Validation failed: duplicate itemNo {$itemNo} and invoiceSrNo {$invSr} in BOE {$boeNo}");
                        }
                        $seenItemKeys[$itemKey] = true;

                        $cth = $itemData['cthNo'] ?? $itemData['cthCode'] ?? $itemData['cth'] ?? null;

                        $item = SwiftBeItem::firstOrCreate(
                            [
                                'be_header_id'  => $header->id,
                                'item_no'       => $itemNo,
                                'invoice_sr_no' => $invSr,
                            ],
                            [
                                'boe_no'   => $boeNo,
                                'boe_date' => $boeDate,
                                'site_id'  => $siteId,
                                'cth_no'   => $cth,
                            ]
                        );

                        $arn = $limsService->generateArnForItem($item);

                        if ($item->status !== 'ARN_PUSHED') {
                            $beGeneratedArns[$arn] = [
                                'arn'       => $arn,
                                'uniqueId'  => $header->unique_id ?? $uniqueId ?? '',
                                'boeNo'     => $boeNo,
                                'boeDate'   => date('Y-m-d', strtotime($boeDate)),
                                'invoiceNo' => $invSr,
                                'itemNo'    => $itemNo,
                                'siteId'    => $siteId,
                                'cthNo'     => $cth ?? '',
                            ];
                        }
                    }

                    $limsService->syncBeToLims($header);
                });

                foreach ($beGeneratedArns as $arnKey => $arnEntry) {
                    $generatedArns[$arnKey] = $arnEntry;
                }

                $successBoes[] = $boeNo;
            } catch (Throwable $e) {
                $failureBoes[] = $boeNo;
                Log::error("BE ingestion failed for BOE {$boeNo}: " . $e->getMessage(), [
                    'requestId' => $requestId,
                    'boeNo'     => $boeNo,
                ]);
            }
        }

        $arnPayload = array_values($generatedArns);

        if (!empty($arnPayload)) {
            Log::info("ProcessBeIngestionJob: Dispatching " . count($arnPayload) . " ARNs to SWIFT", [
                'requestId' => $requestId,
            ]);
            dispatch(new TransmitArnJob('arn_' . date('YmdHis'), date('Y-m-d'), $arnPayload, 'F'));
        }

        return [
            'numberOfBeRecords' => $processedCount,
            'successBoes'       => array_values(array_unique($successBoes)),
            'failureBoes'       => array_values(array_unique($failureBoes)),
            'generatedArns'     => $arnPayload,
        ];
    }
}
