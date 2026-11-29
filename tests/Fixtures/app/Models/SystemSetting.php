<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Test fixture: a key/value row of the Coreshop host's system settings.
 *
 * @property int $id
 * @property string|null $name
 * @property string $key
 * @property string|null $value
 * @property string|null $description
 */
class SystemSetting extends Model
{
    public $table = 'system_settings';

    protected $fillable = [
        'name',
        'key',
        'value',
        'description',
    ];
}
