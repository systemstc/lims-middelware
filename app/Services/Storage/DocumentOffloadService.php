<?php

namespace App\Services\Storage;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;

class DocumentOffloadService
{
    protected string $disk;
    protected string $basePath;

    public function __construct()
    {
        $this->disk = config('swift.documents.disk', 'local');
        $this->basePath = config('swift.documents.path', 'swift_docs');
    }

    /**
     * Decode a base64 byte array string and write directly to disk.
     * Returns relative storage path, file size in bytes, and sha256 checksum.
     */
    public function storeBase64Document(string $base64Payload, string $irnNum, string $docType): array
    {
        // Strip data URI scheme prefix if present
        $cleanBase64 = preg_replace('#^data:[\w/\-+.]+;base64,#i', '', $base64Payload);
        $cleanBase64 = str_replace(["\r", "\n", " "], '', $cleanBase64);

        $binary = base64_decode($cleanBase64, true);

        if ($binary === false) {
            throw new InvalidArgumentException("Failed to decode base64 document byte array for IRN: {$irnNum}");
        }

        $checksum = hash('sha256', $binary);
        $fileSize = strlen($binary);
        $dateFolder = date('Y/m/d');
        $safeDocType = Str::slug($docType ?: 'doc');
        $fileName = "{$irnNum}_{$safeDocType}_" . Str::random(8) . ".pdf";
        $filePath = "{$this->basePath}/{$dateFolder}/{$fileName}";

        Storage::disk($this->disk)->put($filePath, $binary);

        return [
            'file_path'       => $filePath,
            'checksum_sha256' => $checksum,
            'file_size_bytes' => $fileSize,
        ];
    }

    /**
     * Read a stored document file and return its base64 encoded byte array string.
     */
    public function getDocumentAsBase64(?string $filePath): ?string
    {
        if (!$filePath || !Storage::disk($this->disk)->exists($filePath)) {
            return null;
        }

        $binary = Storage::disk($this->disk)->get($filePath);
        return base64_encode($binary);
    }
}
