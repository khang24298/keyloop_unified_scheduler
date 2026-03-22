<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AvailabilitySlotResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'slot_start' => $this['slot_start'],
            'slot_end' => $this['slot_end'],
            'available_technicians_count' => $this['available_technicians_count'],
            'available_bays_count' => $this['available_bays_count'],
        ];
    }
}
