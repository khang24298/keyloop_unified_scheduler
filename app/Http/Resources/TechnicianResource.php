<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TechnicianResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'uuid'            => $this->uuid,
            'first_name'      => $this->first_name,
            'last_name'       => $this->last_name,
            'full_name'       => $this->full_name,
            'email'           => $this->email,
            'status'          => $this->status,
            'dealership'      => $this->whenLoaded('dealership', fn () => [
                'uuid' => $this->dealership->uuid,
                'name' => $this->dealership->name,
            ]),
            'specializations' => $this->whenLoaded('specializations', fn () =>
                $this->specializations->map(fn ($s) => [
                    'uuid' => $s->uuid,
                    'name' => $s->name,
                ])
            ),
            'created_at'      => $this->created_at?->toIso8601String(),
        ];
    }
}
