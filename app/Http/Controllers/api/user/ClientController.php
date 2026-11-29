<?php

namespace App\Http\Controllers\api\user;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\WhatsItem;
use App\Services\BroadcastCampaignTracker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class ClientController extends Controller
{
    /**
     * Display a listing of clients belonging to the authenticated user.
     */
    public function index(Request $request): JsonResponse
    {
        $query = Client::where('user_id', $request->user()->id)
            ->latest();

        if ($request->filled('search')) {
            $search = (string) $request->input('search');
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('whats_number', 'like', "%{$search}%");
            });
        }

        $clients = $request->boolean('all')
            ? $query->get()
            : $query->paginate($request->integer('per_page', 15));

        return response()->json([
            'status' => true,
            'data' => $clients,
        ]);
    }

    /**
     * Store a newly created client for the authenticated user.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'whats_number' => 'required|string|max:50',
        ]);

        $client = $request->user()->clients()->create($validated);

        return response()->json([
            'status' => true,
            'message' => 'Client created successfully.',
            'data' => $client,
        ], Response::HTTP_CREATED);
    }

    /**
     * Display the specified client.
     */
    public function show(Request $request, Client $client): JsonResponse
    {
        if ($client->user_id !== $request->user()->id) {
            return response()->json([
                'status' => false,
                'message' => 'Unauthorized.',
            ], Response::HTTP_FORBIDDEN);
        }

        return response()->json([
            'status' => true,
            'data' => $client,
        ]);
    }

    /**
     * Update the specified client.
     */
    public function update(Request $request, Client $client): JsonResponse
    {
        if ($client->user_id !== $request->user()->id) {
            return response()->json([
                'status' => false,
                'message' => 'Unauthorized.',
            ], Response::HTTP_FORBIDDEN);
        }

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'whats_number' => 'sometimes|required|string|max:50',
        ]);

        if (isset($validated['whats_number']) && $validated['whats_number'] !== $client->whats_number) {
            $validated['has_valid_whatsapp'] = true;
            $validated['whatsapp_invalid_reason'] = null;
        }

        $client->update($validated);

        return response()->json([
            'status' => true,
            'message' => 'Client updated successfully.',
            'data' => $client,
        ]);
    }

    /**
     * Remove the specified client.
     */
    public function destroy(Request $request, Client $client): JsonResponse
    {
        if ($client->user_id !== $request->user()->id) {
            return response()->json([
                'status' => false,
                'message' => 'Unauthorized.',
            ], Response::HTTP_FORBIDDEN);
        }

        $client->delete();

        return response()->json([
            'status' => true,
            'message' => 'Client deleted successfully.',
        ]);
    }

    /**
     * Send bulk WhatsApp template messages to selected clients.
     */
    public function sendMessages(Request $request, BroadcastCampaignTracker $tracker): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'whats_item_id' => 'required|integer|exists:whats_items,id',
            'client_ids' => 'required|array|min:1',
            'client_ids.*' => 'required|integer|exists:clients,id',
            'msg' => 'required|string',
        ]);

        // 1. Verify all clients belong to the authenticated user
        $clientIds = array_values(array_unique($validated['client_ids']));
        $clients = Client::where('user_id', $user->id)
            ->whereIn('id', $clientIds)
            ->get();

        if ($clients->count() !== count($clientIds)) {
            return response()->json([
                'status' => false,
                'message' => 'Some selected clients do not belong to your account.',
            ], Response::HTTP_FORBIDDEN);
        }

        // 2. Verify WhatsItem ownership, active template date range, and message quota
        $clientsCount = $clients->count();
        $whatsItemOrError = $tracker->validateWhatsItemForDispatch($user, (int) $validated['whats_item_id'], $clientsCount);
        if ($whatsItemOrError instanceof JsonResponse) {
            return $whatsItemOrError;
        }

        /** @var WhatsItem $whatsItem */
        $whatsItem = $whatsItemOrError;

        // 3. Create tracked campaign & dispatch background job
        Log::info('ClientController: User requested bulk message dispatch to clients', [
            'user_id' => $user->id,
            'whats_item_id' => $whatsItem->id,
            'client_count' => $clientsCount,
        ]);

        $campaign = $tracker->createAndDispatch($user, $whatsItem, $clients, $validated['msg']);
        $chunksCount = (int) ceil($clientsCount / 20);

        return response()->json([
            'status' => true,
            'message' => "Bulk message queued successfully for {$clientsCount} client(s) across {$chunksCount} batch(es).",
            'data' => [
                'campaign_id' => $campaign->id,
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
