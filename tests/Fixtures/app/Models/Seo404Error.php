<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Test fixture: the Coreshop host's 404 log. Standalone nothing writes it; tests assert that a
 * package response never lands in it.
 */
class Seo404Error extends Model
{
    protected $table = 'seo_404_errors';

    protected $guarded = [];
}
