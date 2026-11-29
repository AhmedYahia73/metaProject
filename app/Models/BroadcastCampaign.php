<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BroadcastCampaign extends Model
{
    use HasFactory;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'whats_item_id',
        'message',
        'total_clients',
        'status',
        'started_at',
        'completed_at',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'total_clients' => 'integer',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    /**
     * Get the user that owns the campaign.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the WhatsApp item used for the campaign.
     *
     * @return BelongsTo<WhatsItem, $this>
     */
    public function whatsItem(): BelongsTo
    {
        return $this->belongsTo(WhatsItem::class);
    }

    /**
     * Get all recipients in this campaign.
     *
     * @return HasMany<BroadcastCampaignRecipient, $this>
     */
    public function recipients(): HasMany
    {
        return $this->hasMany(BroadcastCampaignRecipient::class, 'campaign_id');
    }

    /**
     * Get only failed recipients in this campaign.
     *
     * @return HasMany<BroadcastCampaignRecipient, $this>
     */
    public function failedRecipients(): HasMany
    {
        return $this->hasMany(BroadcastCampaignRecipient::class, 'campaign_id')
            ->where('status', 'failed');
    }
}
