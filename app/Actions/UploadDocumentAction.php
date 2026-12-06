<?php

namespace App\Actions;

use App\Models\Document;
use App\Models\Task;
use App\Models\User;
use App\Services\DocumentVaultService;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

class UploadDocumentAction
{
    public function __construct(
        protected DocumentVaultService $vaultService
    ) {}

    /**
     * Store a document inside the private vault and record an UPLOADED audit entry.
     */
    public function execute(
        User $uploader,
        UploadedFile $file,
        string $documentType,
        ?Task $task = null,
        ?string $expiryDate = null,
        ?Request $request = null
    ): Document {
        $stored = $this->vaultService->storeFile($file, $uploader->id, $task?->id);

        $document = Document::create([
            'user_id'       => $uploader->id,
            'task_id'       => $task?->id,
            'document_type' => $documentType,
            'file_name'     => $stored['file_name'],
            'storage_path'  => $stored['storage_path'],
            'disk'          => $stored['disk'],
            'mime_type'     => $stored['mime_type'],
            'file_size'     => $stored['file_size'],
            'is_verified'   => false,
            'expiry_date'   => $expiryDate,
        ]);

        $this->vaultService->logAccess($document, $uploader->id, 'UPLOADED', $request);

        return $document->load('owner:id,name,role');
    }
}
