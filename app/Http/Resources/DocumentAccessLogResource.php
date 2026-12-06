<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DocumentAccessLogResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'          => $this->id,
            'action'      => $this->action,
            'ip_address'  => $this->ip_address,
            'user_agent'  => $this->user_agent,
            'accessed_by' => $this->whenLoaded('user', function () {
                return $this->user ? [
                    'id'   => $this->user->id,
                    'name' => $this->user->name,
                    'role' => $this->user->role,
                ] : null;
            }),
            'accessed_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
