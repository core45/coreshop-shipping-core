<?php

declare(strict_types=1);

namespace Core45\Shipping\Models;

use App\Models\Order;
use Carbon\CarbonInterface;
use Core45\Shipping\Contracts\Capabilities\TracksShipments;
use Core45\Shipping\Contracts\ShippingHandler;
use Core45\Shipping\Database\Factories\ShipmentFactory;
use Core45\Shipping\Enums\ShipmentStatus;
use Core45\Shipping\ShippingHandlerRegistry;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A parcel registered (or being registered) with a carrier for one order line.
 *
 * order_id is NULL once its order was force-deleted: the row stays as the carrier audit trail.
 *
 * The order gets a `shipments` relation from ShippingCoreServiceProvider
 * (Order::resolveRelationUsing), so the host model needs no edit.
 *
 * @property int $id
 * @property int|null $order_id
 * @property string $handler
 * @property string|null $line_key
 * @property string|null $external_id
 * @property string|null $tracking_number
 * @property ShipmentStatus $status
 * @property string|null $carrier_status
 * @property array<string, mixed>|null $parcel
 * @property int|null $cod_amount
 * @property int|null $insurance_amount
 * @property string $currency
 * @property string|null $reference
 * @property string|null $target_point_code
 * @property bool $is_return
 * @property array<string, mixed>|null $meta
 * @property string|null $error
 * @property string|null $note
 * @property string|null $active_key
 * @property CarbonInterface|null $confirmed_at
 * @property CarbonInterface|null $delivered_at
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read Order|null $order
 */
final class Shipment extends Model
{
    /** @use HasFactory<ShipmentFactory> */
    use HasFactory;

    protected $table = 'shipments';

    /** @var list<string> */
    protected $fillable = [
        'order_id',
        'handler',
        'line_key',
        'external_id',
        'tracking_number',
        'status',
        'carrier_status',
        'parcel',
        'cod_amount',
        'insurance_amount',
        'currency',
        'reference',
        'target_point_code',
        'is_return',
        'meta',
        'error',
        'note',
        'confirmed_at',
        'delivered_at',
    ];

    /** @var array<string, mixed> */
    protected $attributes = [
        'status' => 'created',
        'is_return' => false,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ShipmentStatus::class,
            'parcel' => 'array',
            'meta' => 'array',
            'is_return' => 'boolean',
            'cod_amount' => 'integer',
            'insurance_amount' => 'integer',
            'confirmed_at' => 'datetime',
            'delivered_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        self::saving(static function (self $shipment): void {
            $shipment->active_key = $shipment->computeActiveKey();
        });
    }

    /**
     * The value of the unique active_key column: set while this is an active outbound
     * shipment of an order, NULL otherwise (a unique index ignores NULLs on MySQL and SQLite
     * alike). A shipment whose order was deleted occupies no line.
     */
    public function computeActiveKey(): ?string
    {
        if ($this->order_id === null || $this->is_return || !$this->status->isActive()) {
            return null;
        }

        return $this->order_id.':'.($this->line_key ?? '');
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * @return HasMany<ShipmentEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(ShipmentEvent::class);
    }

    /**
     * The registered handler for this shipment, or null when its package is gone.
     */
    public function shippingHandler(): ?ShippingHandler
    {
        return app(ShippingHandlerRegistry::class)->get($this->handler);
    }

    /**
     * The customer's tracking link: meta['tracking_url'] when the handler stored one, else the
     * handler's tracking page.
     */
    public function trackingUrl(): ?string
    {
        $stored = $this->meta['tracking_url'] ?? null;

        if (is_string($stored) && $stored !== '') {
            return $stored;
        }

        $handler = $this->shippingHandler();

        return $handler instanceof TracksShipments ? $handler->trackingUrl($this) : null;
    }

    /**
     * @return Factory<self>
     */
    protected static function newFactory(): Factory
    {
        return ShipmentFactory::new();
    }
}
