<?php

namespace App\Http\Controllers\api\user;

use App\Http\Controllers\Controller;
use App\Models\BroadcastCampaign;
use App\Models\Client;
use App\Models\WhatsItem;
use App\Services\BroadcastCampaignTracker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CampaignController extends Controller
{
    /**
     * List broadcast campaigns belonging to the authenticated user.
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'per_page' => 'sometimes|integer|min:1|max:100',
            'status' => 'sometimes|in:queued,processing,completed',
            'whats_item_id' => 'sometimes|integer|exists:whats_items,id',
        ]);

        $query = BroadcastCampaign::where('user_id', $request->user()->id)
            ->with('whatsItem:id,phone')
            ->withCount([
                'recipients as pending_count' => fn ($q) => $q->where('status', 'pending'),
                'recipients as sent_count' => fn ($q) => $q->where('status', 'sent'),
                'recipients as delivered_count' => fn ($q) => $q->where('status', 'delivered'),
                'recipients as read_count' => fn ($q) => $q->where('status', 'read'),
                'recipients as failed_count' => fn ($q) => $q->where('status', 'failed'),
            ])
            ->latest();

        if ($request->filled('status')) {
            $query->where('status', $request->string('status')->toString());
        }

        if ($request->filled('whats_item_id')) {
            $query->where('whats_item_id', $request->integer('whats_item_id'));
        }

        $campaigns = $query->paginate($request->integer('per_page', 15));

        return response()->json([
            'status' => true,
            'data' => $campaigns,
        ]);
    }

    /**
     * Show a campaign's summary and recipients (filterable by status=failed to get undelivered numbers).
     */
    public function show(
        Request $request,
        BroadcastCampaign $campaign,
        BroadcastCampaignTracker $tracker
    ): JsonResponse {
        if ($campaign->user_id !== $request->user()->id) {
            return response()->json([
                'status' => false,
                'message' => 'Unauthorized.',
            ], Response::HTTP_FORBIDDEN);
        }

        $request->validate([
            'status' => 'sometimes|in:pending,sent,delivered,read,failed',
            'search' => 'sometimes|string|max:255',
            'per_page' => 'sometimes|integer|min:1|max:200',
            'paginate' => 'sometimes|boolean',
        ]);

        $recipientsQuery = $campaign->recipients()
            ->with('client:id,name,whats_number,has_valid_whatsapp')
            ->latest('id');

        if ($request->filled('status')) {
            $recipientsQuery->where('status', $request->string('status')->toString());
        }

        if ($request->filled('search')) {
            $search = $request->string('search')->toString();
            $recipientsQuery->where(function ($q) use ($search) {
                $q->where('client_name', 'like', "%{$search}%")
                    ->orWhere('whats_number', 'like', "%{$search}%")
                    ->orWhere('error_message', 'like', "%{$search}%");
            });
        }

        $recipients = $request->boolean('paginate', true)
            ? $recipientsQuery->paginate($request->integer('per_page', 50))
            : $recipientsQuery->get();

        return response()->json([
            'status' => true,
            'data' => [
                'campaign' => $campaign->load('whatsItem:id,phone'),
                'summary' => $tracker->summarize($campaign),
                'recipients' => $recipients,
                'realtime' => [
                    'channel' => "user.{$request->user()->id}.campaigns",
                    'event' => 'campaign.status.updated',
                ],
            ],
        ]);
    }

    /**
     * Retry sending the campaign message to failed recipients only.
     */
    public function retryFailed(
        Request $request,
        BroadcastCampaign $campaign,
        BroadcastCampaignTracker $tracker
    ): JsonResponse {
        $user = $request->user();

        if ($campaign->user_id !== $user->id) {
            return response()->json([
                'status' => false,
                'message' => 'Unauthorized.',
            ], Response::HTTP_FORBIDDEN);
        }

        $validated = $request->validate([
            'include_invalid' => 'sometimes|boolean',
        ]);

        $failedClientIds = $campaign->failedRecipients()
            ->whereNotNull('client_id')
            ->pluck('client_id')
            ->unique()
            ->values()
            ->all();

        $clientsQuery = Client::where('user_id', $user->id)
            ->whereIn('id', $failedClientIds);

        if (! ($validated['include_invalid'] ?? false)) {
            $clientsQuery->where('has_valid_whatsapp', true);
        }

        $clients = $clientsQuery->get();

        if ($clients->isEmpty()) {
            return response()->json([
                'status' => false,
                'message' => 'No eligible failed clients found to retry.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $clientsCount = $clients->count();
        $whatsItemOrError = $tracker->validateWhatsItemForDispatch($user, (int) $campaign->whats_item_id, $clientsCount);
        if ($whatsItemOrError instanceof JsonResponse) {
            return $whatsItemOrError;
        }

        /** @var WhatsItem $whatsItem */
        $whatsItem = $whatsItemOrError;

        $retryCampaign = $tracker->createAndDispatch($user, $whatsItem, $clients, $campaign->message);
        $chunksCount = (int) ceil($clientsCount / 20);

        return response()->json([
            'status' => true,
            'message' => "Retry campaign queued for {$clientsCount} failed client(s) across {$chunksCount} batch(es).",
            'data' => [
                'campaign_id' => $retryCampaign->id,
                'total_clients' => $clientsCount,
                'batches_count' => $chunksCount,
                'whats_item_id' => $whatsItem->id,
                'available_t_msg_number' => (int) $whatsItem->t_msg_number,
                'realtime' => [
                    'channel' => "user.{$user->id}.campaigns",
                    'event' => 'campaign.status.updated',
                ],
            ],
        ], Response::HTTP_ACCEPTED);
    }
}
