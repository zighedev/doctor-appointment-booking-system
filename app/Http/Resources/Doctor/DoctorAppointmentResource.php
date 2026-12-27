<?php

namespace App\Http\Resources\Doctor;

use App\Http\Resources\User\UserSummaryResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DoctorAppointmentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'bio' => $this->bio,
            'years_of_experience' => $this->years_of_experience,

            'user' => new UserSummaryResource($this->whenLoaded('user')),
        ];
    }
}
