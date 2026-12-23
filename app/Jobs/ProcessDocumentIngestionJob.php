<?php

namespace App\Jobs;

use App\Models\SwiftSupportingDoc;
use App\Services\Storage\DocumentOffloadService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class ProcessDocumentIngestionJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public string $requestId;
    public array $allSuppDocs;

    public function __construct(string $requestId, array $allSuppDocs)
    {
        $this->requestId = $requestId;
        $this->allSuppDocs = $allSuppDocs;
    }

    public function handle(DocumentOffloadService $storageService): void
    {
        Log::info("ProcessDocumentIngestionJob: Processing " . count($this->allSuppDocs) . " documents for Request {$this->requestId}");

        foreach ($this->allSuppDocs as $doc) {
            if (!is_array($doc)) continue;

            $boeNo = (string) ($doc['boeNo'] ?? $doc['beNo'] ?? '');
            $rawDate = $doc['boeDate'] ?? $doc['beDate'] ?? date('Y-m-d');
            $boeDate = date('Y-m-d', strtotime((string) $rawDate)) ?: date('Y-m-d');
            $irnNum = (string) ($doc['irnNum'] ?? '');
            $rawDoc = $doc['documents'] ?? null;
            $cusSite = $doc['cusSite'] ?? $doc['customSite'] ?? config('swift.default_site_id', 'INMAA1');
            $docType = $doc['docType'] ?? 'supporting_doc';
            $docName = $doc['docName'] ?? 'Customs Document';

            if (empty($boeNo) || empty($irnNum) || empty($rawDoc)) {
                Log::warning("Skipping incomplete document entry: boeNo={$boeNo}, irn={$irnNum}");
                continue;
            }

            try {
                // Decode base64 and write directly to disk to avoid memory exhaustion
                $stored = $storageService->storeBase64Document($rawDoc, $irnNum, $docType);

                SwiftSupportingDoc::updateOrCreate(
                    [
                        'boe_no'   => $boeNo,
                        'boe_date' => $boeDate,
                        'site_id'  => $cusSite,
                        'irn_num'  => $irnNum,
                    ],
                    [
                        'request_id'      => $this->requestId,
                        'doc_type'        => $docType,
                        'doc_name'        => $docName,
                        'file_path'       => $stored['file_path'],
                        'checksum_sha256' => $stored['checksum_sha256'],
                        'file_size_bytes' => $stored['file_size_bytes'],
                    ]
                );

                Log::info("Successfully stored document IRN {$irnNum} for BOE {$boeNo} at {$stored['file_path']}");
            } catch (Throwable $e) {
                Log::error("Failed to offload document IRN {$irnNum}: " . $e->getMessage());
            }
        }
    }
}
