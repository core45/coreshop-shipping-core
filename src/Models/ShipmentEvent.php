<?php

declare(strict_types=1);

namespace Core45\Shipping\Models;

use Carbon\CarbonInterface;
use Core45\Shipping\Database\Factories\ShipmentEventFactory;
use Core45\Shipping\Enums\ShipmentStatus;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One carrier status report. Unique on (shipment_id, carrier_status, occurred_at).
 *
 * @property int $id
 * @property int $shipment_id
 * @property string $carrier_status
 * @property ShipmentStatus|null $status
 * @property CarbonInterface $occurred_at
 * @property array<string, mixed>|null $payload
 * @property bool $is_local
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read Shipment|null $shipment
 */
final class ShipmentEvent extends Model
{
    /** @use HasFactory<ShipmentEventFactory> */
    use HasFactory;

    protected $table = 'shipment_events';

    /** @var list<string> */
    protected $fillable = [
        'shipment_id',
        'carrier_status',
        'status',
        'occurred_at',
        'payload',
        'is_local',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ShipmentStatus::class,
            'occurred_at' => 'datetime',
            'payload' => 'array',
            'is_local' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Shipment, $this>
     */
    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }

    /**
     * @return Factory<self>
     */
    protected static function newFactory(): Factory
    {
        return ShipmentEventFactory::new();
    }
}
