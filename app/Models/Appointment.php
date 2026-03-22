<?php

namespace App\Models;

use App\Enums\AppointmentStatus;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Appointment extends Model
{
    use HasFactory, HasUuid, SoftDeletes;

    protected $fillable = [
        'customer_id',
        'vehicle_id',
        'dealership_id',
        'service_type_id',
        'technician_id',
        'service_bay_id',
        'scheduled_start_at',
        'scheduled_end_at',
        'status',
        'notes',
    ];

    protected $casts = [
        'status' => AppointmentStatus::class,
        'scheduled_start_at' => 'datetime',
        'scheduled_end_at' => 'datetime',
    ];

    protected $hidden = [
        'id',
        'customer_id',
        'vehicle_id',
        'dealership_id',
        'service_type_id',
        'technician_id',
        'service_bay_id',
    ];

    // Relationships
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function dealership(): BelongsTo
    {
        return $this->belongsTo(Dealership::class);
    }

    public function serviceType(): BelongsTo
    {
        return $this->belongsTo(ServiceType::class);
    }

    public function technician(): BelongsTo
    {
        return $this->belongsTo(Technician::class);
    }

    public function serviceBay(): BelongsTo
    {
        return $this->belongsTo(ServiceBay::class);
    }

    public function metadata(): HasMany
    {
        return $this->hasMany(AppointmentMetadata::class);
    }

    // Query scopes
    public function scopeForDealership($query, int $dealershipId)
    {
        return $query->where('dealership_id', $dealershipId);
    }

    public function scopeWithStatus($query, AppointmentStatus $status)
    {
        return $query->where('status', $status);
    }

    public function scopeInDateRange($query, string $startDate, string $endDate)
    {
        return $query->whereBetween('scheduled_start_at', [$startDate, $endDate]);
    }

    public function scopeNonTerminal($query)
    {
        return $query->whereIn('status', ['pending', 'confirmed', 'in_progress']);
    }
}
