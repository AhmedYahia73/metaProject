<?php

use App\Models\Order;
use App\Models\Package;
use App\Models\User;
use App\Models\WhatsItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

test('confirmation_order package activates only order_msg and order dates on WhatsItem', function () {
    $user = User::factory()->create();
    $whatsItem = WhatsItem::create([
        'user_id' => $user->id,
        'phone' => '201000000001',
        'phone_number_id' => '111222333',
        'phone_status' => 'active',
        'msg_number' => 50,
        't_msg_number' => 20,
        'order_msg' => 0,
    ]);

    $package = Package::create([
        'name' => ['en' => 'Order Confirm', 'ar' => 'تأكيد الطلبات'],
        'type' => 'confirmation_order',
        'msg_number' => 100,
        'price' => 200,
        'months' => 2,
    ]);

    Order::create([
        'package_id' => $package->id,
        'user_id' => $user->id,
        'price' => 200,
        'final_price' => 200,
        'from' => now()->toDateString(),
        'to' => now()->addMonths(2)->toDateString(),
        'msgs' => 100,
        'status' => 'approved',
        'channel' => 'whatsapp',
        'whats_item_id' => $whatsItem->id,
    ]);

    $whatsItem->refresh();

    expect($whatsItem->order_msg)->toBe(100)
        ->and($whatsItem->order_start_date?->toDateString())->toBe(now()->toDateString())
        ->and($whatsItem->order_end_date?->toDateString())->toBe(now()->addMonths(2)->toDateString())
        ->and($whatsItem->msg_number)->toBe(50)
        ->and($whatsItem->t_msg_number)->toBe(20)
        ->and($whatsItem->start_date)->toBeNull()
        ->and($whatsItem->hasActiveOrderConfirmationPackage())->toBeTrue();
});

test('order_msg is deducted only after Meta webhook confirms delivered/read and not on sent or failure', function () {
    $user = User::factory()->create();
    $whatsItem = WhatsItem::create([
        'user_id' => $user->id,
        'phone' => '201000000002',
        'phone_number_id' => '999888777',
        'access_token' => 'test-token',
        'phone_status' => 'active',
        'order_confirmation_enabled' => true,
        'custom_api_key' => 'ws_test_key_123',
        'msg_number' => 10,
        'order_msg' => 5,
        'order_start_date' => now()->subDay()->toDateString(),
        'order_end_date' => now()->addMonth()->toDateString(),
    ]);

    Http::fake([
        'https://graph.facebook.com/*/message_templates*' => Http::response([
            'data' => [['name' => 'order_confirmation_v2', 'language' => 'ar', 'status' => 'APPROVED']],
        ], 200),
        'https://graph.facebook.com/*/messages' => Http::response([
            'messages' => [['id' => 'wamid.test123']],
        ], 200),
    ]);

    $resp = $this->withHeaders(['X-API-KEY' => 'ws_test_key_123'])
        ->postJson('/api/webhooks/custom/order', [
            'id' => 'ord-uuid-1',
            'order_number' => '1001',
            'customer_name' => 'Ahmed',
            'customer_phone' => '201112223334',
            'total_price' => 350,
            'currency' => 'EGP',
        ]);

    $resp->assertOk()->assertJsonPath('status', true);

    // Neither msg_number nor order_msg is deducted before Meta delivery webhook
    expect($whatsItem->fresh()->order_msg)->toBe(5)
        ->and($whatsItem->fresh()->msg_number)->toBe(10)
        ->and(Cache::has('order_confirm_wamid_wamid.test123'))->toBeTrue();

    // Simulate Meta webhook "sent" status -> should NOT deduct yet (message not delivered yet)
    $this->postJson('/api/web-hook', [
        'entry' => [[
            'changes' => [[
                'value' => [
                    'metadata' => ['phone_number_id' => '999888777', 'display_phone_number' => '201000000002'],
                    'statuses' => [[
                        'id' => 'wamid.test123',
                        'status' => 'sent',
                        'recipient_id' => '201112223334',
                    ]],
                ],
            ]],
        ]],
    ])->assertOk();

    expect($whatsItem->fresh()->order_msg)->toBe(5)
        ->and(Cache::has('order_confirm_wamid_wamid.test123'))->toBeTrue();

    // Simulate Meta webhook "delivered" status -> now deducts 1 from order_msg
    $this->postJson('/api/web-hook', [
        'entry' => [[
            'changes' => [[
                'value' => [
                    'metadata' => ['phone_number_id' => '999888777', 'display_phone_number' => '201000000002'],
                    'statuses' => [[
                        'id' => 'wamid.test123',
                        'status' => 'delivered',
                        'recipient_id' => '201112223334',
                    ]],
                ],
            ]],
        ]],
    ])->assertOk();

    expect($whatsItem->fresh()->order_msg)->toBe(4)
        ->and($whatsItem->fresh()->msg_number)->toBe(10);
});

test('order_msg is NOT deducted when Meta webhook reports payment/delivery failure', function () {
    $user = User::factory()->create();
    $whatsItem = WhatsItem::create([
        'user_id' => $user->id,
        'phone' => '201000000003',
        'phone_number_id' => '555444333',
        'phone_status' => 'active',
        'order_msg' => 5,
        'order_start_date' => now()->subDay()->toDateString(),
        'order_end_date' => now()->addMonth()->toDateString(),
    ]);

    Cache::put('order_confirm_wamid_wamid.fail1', [
        'whats_item_id' => $whatsItem->id,
        'order_id' => 1,
    ], now()->addHour());

    $this->postJson('/api/web-hook', [
        'entry' => [[
            'changes' => [[
                'value' => [
                    'metadata' => ['phone_number_id' => '555444333', 'display_phone_number' => '201000000003'],
                    'statuses' => [[
                        'id' => 'wamid.fail1',
                        'status' => 'failed',
                        'recipient_id' => '201112223334',
                        'errors' => [['code' => 131042, 'title' => 'Business eligibility payment issue']],
                    ]],
                ],
            ]],
        ]],
    ])->assertOk();

    expect($whatsItem->fresh()->order_msg)->toBe(5);
});
