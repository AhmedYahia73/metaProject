<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class CampaignStatusUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    /**
     * Create a new event instance.
     *
     * @param  array{total: int, pending: int, sent: int, delivered: int, read: int, failed: int}  $summary
     * @param  array{recipient_id: int, client_id: int|null, client_name: string|null, whats_number: string|null, failure_stage: string|null, error_code: string|null, error_message: string|null, failed_at: string|null}|null  $latestFailure
     */
    public function __construct(
        public int $userId,
        public int $campaignId,
        public string $status,
        public array $summary,
        public ?array $latestFailure = null,
        public ?string $updatedAt = null
    ) {
        $this->updatedAt ??= now()->toIso8601String();
    }

    /**
     * Get the channels the event should broadcast on.
     *
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel("user.{$this->userId}.campaigns"),
        ];
    }

    /**
     * The event's broadcast name.
     */
    public function broadcastAs(): string
    {
        return 'campaign.status.updated';
    }

    /**
     * Get the data to broadcast.
     *
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'campaign_id' => $this->campaignId,
            'status' => $this->status,
            'summary' => $this->summary,
            'latest_failure' => $this->latestFailure,
            'updated_at' => $this->updatedAt,
        ];
    }
}
