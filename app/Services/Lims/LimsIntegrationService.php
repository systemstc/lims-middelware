<?php

namespace App\Services\Lims;

use App\Models\SwiftBeHeader;
use App\Models\SwiftBeItem;
use App\Models\SwiftPayment;
use App\Models\SwiftQueryReply;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Throwable;

class LimsIntegrationService
{
    protected string $limsApiBase;
    protected string $limsSecret;

    public function __construct()
    {
        $this->limsApiBase = config('services.lims.base_url', 'http://localhost/lims/api');
        $this->limsSecret = config('services.lims.secret', 'tc_lims_secret_key_2026');
    }

    /**
     * Generate standard compliant Application Reference Number (ARN) for a BE Item tuple.
     * Unique key: BE Number + BE Date + Custom Site + Invoice Sr No + Item No + CTH No.
     */
    public function generateArnForItem(SwiftBeItem $item): string
    {
        if (!empty($item->arn)) {
            return $item->arn;
        }

        $year = date('Y', strtotime($item->boe_date));
        $site = preg_replace('/[^A-Za-z0-9]/', '', $item->site_id);
        $boeNo = preg_replace('/[^0-9]/', '', $item->boe_no);
        $itemNo = str_pad($item->item_no, 3, '0', STR_PAD_LEFT);
        $invSr = preg_replace('/[^A-Za-z0-9]/', '', $item->invoice_sr_no);

        // Standard TC ARN structure: TC{YYYY}{SITE}{BOENO}I{ITEMNO}V{INVSR}
        $arn = "TC{$year}{$site}{$boeNo}I{$itemNo}V{$invSr}";

        if (SwiftBeItem::where('arn', $arn)->where('id', '!=', $item->id)->exists()) {
            throw new \RuntimeException("ARN collision detected for {$arn}");
        }

        $item->update([
            'arn'      => $arn,
            'arn_flag' => $item->arn_flag ?: 'F',
            'status'   => 'ARN_GENERATED',
        ]);

        return $arn;
    }

    /**
     * Notify internal LIMS about newly ingested BE line items.
     * Can interact via direct DB connection to LIMS or REST webhook.
     */
    public function syncBeToLims(SwiftBeHeader $header): void
    {
        try {
            // Attempt direct DB sync if mysql_lims is configured
            if (config('database.connections.mysql_lims')) {
                foreach ($header->items as $item) {
                    if (!empty($item->lims_sample_id)) {
                        continue;
                    }

                    $arn = $item->arn ?: $this->generateArnForItem($item);

                    $existingSampleId = DB::connection('mysql_lims')
                        ->table('tr04_sample_registrations')
                        ->where('tr04_sample_source', 'CUSTOMS_SWIFT')
                        ->where('tr04_remarks', 'like', "%SWIFT ARN: {$arn}%")
                        ->value('id');

                    if ($existingSampleId) {
                        $item->update([
                            'lims_sample_id' => $existingSampleId,
                            'status'         => $item->status === 'ARN_PUSHED' ? 'ARN_PUSHED' : 'SYNCED_TO_LIMS',
                        ]);
                        continue;
                    }

                    // Insert sample booking in LIMS tr04_sample_registrations
                    $sampleId = DB::connection('mysql_lims')->table('tr04_sample_registrations')->insertGetId([
                        'tr04_sample_source' => 'CUSTOMS_SWIFT',
                        'tr04_sample_name'   => "BE {$item->boe_no} - Item {$item->item_no} (CTH: {$item->cth_no})",
                        'tr04_status'        => 'BOOKED',
                        'tr04_remarks'       => "SWIFT ARN: {$arn} | Site: {$item->site_id}",
                        'created_at'         => now(),
                        'updated_at'         => now(),
                    ]);

                    $item->update([
                        'lims_sample_id' => $sampleId,
                        'status'         => $item->status === 'ARN_PUSHED' ? 'ARN_PUSHED' : 'SYNCED_TO_LIMS',
                    ]);
                }
                return;
            }
        } catch (Throwable $e) {
            Log::warning("Direct LIMS DB insertion not active, falling back to HTTP: " . $e->getMessage());
        }

        // HTTP fallback to LIMS API webhook
        try {
            Http::timeout(10)
                ->withHeaders(['X-LIMS-KEY' => $this->limsSecret])
                ->post("{$this->limsApiBase}/v1/swift/be-ingested", [
                    'header' => $header->toArray(),
                    'items'  => $header->items->toArray(),
                ]);
        } catch (Throwable $e) {
            Log::error("Failed to notify LIMS via HTTP: " . $e->getMessage());
        }
    }

    /**
     * Notify LIMS that user/trader has replied to an officer query with clarification/documents.
     */
    public function syncQueryReplyToLims(SwiftQueryReply $reply): void
    {
        Log::info("Forwarding Query Reply to LIMS for Query Identifier: {$reply->query_identifier}");

        try {
            Http::timeout(10)
                ->withHeaders(['X-LIMS-KEY' => $this->limsSecret])
                ->post("{$this->limsApiBase}/v1/swift/query-reply", $reply->toArray());
        } catch (Throwable $e) {
            Log::error("Failed to forward query reply to LIMS: " . $e->getMessage());
        }
    }

    /**
     * Notify LIMS that payment has been received via SWIFT PayU aggregator.
     */
    public function syncPaymentToLims(SwiftPayment $payment): void
    {
        Log::info("Synchronizing confirmed payment to LIMS for ARN: {$payment->arn}");

        try {
            Http::timeout(10)
                ->withHeaders(['X-LIMS-KEY' => $this->limsSecret])
                ->post("{$this->limsApiBase}/v1/swift/payment-success", $payment->toArray());
        } catch (Throwable $e) {
            Log::error("Failed to sync payment to LIMS: " . $e->getMessage());
        }
    }
}
