<?php

namespace App\Models;

use App\Services\MetaWhatsAppService;
use App\trait\SyncsChannelProducts;
use Database\Factories\WhatsItemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

class WhatsItem extends Model
{
    /** @use HasFactory<WhatsItemFactory> */
    use HasFactory;

    use SyncsChannelProducts;

    protected $fillable = [
        'user_id',
        'phone',
        'phone_number_id',
        'waba_id',
        'customer_waba_id',
        'access_token',
        'token_type',
        'phone_status',
        'phone_verified_at',
        'android_link',
        'ios_link',
        'website_url',
        'api_link',
        'login_link',
        'user_name',
        'password',
        'products_link',
        'product_link',
        'user_data',
        'msg_number',
        't_msg_number',
        'order_msg',
        'ai_context',
        'ai_file',
        'start_date',
        'end_date',
        't_start_date',
        't_end_date',
        'order_start_date',
        'order_end_date',
        'order_confirmation_enabled',
        'ecommerce_platform',
        'store_webhook_token',
        'shopify_access_token',
        'custom_api_key',
        'api_confirm_url',
        'api_reject_url',
        'api_edit_url',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'access_token',
        'user_data',
        'shopify_access_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'user_data' => 'array',
            'phone_verified_at' => 'datetime',
            'msg_number' => 'integer',
            't_msg_number' => 'integer',
            'order_msg' => 'integer',
            'start_date' => 'date',
            'end_date' => 'date',
            't_start_date' => 'date',
            't_end_date' => 'date',
            'order_start_date' => 'date',
            'order_end_date' => 'date',
            'order_confirmation_enabled' => 'boolean',
        ];
    }

    /**
     * Check whether this WhatsApp item is active.
     */
    public function isActive(): bool
    {
        return $this->phone_status === 'active';
    }

    /**
     * Check whether this WhatsApp item is verified.
     */
    public function isVerified(): bool
    {
        return in_array($this->phone_status, ['verified', 'active'], true);
    }

    /**
     * Get the restaurant (user) that owns this WhatsApp item.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the orders linked to this WhatsApp item.
     *
     * @return HasMany<Order, $this>
     */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /**
     * Get the sent messages linked to this WhatsApp item.
     *
     * @return HasMany<MsgSend, $this>
     */
    public function msgSends(): HasMany
    {
        return $this->hasMany(MsgSend::class);
    }

    /**
     * Get the chats linked to this WhatsApp item.
     *
     * @return HasMany<Chat, $this>
     */
    public function chats(): HasMany
    {
        return $this->hasMany(Chat::class, 'whats_item_id');
    }

    /**
     * Get ecommerce orders linked to this WhatsApp item.
     *
     * @return HasMany<EcommerceOrder, $this>
     */
    public function ecommerceOrders(): HasMany
    {
        return $this->hasMany(EcommerceOrder::class);
    }

    /**
     * Get or generate the unique webhook URL for WooCommerce/Shopify orders.
     */
    public function getStoreWebhookUrl(): string
    {
        if (empty($this->store_webhook_token)) {
            $token = bin2hex(random_bytes(16));
            $this->update(['store_webhook_token' => $token]);
        }

        return url("/api/webhooks/store/{$this->store_webhook_token}");
    }

    /**
     * Get or generate the unique API Key for custom external platforms.
     */
    public function getApiKey(): string
    {
        if (! empty($this->custom_api_key)) {
            return $this->custom_api_key;
        }

        if (empty($this->store_webhook_token)) {
            $token = bin2hex(random_bytes(16));
            $this->update(['store_webhook_token' => $token]);
        }

        return $this->store_webhook_token;
    }

    /**
     * Get the daily tokens consumed by this WhatsApp item.
     *
     * @return HasMany<DailyToken, $this>
     */
    public function dailyTokens(): HasMany
    {
        return $this->hasMany(DailyToken::class, 'whats_item_id');
    }

    /**
     * Get active subscription details and available message count for this WhatsApp item.
     *
     * @return array{subscription_status: bool, available_msgs: int, start_date: ?string, end_date: ?string, total_msgs: int, used_msgs: int}
     */
    public function getSubscriptionInfo(): array
    {
        $today = Carbon::today()->toDateString();
        $isSubscribed = $this->hasActiveSubscription();

        if (! empty($this->start_date) && ! empty($this->end_date)) {
            return [
                'subscription_status' => $isSubscribed,
                'available_msgs' => max(0, (int) $this->msg_number),
                'start_date' => $this->start_date?->toDateString(),
                'end_date' => $this->end_date?->toDateString(),
                'total_msgs' => max(0, (int) $this->msg_number),
                'used_msgs' => 0,
            ];
        }

        $order = $this->orders()
            ->where('from', '<=', $today)
            ->where('to', '>=', $today)
            ->where(function ($q) {
                $q->where('status', 'approved')
                    ->orWhere(fn ($sq) => $sq->whereNotNull('from')->whereNotNull('to'));
            })
            ->latest('id')
            ->first();

        if (! $order && $this->user_id) {
            $hasMultipleAccounts = WhatsItem::where('user_id', $this->user_id)->count() > 1;
            if (! $hasMultipleAccounts) {
                $order = Order::where('user_id', $this->user_id)
                    ->whereNull('whats_item_id')
                    ->where('from', '<=', $today)
                    ->where('to', '>=', $today)
                    ->where(function ($q) {
                        $q->where('channel', 'whatsapp')
                            ->orWhereNull('channel')
                            ->orWhereHas('package', fn ($pq) => $pq->whereIn('type', ['whats', 'all']));
                    })
                    ->latest('id')
                    ->first();
            }
        }

        $available = $order ? ((int) $this->msg_number > 0 ? (int) $this->msg_number : (int) $order->msgs) : 0;

        return [
            'subscription_status' => $isSubscribed,
            'available_msgs' => max(0, $available),
            'start_date' => $order?->from ? Carbon::parse($order->from)->toDateString() : null,
            'end_date' => $order?->to ? Carbon::parse($order->to)->toDateString() : null,
            'total_msgs' => max(0, $available),
            'used_msgs' => 0,
        ];
    }

    /**
     * Check whether this WhatsApp item has an active order confirmation package.
     */
    public function hasActiveOrderConfirmationPackage(): bool
    {
        if (! in_array($this->phone_status, ['verified', 'active'], true)) {
            return false;
        }

        $today = Carbon::today()->toDateString();

        if (! empty($this->order_start_date) && ! empty($this->order_end_date)) {
            $isWithinDates = $this->order_start_date->toDateString() <= $today
                && $this->order_end_date->toDateString() >= $today;

            return $isWithinDates && ((int) $this->order_msg > 0);
        }

        return false;
    }

    /**
     * Check whether this WhatsApp item has an active template subscription.
     */
    public function hasActiveTemplatePackage(): bool
    {
        $today = Carbon::today()->toDateString();

        if (! empty($this->t_start_date) && ! empty($this->t_end_date)) {
            $isWithinDates = $this->t_start_date->toDateString() <= $today
                && $this->t_end_date->toDateString() >= $today;

            return $isWithinDates && ((int) $this->t_msg_number > 0);
        }

        return false;
    }

    /**
     * Check whether this WhatsApp item has an active subscription with remaining messages.
     */
    public function hasActiveSubscription(): bool
    {
        if (! in_array($this->phone_status, ['verified', 'active'], true)) {
            return false;
        }

        $today = Carbon::today()->toDateString();

        if (! empty($this->start_date) && ! empty($this->end_date)) {
            $isWithinDates = $this->start_date->toDateString() <= $today
                && $this->end_date->toDateString() >= $today;

            return $isWithinDates && ((int) $this->msg_number > 0);
        }

        $order = $this->orders()
            ->where('from', '<=', $today)
            ->where('to', '>=', $today)
            ->where(function ($q) {
                $q->where('status', 'approved')
                    ->orWhere(fn ($sq) => $sq->whereNotNull('from')->whereNotNull('to'));
            })
            ->latest('id')
            ->first();

        if (! $order && $this->user_id) {
            $hasMultipleAccounts = WhatsItem::where('user_id', $this->user_id)->count() > 1;
            if (! $hasMultipleAccounts) {
                $order = Order::where('user_id', $this->user_id)
                    ->whereNull('whats_item_id')
                    ->where('from', '<=', $today)
                    ->where('to', '>=', $today)
                    ->where(function ($q) {
                        $q->where('channel', 'whatsapp')
                            ->orWhereNull('channel')
                            ->orWhereHas('package', fn ($pq) => $pq->whereIn('type', ['whats', 'all']));
                    })
                    ->latest('id')
                    ->first();
            }
        }

        if ($order) {
            $available = (int) $this->msg_number > 0 ? (int) $this->msg_number : (int) $order->msgs;
            if ($available > 0) {
                if ($this->msg_number <= 0 || empty($this->start_date) || empty($this->end_date)) {
                    $this->update([
                        'start_date' => $this->start_date ?: $order->from,
                        'end_date' => $this->end_date ?: $order->to,
                        'msg_number' => (int) $this->msg_number > 0 ? $this->msg_number : $order->msgs,
                    ]);
                }

                return true;
            }
        }

        return false;
    }

    /**
     * Get profile picture URL from Meta WhatsApp Business Cloud API (cached).
     */
    public function getProfilePictureUrl(): ?string
    {
        if (empty($this->phone_number_id)) {
            return null;
        }

        return Cache::remember("whats_item_avatar_{$this->id}_{$this->phone_number_id}", now()->addHours(6), function () {
            /** @var MetaWhatsAppService $metaService */
            $metaService = app(MetaWhatsAppService::class);

            return $metaService->getBusinessProfilePicture($this->phone_number_id, $this->access_token);
        });
    }
}
