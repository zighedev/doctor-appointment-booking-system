<?php

namespace App\Http\Resources\Appointment;

use App\Http\Resources\User\UserSummaryResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AppointmentReschedulingResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,

            'old_slot' => $this->whenLoaded('oldSlot', fn () => [
                'date' => $this->oldSlot->slot_date?->toDateString(),
                'start_time' => $this->oldSlot->start_time,
                'end_time' => $this->oldSlot->end_time,
            ]),

            'new_slot' => $this->whenLoaded('newSlot', fn () => [
                'date' => $this->newSlot->slot_date?->toDateString(),
                'start_time' => $this->newSlot->start_time,
                'end_time' => $this->newSlot->end_time,
            ]),

            'changed_by' => new UserSummaryResource($this->whenLoaded('changedBy')),

            'reason' => $this->reason,
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
