<?php

namespace App\Actions;

use App\Models\Document;
use App\Services\DocumentVaultService;

class DeleteDocumentAction
{
    public function __construct(
        protected DocumentVaultService $vaultService
    ) {}

    /**
     * Permanently delete a document file from private storage and remove its database record.
     */
    public function execute(Document $document): void
    {
        $this->vaultService->deleteFile($document);
        $document->delete();
    }
}
