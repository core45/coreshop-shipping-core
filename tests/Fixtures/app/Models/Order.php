<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\OrderStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * Test fixture: the part of the Coreshop host's order the shipping packages use. It must not
 * define shipments(): ShippingCoreServiceProvider adds that relation with resolveRelationUsing().
 *
 * @property int|null $id
 * @property int|null $user_id
 * @property string|null $uuid
 * @property bool $paid
 * @property int $total
 * @property int|null $total_in_currency
 * @property string|null $currency_code
 * @property int|null $payment_method_id
 * @property string|null $locale
 * @property OrderStatus|null $status_id
 * @property array<string, mixed>|null $data
 * @property-read User|null $user
 */
class Order extends Model
{
    use HasFactory;
    use SoftDeletes;

    public $table = 'orders';

    protected $casts = [
        'data' => 'array',
        'paid' => 'boolean',
        'is_company' => 'boolean',
        'status_id' => OrderStatus::class,
        'first_paid_at' => 'datetime',
    ];

    protected $fillable = [
        'user_id',
        'uuid',
        'paid',
        'data',
        'status_id',
        'first_name',
        'family_name',
        'contact_email',
        'is_company',
        'company_name',
        'street',
        'postal_code',
        'city',
        'shipping_street',
        'shipping_postal_code',
        'shipping_city',
        'phone',
        'notes',
        'country_id',
        'payment_method_id',
        'shipping_id',
        'shipping_country_id',
        'currency_code',
        'total_in_currency',
        'locale',
    ];

    /**
     * The host replaces the uuid with its own order number on creation.
     */
    protected static function booted(): void
    {
        static::creating(static function (Order $order): void {
            $order->uuid = now()->format('ymd').'-'.strtoupper(Str::random(3)).'-'.strtoupper(Str::random(3));
        });
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * The account's preferred language, else the language the order was placed in; null means
     * the shop default.
     */
    public function notificationLocale(): ?string
    {
        if ($preferredLocale = $this->user?->preferredLocale()) {
            return $preferredLocale;
        }

        $supportedLocales = (array) config('translatable.locales', []);

        return is_string($this->locale) && in_array($this->locale, $supportedLocales, true) ? $this->locale : null;
    }

    /**
     * @return BelongsTo<Country, $this>
     */
    public function customersCountry(): BelongsTo
    {
        return $this->belongsTo(Country::class, 'country_id');
    }

    /**
     * @return BelongsTo<Country, $this>
     */
    public function country(): BelongsTo
    {
        return $this->belongsTo(Country::class);
    }

    /**
     * @return BelongsTo<Country, $this>
     */
    public function shippingCountry(): BelongsTo
    {
        return $this->belongsTo(Country::class, 'shipping_country_id');
    }

    /**
     * @return BelongsTo<Shipping, $this>
     */
    public function shipping(): BelongsTo
    {
        return $this->belongsTo(Shipping::class);
    }

    /**
     * @return HasMany<OrderItem, $this>
     */
    public function allItems(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    /**
     * @return MorphMany<History, $this>
     */
    public function history(): MorphMany
    {
        return $this->morphMany(History::class, 'historyable');
    }
}
