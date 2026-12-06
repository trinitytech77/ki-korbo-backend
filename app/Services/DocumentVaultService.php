<?php

namespace App\Services;

use App\Models\Document;
use App\Models\DocumentAccessLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DocumentVaultService
{
    /**
     * Default private storage disk for the document vault.
     */
    public function vaultDisk(): string
    {
        return (string) config('filesystems.vault_disk', 'local');
    }

    /**
     * Resolve the storage disk where a given document resides.
     */
    public function diskFor(Document $document): string
    {
        return $document->disk ?: $this->vaultDisk();
    }

    /**
     * Store an uploaded document securely in private storage with an unpredictable filename.
     *
     * @return array{disk: string, storage_path: string, file_name: string, mime_type: string, file_size: int}
     */
    public function storeFile(UploadedFile $file, int|string $userId, ?int $taskId = null): array
    {
        $disk = $this->vaultDisk();
        $extension = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'bin');
        $storedName = Str::uuid()->toString() . '.' . $extension;
        $directory = $taskId ? "vault/tasks/{$taskId}" : "vault/users/{$userId}";

        $path = Storage::disk($disk)->putFileAs($directory, $file, $storedName, [
            'visibility' => 'private',
        ]);

        if ($path === false) {
            throw new \RuntimeException('ডকুমেন্ট ফাইলটি নিরাপদ ভল্টে সংরক্ষণ করা যায়নি।');
        }

        return [
            'disk'         => $disk,
            'storage_path' => $path,
            'file_name'    => $file->getClientOriginalName(),
            'mime_type'    => $file->getClientMimeType() ?: ($file->getMimeType() ?: 'application/octet-stream'),
            'file_size'    => (int) $file->getSize(),
        ];
    }

    /**
     * Generate a short-lived signed URL for viewing or downloading a private document.
     */
    public function generateSignedUrl(
        Document $document,
        ?User $viewer = null,
        int $ttlMinutes = 15,
        bool $download = false
    ): string {
        $disk = $this->diskFor($document);
        $expiresAt = now()->addMinutes($ttlMinutes);

        if (config("filesystems.disks.{$disk}.driver") === 's3') {
            $options = $download
                ? ['ResponseContentDisposition' => 'attachment; filename="' . addslashes($document->file_name) . '"']
                : [];

            return Storage::disk($disk)->temporaryUrl($document->storage_path, $expiresAt, $options);
        }

        return URL::temporarySignedRoute('documents.stream', $expiresAt, [
            'document' => $document->id,
            'uid'      => $viewer?->id ?? $document->user_id,
            'download' => $download ? 1 : 0,
        ]);
    }

    /**
     * Stream a document file securely from private storage.
     */
    public function streamFile(Document $document, bool $download = false): StreamedResponse
    {
        $disk = $this->diskFor($document);

        if (!Storage::disk($disk)->exists($document->storage_path)) {
            abort(404, 'ডকুমেন্ট ফাইলটি ভল্টে পাওয়া যায়নি।');
        }

        $disposition = $download ? 'attachment' : 'inline';

        return Storage::disk($disk)->response(
            $document->storage_path,
            $document->file_name,
            [
                'Content-Type'           => $document->mime_type ?: 'application/octet-stream',
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control'          => 'private, no-store, max-age=0',
            ],
            $disposition
        );
    }

    /**
     * Record a document lifecycle or access event in document_access_logs.
     */
    public function logAccess(
        Document $document,
        int|string $userId,
        string $action,
        ?Request $request = null
    ): DocumentAccessLog {
        return $document->accessLogs()->create([
            'user_id'    => $userId,
            'action'     => $action,
            'ip_address' => $request?->ip(),
            'user_agent' => $request?->userAgent() ? Str::limit($request->userAgent(), 512, '') : null,
        ]);
    }

    /**
     * Delete the physical file from private storage if present.
     */
    public function deleteFile(Document $document): void
    {
        $disk = $this->diskFor($document);

        if ($document->storage_path && Storage::disk($disk)->exists($document->storage_path)) {
            Storage::disk($disk)->delete($document->storage_path);
        }
    }
}
