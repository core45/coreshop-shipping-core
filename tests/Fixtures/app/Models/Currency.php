<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Test fixture: a currency row of the Coreshop host (the host's name translation is left out:
 * the packages never read it).
 *
 * @property int $id
 * @property string $code
 * @property string|null $symbol
 * @property bool $main_currency
 * @property bool $active
 * @property float $exchange_rate
 * @property int|null $iso4217_code
 */
class Currency extends Model
{
    public $table = 'currencies';

    protected $fillable = [
        'main_currency',
        'active',
        'code',
        'symbol',
        'exchange_rate',
        'iso4217_code',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'main_currency' => 'boolean',
            'active' => 'boolean',
            'exchange_rate' => 'float',
            'iso4217_code' => 'integer',
        ];
    }

    public function isMainCurrency(): bool
    {
        return $this->main_currency;
    }
}
