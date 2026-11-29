<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Test fixture: the product dimensions and weight the InPost parcel template selector reads, and
 * the weight coefficient the host's bulk package count uses.
 *
 * @property int $id
 * @property string|null $name
 * @property int|null $width_mm
 * @property int|null $height_mm
 * @property int|null $depth_mm
 * @property int|null $unit_weight_g
 * @property int $weight_coefficient
 */
class Product extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'width_mm',
        'height_mm',
        'depth_mm',
        'unit_weight_g',
        'weight_coefficient',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'width_mm' => 'integer',
            'height_mm' => 'integer',
            'depth_mm' => 'integer',
            'unit_weight_g' => 'integer',
            'weight_coefficient' => 'integer',
        ];
    }
}
