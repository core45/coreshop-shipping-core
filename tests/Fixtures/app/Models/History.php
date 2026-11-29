<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Test fixture: the Coreshop host's history log (order events).
 */
class History extends Model
{
    protected $table = 'history';

    protected $fillable = [
        'event',
        'details',
        'user_id',
        'data',
        'client_notified',
    ];

    /**
     * @return MorphTo<Model, $this>
     */
    public function historyable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
