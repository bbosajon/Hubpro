<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

class DeliveryOption extends Model
{
    protected $fillable = [
        'name',
        'description',
        'cost',
        'processing_hours',
        'duration_days',
        'cutoff_time',
        'status',
        'sort_order',
    ];

    protected $casts = [
        'cost'             => 'float',
        'processing_hours' => 'integer',
        'duration_days'    => 'integer',
        'sort_order'       => 'integer',
        'status'           => 'boolean',
    ];

    /**
     * Calculate the estimated arrival datetime for an order placed right now.
     *
     * Logic:
     *  - If the current time is before cutoff_time, processing starts today;
     *    otherwise it starts tomorrow.
     *  - Add processing_hours on top of the start-of-processing timestamp.
     *  - Then add duration_days calendar days.
     */
    public function estimatedArrival(?Carbon $placedAt = null): Carbon
    {
        $now = $placedAt ?? Carbon::now();

        // Parse the cutoff time for today
        [$cutHour, $cutMin] = explode(':', substr($this->cutoff_time, 0, 5));
        $cutoff = $now->copy()->setTime((int) $cutHour, (int) $cutMin, 0);

        // If we're past the cutoff, processing starts at the same clock time tomorrow
        $processingStart = $now->gt($cutoff)
            ? $cutoff->copy()->addDay()
            : $now->copy();

        return $processingStart
            ->addHours($this->processing_hours)
            ->addDays($this->duration_days);
    }

    /**
     * How many seconds remain until the cutoff time today.
     * Returns 0 if the cutoff has already passed.
     */
    public function secondsUntilCutoff(): int
    {
        $now = Carbon::now();
        [$cutHour, $cutMin] = explode(':', substr($this->cutoff_time, 0, 5));
        $cutoff = $now->copy()->setTime((int) $cutHour, (int) $cutMin, 0);

        return max(0, (int) $now->diffInSeconds($cutoff, false));
    }

    public function scopeActive($query)
    {
        return $query->where('status', true)->orderBy('sort_order')->orderBy('id');
    }
}
