<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Order extends Model
{
    use HasFactory;

    protected $fillable = [
        'package_id',
        'user_id',
        'total_discount',
        'total_tax',
        'price',
        'final_price',
        'from',
        'to',
        'msgs',
        'status',
        'transaction_id',
        'channel',
        'is_template',
        'messenger_account_id',
        'whats_item_id',
        'instagram_item_id',
        'telegram_account_id',
        'tiktok_account_id',
    ];

    protected static function booted(): void
    {
        static::created(function (Order $order) {
            $hasActiveDates = ! empty($order->from) && ! empty($order->to);
            if ($order->status === 'approved' || $hasActiveDates) {
                $target = $order->messengerAccount ?: ($order->whatsItem ?: ($order->instagramItem ?: ($order->telegramAccount ?: $order->tiktokAccount)));

                if (! $target) {
                    if ($order->messenger_account_id) {
                        $target = $order->messengerAccount;
                    } elseif ($order->instagram_item_id) {
                        $target = $order->instagramItem;
                    } elseif ($order->whats_item_id) {
                        $target = $order->whatsItem;
                    } elseif ($order->telegram_account_id) {
                        $target = $order->telegramAccount;
                    } elseif ($order->tiktok_account_id) {
                        $target = $order->tiktokAccount;
                    } elseif ($order->channel === 'messenger') {
                        $accounts = MessengerAccount::where('user_id', $order->user_id)->get();
                        if ($accounts->count() === 1) {
                            $target = $accounts->first();
                        }
                    } elseif ($order->channel === 'instagram') {
                        $accounts = InstagramItem::where('user_id', $order->user_id)->get();
                        if ($accounts->count() === 1) {
                            $target = $accounts->first();
                        }
                    } elseif ($order->channel === 'whatsapp') {
                        $items = WhatsItem::where('user_id', $order->user_id)->get();
                        if ($items->count() === 1) {
                            $target = $items->first();
                        }
                    } elseif ($order->channel === 'telegram') {
                        $accounts = TelegramAccount::where('user_id', $order->user_id)->get();
                        if ($accounts->count() === 1) {
                            $target = $accounts->first();
                        }
                    } elseif ($order->channel === 'tiktok') {
                        $accounts = TikTokAccount::where('user_id', $order->user_id)->get();
                        if ($accounts->count() === 1) {
                            $target = $accounts->first();
                        }
                    } else {
                        $mAccounts = MessengerAccount::where('user_id', $order->user_id)->get();
                        $wItems = WhatsItem::where('user_id', $order->user_id)->get();
                        $iItems = InstagramItem::where('user_id', $order->user_id)->get();
                        $tAccounts = TelegramAccount::where('user_id', $order->user_id)->get();
                        $tkAccounts = TikTokAccount::where('user_id', $order->user_id)->get();
                        $total = $mAccounts->count() + $wItems->count() + $iItems->count() + $tAccounts->count() + $tkAccounts->count();
                        if ($total === 1) {
                            $target = $mAccounts->first() ?: ($wItems->first() ?: ($iItems->first() ?: ($tAccounts->first() ?: $tkAccounts->first())));
                        }
                    }
                }

                if ($target) {
                    $update = [];
                    $isConfirmationOrder = $order->package?->type === 'confirmation_order';

                    if ($isConfirmationOrder && $target instanceof WhatsItem) {
                        if (empty($target->order_start_date) && ! empty($order->from)) {
                            $update['order_start_date'] = $order->from;
                        }
                        if (empty($target->order_end_date) && ! empty($order->to)) {
                            $update['order_end_date'] = $order->to;
                        }
                        if ($target->order_msg <= 0 && $order->msgs > 0) {
                            $update['order_msg'] = $order->msgs;
                        }
                    } elseif ($order->is_template && $target instanceof WhatsItem) {
                        if (empty($target->t_start_date) && ! empty($order->from)) {
                            $update['t_start_date'] = $order->from;
                        }
                        if (empty($target->t_end_date) && ! empty($order->to)) {
                            $update['t_end_date'] = $order->to;
                        }
                        if ($target->t_msg_number <= 0 && $order->msgs > 0) {
                            $update['t_msg_number'] = $order->msgs;
                        }
                    } else {
                        if (empty($target->start_date) && ! empty($order->from)) {
                            $update['start_date'] = $order->from;
                        }
                        if (empty($target->end_date) && ! empty($order->to)) {
                            $update['end_date'] = $order->to;
                        }
                        if ($target->msg_number <= 0 && $order->msgs > 0) {
                            $update['msg_number'] = $order->msgs;
                        }
                    }

                    if (! empty($update)) {
                        $target->update($update);
                    }
                }
            }
        });
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'total_discount' => 'decimal:2',
            'total_tax' => 'decimal:2',
            'price' => 'decimal:2',
            'final_price' => 'decimal:2',
            'from' => 'date',
            'to' => 'date',
            'msgs' => 'integer',
            'is_template' => 'boolean',
        ];
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Relationships
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Get the package associated with this order.
     *
     * @return BelongsTo<Package, $this>
     */
    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class);
    }

    /**
     * Get the user that owns the order.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the Messenger account this order activates (null for WhatsApp orders).
     *
     * @return BelongsTo<MessengerAccount, $this>
     */
    public function messengerAccount(): BelongsTo
    {
        return $this->belongsTo(MessengerAccount::class);
    }

    /**
     * Get the WhatsApp item this order activates (null for Messenger/Instagram orders).
     *
     * @return BelongsTo<WhatsItem, $this>
     */
    public function whatsItem(): BelongsTo
    {
        return $this->belongsTo(WhatsItem::class);
    }

    /**
     * Get the Instagram item this order activates.
     *
     * @return BelongsTo<InstagramItem, $this>
     */
    public function instagramItem(): BelongsTo
    {
        return $this->belongsTo(InstagramItem::class);
    }

    /**
     * Get the Telegram account this order activates.
     *
     * @return BelongsTo<TelegramAccount, $this>
     */
    public function telegramAccount(): BelongsTo
    {
        return $this->belongsTo(TelegramAccount::class);
    }

    /**
     * Get the TikTok account this order activates.
     *
     * @return BelongsTo<TikTokAccount, $this>
     */
    public function tiktokAccount(): BelongsTo
    {
        return $this->belongsTo(TikTokAccount::class);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Scopes
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * @param  Builder<Order>  $query
     * @return Builder<Order>
     */
    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', 'pending');
    }

    /**
     * @param  Builder<Order>  $query
     * @return Builder<Order>
     */
    public function scopeApproved(Builder $query): Builder
    {
        return $query->where('status', 'approved');
    }

    /**
     * @param  Builder<Order>  $query
     * @return Builder<Order>
     */
    public function scopeRejected(Builder $query): Builder
    {
        return $query->where('status', 'rejected');
    }

    /**
     * @param  Builder<Order>  $query
     * @return Builder<Order>
     */
    public function scopeFailed(Builder $query): Builder
    {
        return $query->whereIn('status', ['faild', 'failed']);
    }

    /**
     * @param  Builder<Order>  $query
     * @return Builder<Order>
     */
    public function scopeInstagram(Builder $query): Builder
    {
        return $query->where('channel', 'instagram');
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Helpers
    // ─────────────────────────────────────────────────────────────────────────

    public function isPending(): bool
    {
        return $this->status === 'pending';
    }

    public function isApproved(): bool
    {
        return $this->status === 'approved';
    }

    public function isRejected(): bool
    {
        return $this->status === 'rejected';
    }

    public function isFailed(): bool
    {
        return in_array($this->status, ['faild', 'failed'], true);
    }

    public function isMessenger(): bool
    {
        return $this->channel === 'messenger';
    }

    public function isWhatsApp(): bool
    {
        return $this->channel === 'whatsapp';
    }

    public function isInstagram(): bool
    {
        return $this->channel === 'instagram';
    }

    public function isTelegram(): bool
    {
        return $this->channel === 'telegram';
    }

    public function isTikTok(): bool
    {
        return $this->channel === 'tiktok';
    }
}
