<?php

use App\Events\CampaignStatusUpdated;
use App\Jobs\SendClientBulkMessagesJob;
use App\Jobs\SendClientMessageChunkJob;
use App\Models\BroadcastCampaign;
use App\Models\BroadcastCampaignRecipient;
use App\Models\Client;
use App\Models\User;
use App\Models\WhatsItem;
use App\Services\MetaWhatsAppService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = User::factory()->create(['role' => 'user']);
    $this->otherUser = User::factory()->create(['role' => 'user']);

    $this->whatsItem = WhatsItem::create([
        'user_id' => $this->user->id,
        'phone' => '+201043961914',
        'phone_number_id' => '1280367745167576',
        'phone_status' => 'active',
        't_msg_number' => 20,
        't_start_date' => Carbon::yesterday()->toDateString(),
        't_end_date' => Carbon::tomorrow()->toDateString(),
    ]);
});

test('sendMessages creates campaign, pending recipients, and returns campaign_id with realtime info', function () {
    Queue::fake();
    Sanctum::actingAs($this->user);

    $clients = Client::factory()->count(3)->create(['user_id' => $this->user->id]);

    $response = $this->postJson('/api/user/clients/send-messages', [
        'whats_item_id' => $this->whatsItem->id,
        'client_ids' => $clients->pluck('id')->all(),
        'msg' => 'Promo offer 50% off!',
    ]);

    $response->assertAccepted()
        ->assertJsonPath('status', true)
        ->assertJsonPath('data.total_clients', 3)
        ->assertJsonPath('data.realtime.channel', "user.{$this->user->id}.campaigns")
        ->assertJsonPath('data.realtime.event', 'campaign.status.updated');

    $campaignId = $response->json('data.campaign_id');
    expect($campaignId)->not->toBeNull();

    $this->assertDatabaseHas('broadcast_campaigns', [
        'id' => $campaignId,
        'user_id' => $this->user->id,
        'whats_item_id' => $this->whatsItem->id,
        'total_clients' => 3,
        'status' => 'queued',
    ]);

    expect(BroadcastCampaignRecipient::where('campaign_id', $campaignId)->where('status', 'pending')->count())->toBe(3);

    Queue::assertPushed(SendClientBulkMessagesJob::class, function ($job) use ($campaignId) {
        return $job->campaignId === $campaignId;
    });
});

