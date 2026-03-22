<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Technician extends Model
{
    use HasUuid;

    protected $fillable = [
        'uuid',
        'user_id',
        'dealership_id',
        'first_name',
        'last_name',
        'email',
        'status',
    ];

    protected $hidden = [
        'id',
        'user_id',
        'dealership_id',
    ];

    public function dealership(): BelongsTo
    {
        return $this->belongsTo(Dealership::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function specializations(): BelongsToMany
    {
        return $this->belongsToMany(
            ServiceType::class,
            'technician_specializations',
            'technician_id',
            'service_type_id'
        );
    }

    public function appointments(): HasMany
    {
        return $this->hasMany(Appointment::class);
    }

    public function scopeActive($query)
    {
        return $query->where('status', 'active');
    }

    public function getFullNameAttribute(): string
    {
        return "{$this->first_name} {$this->last_name}";
    }

    public function isQualifiedFor(int $serviceTypeId): bool
    {
        return $this->specializations()
            ->where('service_type_id', $serviceTypeId)
            ->exists();
    }
}
