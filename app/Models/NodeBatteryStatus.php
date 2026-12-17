<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'room_id',
    'valid',
    'millivolts',
    'percent',
    'received_at',
    'is_low_latched',
    'battery_warning_sent',
    'battery_low_sent',
    'warning_notified_at',
    'low_notified_at',
    'last_recovery_at',
])]
class NodeBatteryStatus extends Model
{
    use HasFactory;

    protected $primaryKey = 'room_id';
    public $incrementing = false;

    /**
     * The attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'room_id'              => 'integer',
            'valid'                => 'boolean',
            'millivolts'           => 'integer',
            'percent'              => 'integer',
            'received_at'          => 'datetime',
            'is_low_latched'       => 'boolean',
            'battery_warning_sent' => 'boolean',
            'battery_low_sent'     => 'boolean',
            'warning_notified_at'  => 'datetime',
            'low_notified_at'      => 'datetime',
            'last_recovery_at'     => 'datetime',
        ];
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class);
    }

    /**
     * Rearm siklus notifikasi dan bersihkan latch low saat baterai pulih (>= 3700 mV).
     */
    public function rearmCycle(?Carbon $at = null): void
    {
        $this->is_low_latched = false;
        $this->battery_warning_sent = false;
        $this->battery_low_sent = false;
        $this->warning_notified_at = null;
        $this->low_notified_at = null;
        $this->last_recovery_at = $at ?? Carbon::now('UTC');
        $this->save();
    }
}
