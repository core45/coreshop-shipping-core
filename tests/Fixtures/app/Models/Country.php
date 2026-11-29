<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Test fixture: a country row of the Coreshop host (the host translates the name; a plain
 * column is enough here).
 *
 * @property int $id
 * @property bool $active
 * @property string $short_code
 * @property string|null $iso3
 * @property int|null $phone_prefix
 * @property string|null $name
 */
class Country extends Model
{
    use HasFactory;

    public $table = 'countries';

    protected $fillable = [
        'active',
        'short_code',
        'iso3',
        'phone_prefix',
        'name',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'active' => 'boolean',
        ];
    }
}