test('chunk job records sync failures, quota depletion, and broadcasts CampaignStatusUpdated', function () {
    Event::fake([CampaignStatusUpdated::class]);
    Queue::fake();
    Sanctum::actingAs($this->user);

    $clientOk = Client::factory()->create([
        'user_id' => $this->user->id,
        'name' => 'Ok Client',
        'whats_number' => '201011111111',
    ]);
    $clientSyncFail = Client::factory()->create([
        'user_id' => $this->user->id,
        'name' => 'Sync Fail Client',
        'whats_number' => '201022222222',
    ]);
    $clientQuotaFail = Client::factory()->create([
        'user_id' => $this->user->id,
        'name' => 'Quota Fail Client',
        'whats_number' => '201033333333',
    ]);

    // 3 clients, quota initially 3 when queuing, then drops to 2 before chunk runs
    $res = $this->postJson('/api/user/clients/send-messages', [
        'whats_item_id' => $this->whatsItem->id,
        'client_ids' => [$clientOk->id, $clientSyncFail->id, $clientQuotaFail->id],
        'msg' => 'Hello',
    ]);

    $campaignId = $res->json('data.campaign_id');

    // Simulate quota dropping to 1 so clientOk uses the last quota and clientSyncFail sees 0?
    // Wait: let's set quota to 2 so clientOk succeeds (quota->1), clientSyncFail fails API (quota stays 1),
    // or set quota to 1 so clientOk succeeds (quota->0), and remaining fail quota_depleted.
    // Let's test sync failure with quota=2 first, and quota depletion separately or in order:
    // Order in chunk: clientOk (quota=2 -> 1), clientSyncFail (api fail, quota=1), then let's verify!
    $this->whatsItem->update(['t_msg_number' => 2]);

    $mockService = mock(MetaWhatsAppService::class);
    $mockService->shouldReceive('ensureBroadcastTemplate')->andReturn(['success' => true]);
    $mockService->shouldReceive('sendBroadcastTemplateMessage')
        ->with(Mockery::on(fn ($item) => $item->id === $this->whatsItem->id), '201011111111', 'Hello')
        ->once()
        ->andReturn(['success' => true, 'message_id' => 'wamid.ok.1']);
    $mockService->shouldReceive('sendBroadcastTemplateMessage')
        ->with(Mockery::on(fn ($item) => $item->id === $this->whatsItem->id), '201022222222', 'Hello')
        ->once()
        ->andReturn([
            'success' => false,
            'message' => 'Rate limit hit',
            'error' => ['code' => 130429, 'message' => 'Rate limit hit'],
        ]);
    $mockService->shouldReceive('sendBroadcastTemplateMessage')
        ->with(Mockery::on(fn ($item) => $item->id === $this->whatsItem->id), '201033333333', 'Hello')
        ->once()
        ->andReturn(['success' => true, 'message_id' => 'wamid.ok.2']);

    $job = new SendClientMessageChunkJob(
        $this->whatsItem->id,
        [$clientOk->id, $clientSyncFail->id, $clientQuotaFail->id],
        'Hello',
        $campaignId
    );
    $job->handle($mockService);

    $this->assertDatabaseHas('broadcast_campaign_recipients', [
        'campaign_id' => $campaignId,
        'client_id' => $clientOk->id,
        'status' => 'sent',
        'wamid' => 'wamid.ok.1',
    ]);

    $this->assertDatabaseHas('broadcast_campaign_recipients', [
        'campaign_id' => $campaignId,
        'client_id' => $clientSyncFail->id,
        'status' => 'failed',
        'failure_stage' => 'api_sync',
        'error_code' => '130429',
        'error_message' => 'Rate limit hit',
    ]);

    $this->assertDatabaseHas('broadcast_campaigns', [
        'id' => $campaignId,
        'status' => 'completed',
    ]);

    Event::assertDispatched(CampaignStatusUpdated::class, function (CampaignStatusUpdated $event) use ($campaignId, $clientSyncFail) {
        return $event->campaignId === $campaignId
            && $event->userId === $this->user->id
            && ($event->latestFailure['client_id'] ?? null) === $clientSyncFail->id
            && ($event->latestFailure['error_code'] ?? null) === '130429';
    });
});

test('chunk job marks remaining pending campaign recipients as failed when quota depletes', function () {
    Event::fake([CampaignStatusUpdated::class]);
    Queue::fake();
    Sanctum::actingAs($this->user);

    $c1 = Client::factory()->create(['user_id' => $this->user->id, 'whats_number' => '201011111111']);
    $c2 = Client::factory()->create(['user_id' => $this->user->id, 'whats_number' => '201022222222']);

    $res = $this->postJson('/api/user/clients/send-messages', [
        'whats_item_id' => $this->whatsItem->id,
        'client_ids' => [$c1->id, $c2->id],
        'msg' => 'Hello',
    ]);
    $campaignId = $res->json('data.campaign_id');

    // Drop quota to 1 so c1 succeeds and c2 hits quota depleted
    $this->whatsItem->update(['t_msg_number' => 1]);

    $mockService = mock(MetaWhatsAppService::class);
    $mockService->shouldReceive('ensureBroadcastTemplate')->andReturn(['success' => true]);
    $mockService->shouldReceive('sendBroadcastTemplateMessage')
        ->once()
        ->andReturn(['success' => true, 'message_id' => 'wamid.quota.1']);

    $job = new SendClientMessageChunkJob($this->whatsItem->id, [$c1->id, $c2->id], 'Hello', $campaignId);
    $job->handle($mockService);

    $this->assertDatabaseHas('broadcast_campaign_recipients', [
        'campaign_id' => $campaignId,
        'client_id' => $c2->id,
        'status' => 'failed',
        'failure_stage' => 'quota_depleted',
        'error_code' => 'QUOTA_DEPLETED',
    ]);
});

