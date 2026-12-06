<?php

namespace App\Http\Resources;

use App\Services\DocumentVaultService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DocumentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $vaultService = app(DocumentVaultService::class);

        return [
            'id'            => $this->id,
            'task_id'       => $this->task_id,
            'document_type' => $this->document_type,
            'file_name'     => $this->file_name,
            'mime_type'     => $this->mime_type,
            'file_size'     => $this->file_size,
            'is_verified'   => (bool) $this->is_verified,
            'expiry_date'   => $this->expiry_date?->toDateString(),
            'url'           => $vaultService->generateSignedUrl($this->resource, $request->user()),
            'uploaded_by'   => $this->whenLoaded('owner', function () {
                return $this->owner ? [
                    'id'   => $this->owner->id,
                    'name' => $this->owner->name,
                    'role' => $this->owner->role,
                ] : null;
            }),
            'uploaded_at'   => $this->created_at?->toIso8601String(),
            'updated_at'    => $this->updated_at?->toIso8601String(),
        ];
    }
}
