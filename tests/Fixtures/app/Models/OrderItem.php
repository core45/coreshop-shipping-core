<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Test fixture: an order line of the Coreshop host.
 *
 * @property int|null $id
 * @property int $order_id
 * @property bool $is_reward
 * @property bool $is_virtual
 * @property string|null $itemable_type
 * @property int|null $itemable_id
 * @property string|null $item_name
 * @property string|null $currency
 * @property int $quantity
 * @property int $unit_price
 * @property float|null $tax
 * @property-read int $gross_price
 */
class OrderItem extends Model
{
    protected $casts = [
        'is_reward' => 'boolean',
        'is_virtual' => 'boolean',
        'features' => 'array',
    ];

    /**
     * @return MorphTo<Model, $this>
     */
    public function itemable(): MorphTo
    {
        return $this->morphTo();
    }

    public function getGrossPriceAttribute(): int
    {
        return (int) round($this->unit_price * (1 + ($this->tax / 100)));
    }
}
