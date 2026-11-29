<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'phone',
        'restuarant_name',
        'role',
        'facebook_id',
        'facebook_access_token',
        'code',
        'is_active',
        'sales_id',
        'owner_name',
        'owner_phone',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'facebook_access_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
        ];
    }

    /**
     * Get the sales representative assigned to the user.
     *
     * @return BelongsTo<Sale, $this>
     */
    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class, 'sales_id');
    }

    /**
     * Get the orders for the user.
     *
     * @return HasMany<Order, $this>
     */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /**
     * Get the sent messages records for the user.
     *
     * @return HasMany<MsgSend, $this>
     */
    public function msgSends(): HasMany
    {
        return $this->hasMany(MsgSend::class);
    }

    /**
     * Get all linked Facebook Messenger pages for this user (restaurant).
     *
     * @return HasMany<MessengerAccount, $this>
     */
    public function messengerAccounts(): HasMany
    {
        return $this->hasMany(MessengerAccount::class);
    }

    /**
     * Get all clients for this user.
     *
     * @return HasMany<Client, $this>
     */
    public function clients(): HasMany
    {
        return $this->hasMany(Client::class);
    }

    /**
     * Get all WhatsApp items (numbers) for this user (restaurant).
     *
     * @return HasMany<WhatsItem, $this>
     */
    public function whatsItems(): HasMany
    {
        return $this->hasMany(WhatsItem::class);
    }

    /**
     * Get all ecommerce orders for this user (store).
     *
     * @return HasMany<EcommerceOrder, $this>
     */
    public function ecommerceOrders(): HasMany
    {
        return $this->hasMany(EcommerceOrder::class);
    }

    /**
     * Get all Instagram items for this user (restaurant).
     *
     * @return HasMany<InstagramItem, $this>
     */
    public function instagramItems(): HasMany
    {
        return $this->hasMany(InstagramItem::class);
    }

    /**
     * Get all Telegram accounts (bots) for this user (restaurant).
     *
     * @return HasMany<TelegramAccount, $this>
     */
    public function telegramAccounts(): HasMany
    {
        return $this->hasMany(TelegramAccount::class);
    }

    /**
     * Get all TikTok accounts for this user (restaurant).
     *
     * @return HasMany<TikTokAccount, $this>
     */
    public function tiktokAccounts(): HasMany
    {
        return $this->hasMany(TikTokAccount::class);
    }

    /**
     * Get all chats for this user (restaurant).
     *
     * @return HasMany<Chat, $this>
     */
    public function chats(): HasMany
    {
        return $this->hasMany(Chat::class);
    }
}
