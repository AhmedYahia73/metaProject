<?php

namespace App\Services;

use App\Events\CampaignStatusUpdated;
use App\Jobs\SendClientBulkMessagesJob;
use App\Models\BroadcastCampaign;
use App\Models\BroadcastCampaignRecipient;
use App\Models\Client;
use App\Models\User;
use App\Models\WhatsItem;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class BroadcastCampaignTracker
{
    /**
     * Status precedence used to prevent out-of-order webhooks from downgrading state.
     *
     * @var array<string, int>
     */
    private const STATUS_RANK = [
        'pending' => 0,
        'sent' => 1,
        'delivered' => 2,
        'read' => 3,
    ];

    /**
     * Validate that the WhatsItem belongs to the user, has an active template date range, and has enough quota.
     *
     * @return WhatsItem|JsonResponse Returns the validated WhatsItem or an error JsonResponse.
     */
    public function validateWhatsItemForDispatch(User $user, int $whatsItemId, int $clientsCount): WhatsItem|JsonResponse
    {
        $whatsItem = WhatsItem::where('user_id', $user->id)->find($whatsItemId);
        if (! $whatsItem) {
            return response()->json([
                'status' => false,
                'message' => 'WhatsApp item not found or does not belong to you.',
            ], Response::HTTP_FORBIDDEN);
        }

        $today = Carbon::today()->toDateString();
        if (empty($whatsItem->t_start_date) || empty($whatsItem->t_end_date)) {
            return response()->json([
                'status' => false,
                'message' => 'WhatsApp item does not have an active template package date range.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($whatsItem->t_start_date->toDateString() > $today || $whatsItem->t_end_date->toDateString() < $today) {
            return response()->json([
                'status' => false,
                'message' => 'The template package has expired or is not yet active for this WhatsApp number.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ((int) $whatsItem->t_msg_number < $clientsCount) {
            return response()->json([
                'status' => false,
                'message' => "Insufficient template message balance. Available: {$whatsItem->t_msg_number}, Required: {$clientsCount}.",
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $whatsItem;
    }

    /**
     * Create a campaign with pending recipients and dispatch the background bulk job.
     *
     * @param  Collection<int, Client>  $clients
     */
    public function createAndDispatch(
        User $user,
        WhatsItem $whatsItem,
        Collection $clients,
        string $message
    ): BroadcastCampaign {
        $campaign = BroadcastCampaign::create([
            'user_id' => $user->id,
            'whats_item_id' => $whatsItem->id,
            'message' => $message,
            'total_clients' => $clients->count(),
            'status' => 'queued',
        ]);

        $now = now();
        $rows = $clients->map(fn (Client $client): array => [
            'campaign_id' => $campaign->id,
            'client_id' => $client->id,
            'client_name' => $client->name,
            'whats_number' => $client->whats_number,
            'status' => 'pending',
            'created_at' => $now,
            'updated_at' => $now,
        ])->values()->all();

        if (! empty($rows)) {
            BroadcastCampaignRecipient::insert($rows);
        }

        SendClientBulkMessagesJob::dispatch(
            $whatsItem->id,
            $clients->pluck('id')->all(),
            $message,
            $campaign->id
        );

        return $campaign;
    }

    /**
     * Mark a recipient as sent by Meta API (awaiting webhook delivery confirmation).
     */
    public function markSent(BroadcastCampaignRecipient $recipient, ?string $wamid): void
    {
        $recipient->update([
            'status' => 'sent',
            'wamid' => $wamid,
            'sent_at' => now(),
        ]);
    }

    /**
     * Mark a recipient as failed, flag invalid WhatsApp numbers (131026), and optionally broadcast.
     */
    public function markFailed(
        BroadcastCampaignRecipient $recipient,
        string $stage,
        ?string $errorCode,
        string $errorMessage,
        bool $broadcast = true
    ): void {
        $failedAt = now();

        $recipient->update([
            'status' => 'failed',
            'failure_stage' => $stage,
            'error_code' => $errorCode,
            'error_message' => $errorMessage,
            'failed_at' => $failedAt,
        ]);

        if ($errorCode === '131026' && $recipient->client_id) {
            Client::whereKey($recipient->client_id)->update([
                'has_valid_whatsapp' => false,
                'whatsapp_invalid_reason' => $errorMessage,
            ]);
        }

        if ($broadcast && $recipient->campaign) {
            $this->syncAndBroadcast($recipient->campaign, [
                'recipient_id' => $recipient->id,
                'client_id' => $recipient->client_id,
                'client_name' => $recipient->client_name,
                'whats_number' => $recipient->whats_number,
                'failure_stage' => $stage,
                'error_code' => $errorCode,
                'error_message' => $errorMessage,
                'failed_at' => $failedAt->toIso8601String(),
            ]);
        }
    }

    /**
     * Mark all remaining pending recipients of a campaign as failed due to depleted quota.
     */
    public function markRemainingQuotaDepleted(BroadcastCampaign $campaign): void
    {
        $campaign->recipients()
            ->where('status', 'pending')
            ->update([
                'status' => 'failed',
                'failure_stage' => 'quota_depleted',
                'error_code' => 'QUOTA_DEPLETED',
                'error_message' => 'Template message quota depleted before sending.',
                'failed_at' => now(),
                'updated_at' => now(),
            ]);

        $this->syncAndBroadcast($campaign);
    }

    /**
     * Update a campaign recipient from a Meta WhatsApp webhook status callback.
     *
     * @param  array<int, array<string, mixed>>  $statusErrors
     */
    public function handleWebhookStatus(
        string $wamid,
        string $statusName,
        array $statusErrors = [],
        ?int $cachedRecipientId = null
    ): void {
        $recipient = $cachedRecipientId
            ? BroadcastCampaignRecipient::with('campaign')->find($cachedRecipientId)
            : BroadcastCampaignRecipient::with('campaign')->where('wamid', $wamid)->first();

        if (! $recipient || ! $recipient->campaign) {
            return;
        }

        if ($statusName === 'failed' || ! empty($statusErrors)) {
            $firstError = $statusErrors[0] ?? [];
            $errorCode = isset($firstError['code']) ? (string) $firstError['code'] : null;
            $errorMessage = $firstError['error_data']['details']
                ?? $firstError['title']
                ?? $firstError['message']
                ?? 'WhatsApp delivery failed.';

            $this->markFailed($recipient, 'meta_webhook', $errorCode, (string) $errorMessage, true);

            return;
        }

        if (! array_key_exists($statusName, self::STATUS_RANK) || $recipient->status === 'failed') {
            return;
        }

        $currentRank = self::STATUS_RANK[$recipient->status] ?? 0;
        $incomingRank = self::STATUS_RANK[$statusName];

        if ($incomingRank <= $currentRank) {
            return;
        }

        $updates = ['status' => $statusName];
        if ($statusName === 'sent' && ! $recipient->sent_at) {
            $updates['sent_at'] = now();
        } elseif ($statusName === 'delivered') {
            $updates['delivered_at'] = now();
        } elseif ($statusName === 'read') {
            $updates['delivered_at'] ??= now();
            $updates['read_at'] = now();
        }

        $recipient->update($updates);
        $this->syncAndBroadcast($recipient->campaign);
    }

    /**
     * Build status summary counts for a campaign.
     *
     * @return array{total: int, pending: int, sent: int, delivered: int, read: int, failed: int}
     */
    public function summarize(BroadcastCampaign $campaign): array
    {
        $counts = $campaign->recipients()
            ->selectRaw('status, COUNT(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        return [
            'total' => (int) $campaign->total_clients,
            'pending' => (int) ($counts['pending'] ?? 0),
            'sent' => (int) ($counts['sent'] ?? 0),
            'delivered' => (int) ($counts['delivered'] ?? 0),
            'read' => (int) ($counts['read'] ?? 0),
            'failed' => (int) ($counts['failed'] ?? 0),
        ];
    }

    /**
     * Sync campaign status based on recipient counts and broadcast live progress via Reverb.
     *
     * @param  array{recipient_id: int, client_id: int|null, client_name: string|null, whats_number: string|null, failure_stage: string|null, error_code: string|null, error_message: string|null, failed_at: string|null}|null  $latestFailure
     */
    public function syncAndBroadcast(BroadcastCampaign $campaign, ?array $latestFailure = null): void
    {
        $summary = $this->summarize($campaign);

        if ($summary['pending'] === 0) {
            if ($campaign->status !== 'completed') {
                $campaign->update([
                    'status' => 'completed',
                    'started_at' => $campaign->started_at ?? now(),
                    'completed_at' => now(),
                ]);
            }
        } elseif ($campaign->status === 'queued') {
            $campaign->update([
                'status' => 'processing',
                'started_at' => $campaign->started_at ?? now(),
            ]);
        }

        try {
            broadcast(new CampaignStatusUpdated(
                userId: (int) $campaign->user_id,
                campaignId: (int) $campaign->id,
                status: (string) $campaign->status,
                summary: $summary,
                latestFailure: $latestFailure,
            ));
        } catch (\Throwable $e) {
            Log::warning('BroadcastCampaignTracker: Failed to broadcast campaign progress event', [
                'campaign_id' => $campaign->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
