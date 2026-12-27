<?php

namespace App\Http\Resources\Patient;

use App\Http\Resources\User\UserSummaryResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PatientAppointmentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,

            'user' => new UserSummaryResource($this->whenLoaded('user')),
        ];
    }
}
