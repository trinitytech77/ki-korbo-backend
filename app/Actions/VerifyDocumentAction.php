<?php

namespace App\Actions;

use App\Models\Document;
use App\Models\User;
use App\Services\DocumentVaultService;
use Illuminate\Http\Request;

class VerifyDocumentAction
{
    public function __construct(
        protected DocumentVaultService $vaultService
    ) {}

    /**
     * Mark a document as verified or unverified by staff and record an audit log entry.
     */
    public function execute(
        Document $document,
        bool $isVerified,
        User $actor,
        ?Request $request = null
    ): Document {
        $document->is_verified = $isVerified;
        $document->save();

        $this->vaultService->logAccess(
            $document,
            $actor->id,
            $isVerified ? 'VERIFIED' : 'UNVERIFIED',
            $request
        );

        return $document->load('owner:id,name,role');
    }
}
