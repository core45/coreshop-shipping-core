<?php

declare(strict_types=1);

namespace App\Models;

use Astrotomic\Translatable\Contracts\Translatable as TranslatableContract;
use Astrotomic\Translatable\Translatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Test fixture: a shipping method row of the Coreshop host (name and description are
 * translated with astrotomic/laravel-translatable, as in the host).
 *
 * @property int $id
 * @property bool $active
 * @property int $price
 * @property float $tax
 * @property string|null $handler
 * @property string|null $name
 * @property string|null $description
 */
class Shipping extends Model implements TranslatableContract
{
    use HasFactory;
    use Translatable;

    public $table = 'shippings';

    /** @var list<string> */
    public $translatedAttributes = [
        'name',
        'description',
    ];

    protected $casts = [
        'active' => 'boolean',
        'free_shipping_active' => 'boolean',
        'shipping_separate' => 'boolean',
        'calculate_weight_coefficient' => 'boolean',
    ];

    protected $fillable = [
        'active',
        'price',
        'tax',
        'shipping_separate',
        'notes',
        'free_shipping_active',
        'free_shipping_from',
        'calculate_weight_coefficient',
        'bulk_capacity',
        'handler',
    ];

    /**
     * @param  Builder<Shipping>  $query
     * @return Builder<Shipping>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('active', true);
    }
}
