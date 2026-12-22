<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ClinicStaff extends Model
{
    use HasFactory;


    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

   

    // Relationships

    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }


     // Local Scopes
        
    public function scopeActive(Builder $query): Builder
    {
        $query->where('is_active', true);
    }

}
