<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AppointmentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'uuid' => $this->uuid,
            'status' => $this->status->value,
            'scheduled_start_at' => $this->scheduled_start_at?->toIso8601String(),
            'scheduled_end_at' => $this->scheduled_end_at?->toIso8601String(),
            'notes' => $this->notes,
            'customer' => new CustomerResource($this->whenLoaded('customer')),
            'vehicle' => new VehicleResource($this->whenLoaded('vehicle')),
            'service_type' => $this->whenLoaded('serviceType', fn () => [
                'uuid' => $this->serviceType->uuid,
                'name' => $this->serviceType->name,
                'duration_minutes' => $this->serviceType->estimated_duration_minutes,
            ]),
            'technician' => $this->whenLoaded('technician', fn () => [
                'uuid' => $this->technician->uuid,
                'full_name' => $this->technician->full_name,
            ]),
            'service_bay' => $this->whenLoaded('serviceBay', fn () => [
                'uuid' => $this->serviceBay->uuid,
                'name' => $this->serviceBay->name,
            ]),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