test('webhook updates delivered and async failed (131026), flags invalid client, and broadcasts realtime event', function () {
    Event::fake([CampaignStatusUpdated::class]);
    Queue::fake();
    Sanctum::actingAs($this->user);

    $clientDelivered = Client::factory()->create([
        'user_id' => $this->user->id,
        'whats_number' => '201011111111',
    ]);
    $clientInvalid = Client::factory()->create([
        'user_id' => $this->user->id,
        'whats_number' => '201099999999',
    ]);

    $res = $this->postJson('/api/user/clients/send-messages', [
        'whats_item_id' => $this->whatsItem->id,
        'client_ids' => [$clientDelivered->id, $clientInvalid->id],
        'msg' => 'Campaign msg',
    ]);
    $campaignId = $res->json('data.campaign_id');

    $mockService = mock(MetaWhatsAppService::class);
    $mockService->shouldReceive('ensureBroadcastTemplate')->andReturn(['success' => true]);
    $mockService->shouldReceive('sendBroadcastTemplateMessage')
        ->with(Mockery::any(), '201011111111', 'Campaign msg')
        ->once()
        ->andReturn(['success' => true, 'message_id' => 'wamid.deliv.1']);
    $mockService->shouldReceive('sendBroadcastTemplateMessage')
        ->with(Mockery::any(), '201099999999', 'Campaign msg')
        ->once()
        ->andReturn(['success' => true, 'message_id' => 'wamid.inv.2']);

    $job = new SendClientMessageChunkJob(
        $this->whatsItem->id,
        [$clientDelivered->id, $clientInvalid->id],
        'Campaign msg',
        $campaignId
    );
    $job->handle($mockService);

    // Quota went 20 -> 18
    expect($this->whatsItem->fresh()->t_msg_number)->toBe(18);

    // Meta sends batched statuses in a single webhook call: one delivered, one failed (131026)
    $this->postJson('/api/web-hook', [
        'entry' => [
            [
                'changes' => [
                    [
                        'value' => [
                            'metadata' => [
                                'display_phone_number' => '201043961914',
                                'phone_number_id' => '1280367745167576',
                            ],
                            'statuses' => [
                                [
                                    'id' => 'wamid.deliv.1',
                                    'status' => 'delivered',
                                    'recipient_id' => '201011111111',
                                ],
                                [
                                    'id' => 'wamid.inv.2',
                                    'status' => 'failed',
                                    'recipient_id' => '201099999999',
                                    'errors' => [
                                        [
                                            'code' => 131026,
                                            'title' => 'Message undeliverable',
                                            'error_data' => [
                                                'details' => 'Recipient is not a valid WhatsApp user.',
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ])->assertOk();

    // Quota refunded for the failed one: 18 -> 19
    expect($this->whatsItem->fresh()->t_msg_number)->toBe(19);

    $this->assertDatabaseHas('broadcast_campaign_recipients', [
        'campaign_id' => $campaignId,
        'client_id' => $clientDelivered->id,
        'status' => 'delivered',
    ]);

    $this->assertDatabaseHas('broadcast_campaign_recipients', [
        'campaign_id' => $campaignId,
        'client_id' => $clientInvalid->id,
        'status' => 'failed',
        'failure_stage' => 'meta_webhook',
        'error_code' => '131026',
        'error_message' => 'Recipient is not a valid WhatsApp user.',
    ]);

    // Client marked as invalid WhatsApp number
    expect($clientInvalid->fresh()->has_valid_whatsapp)->toBeFalse();

    // Updating client's phone resets validity
    $this->putJson("/api/user/clients/{$clientInvalid->id}", [
        'whats_number' => '201088888888',
    ])->assertOk();
    expect($clientInvalid->fresh()->has_valid_whatsapp)->toBeTrue();

    Event::assertDispatched(CampaignStatusUpdated::class, function (CampaignStatusUpdated $event) use ($campaignId, $clientInvalid) {
        return $event->campaignId === $campaignId
            && $event->summary['delivered'] === 1
            && $event->summary['failed'] === 1
            && ($event->latestFailure['client_id'] ?? null) === $clientInvalid->id;
    });
});

test('user can list campaigns, inspect failed recipients, and retry eligible failed recipients', function () {
    Queue::fake();
    Sanctum::actingAs($this->user);

    $cValidFail = Client::factory()->create([
        'user_id' => $this->user->id,
        'name' => 'Retryable Client',
        'whats_number' => '201011111111',
        'has_valid_whatsapp' => true,
    ]);
    $cInvalidFail = Client::factory()->create([
        'user_id' => $this->user->id,
        'name' => 'Dead Number Client',
        'whats_number' => '201022222222',
        'has_valid_whatsapp' => false,
    ]);
    $cDelivered = Client::factory()->create([
        'user_id' => $this->user->id,
        'name' => 'Success Client',
        'whats_number' => '201033333333',
    ]);

    $campaign = BroadcastCampaign::create([
        'user_id' => $this->user->id,
        'whats_item_id' => $this->whatsItem->id,
        'message' => 'Flash Sale',
        'total_clients' => 3,
        'status' => 'completed',
    ]);

    BroadcastCampaignRecipient::create([
        'campaign_id' => $campaign->id,
        'client_id' => $cValidFail->id,
        'client_name' => $cValidFail->name,
        'whats_number' => $cValidFail->whats_number,
        'status' => 'failed',
        'failure_stage' => 'api_sync',
        'error_code' => '130429',
        'error_message' => 'Rate limit hit',
    ]);
    BroadcastCampaignRecipient::create([
        'campaign_id' => $campaign->id,
        'client_id' => $cInvalidFail->id,
        'client_name' => $cInvalidFail->name,
        'whats_number' => $cInvalidFail->whats_number,
        'status' => 'failed',
        'failure_stage' => 'meta_webhook',
        'error_code' => '131026',
        'error_message' => 'Message undeliverable',
    ]);
    BroadcastCampaignRecipient::create([
        'campaign_id' => $campaign->id,
        'client_id' => $cDelivered->id,
        'client_name' => $cDelivered->name,
        'whats_number' => $cDelivered->whats_number,
        'status' => 'delivered',
    ]);

    // List campaigns
    $this->getJson('/api/user/campaigns')
        ->assertOk()
        ->assertJsonPath('data.data.0.id', $campaign->id)
        ->assertJsonPath('data.data.0.failed_count', 2)
        ->assertJsonPath('data.data.0.delivered_count', 1);

    // Show failed recipients only
    $this->getJson("/api/user/campaigns/{$campaign->id}?status=failed")
        ->assertOk()
        ->assertJsonPath('data.summary.failed', 2)
        ->assertJsonPath('data.summary.delivered', 1)
        ->assertJsonCount(2, 'data.recipients.data');

    // Another user cannot view or retry
    Sanctum::actingAs($this->otherUser);
    $this->getJson("/api/user/campaigns/{$campaign->id}")->assertForbidden();
    $this->postJson("/api/user/campaigns/{$campaign->id}/retry-failed")->assertForbidden();

    // Owner retries failed (excludes has_valid_whatsapp = false by default)
    Sanctum::actingAs($this->user);
    $retryRes = $this->postJson("/api/user/campaigns/{$campaign->id}/retry-failed");
    $retryRes->assertAccepted()
        ->assertJsonPath('data.total_clients', 1);

    $retryCampaignId = $retryRes->json('data.campaign_id');
    expect($retryCampaignId)->not->toBe($campaign->id);

    $this->assertDatabaseHas('broadcast_campaign_recipients', [
        'campaign_id' => $retryCampaignId,
        'client_id' => $cValidFail->id,
        'status' => 'pending',
    ]);
    $this->assertDatabaseMissing('broadcast_campaign_recipients', [
        'campaign_id' => $retryCampaignId,
        'client_id' => $cInvalidFail->id,
    ]);
});
