<?php

namespace App\Models;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Vehicle extends Model
{
    use HasFactory, HasUuid, SoftDeletes;

    protected $fillable = [
        'uuid',
        'customer_id',
        'vin',
        'make',
        'model',
        'year',
        'license_plate',
    ];

    protected $hidden = [
        'id',
        'customer_id',
    ];

    protected $casts = [
        'year' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(function (Vehicle $vehicle) {
            if ($vehicle->vin) {
                $vehicle->vin = strtoupper($vehicle->vin);
            }
        });
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function appointments(): HasMany
    {
        return $this->hasMany(Appointment::class);
    }
}
