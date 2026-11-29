<?php

use App\Models\Sale;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::create([
        'name' => 'Super Admin',
        'email' => 'admin@sales-test.com',
        'phone' => '01000000001',
        'restuarant_name' => 'Admin HQ',
        'password' => Hash::make('password123'),
        'role' => 'admin',
    ]);

    Sanctum::actingAs($this->admin);
});

test('sales selection endpoint returns only active sales with id and name', function () {
    $activeSale1 = Sale::factory()->create(['name' => 'Ahmed Sales', 'status' => true]);
    $activeSale2 = Sale::factory()->create(['name' => 'Sara Sales', 'status' => true]);
    Sale::factory()->inactive()->create(['name' => 'Inactive Sales']);

    $response = $this->getJson('/api/admin/users/sales');

    $response->assertOk()
        ->assertJson(['status' => true])
        ->assertJsonCount(2, 'data');

    $ids = collect($response->json('data'))->pluck('id')->all();
    expect($ids)->toContain($activeSale1->id, $activeSale2->id);

    $first = $response->json('data.0');
    expect(array_keys($first))->toBe(['id', 'name']);
});

test('non-admin user cannot access sales selection endpoint', function () {
    $regularUser = User::factory()->create(['role' => 'user']);
    Sanctum::actingAs($regularUser);

    $this->getJson('/api/admin/users/sales')->assertForbidden();
});

test('admin can create user with sales_id, owner_name, and owner_phone', function () {
    $sale = Sale::factory()->create(['name' => 'Karim Sales', 'status' => true]);

    $response = $this->postJson('/api/admin/users', [
        'phone' => '01012345678',
        'password' => 'password123',
        'restuarant_name' => 'Al-Nile Grill',
        'name' => 'Al-Nile',
        'sales_id' => $sale->id,
        'owner_name' => 'Mahmoud Hassan',
        'owner_phone' => '01122334455',
        'auto_request_code' => false,
    ]);

    $response->assertCreated()
        ->assertJson([
            'status' => true,
            'message' => 'User created successfully.',
            'data' => [
                'phone' => '01012345678',
                'restuarant_name' => 'Al-Nile Grill',
                'sales_id' => $sale->id,
                'owner_name' => 'Mahmoud Hassan',
                'owner_phone' => '01122334455',
                'sale' => [
                    'id' => $sale->id,
                    'name' => 'Karim Sales',
                ],
            ],
        ]);

    $this->assertDatabaseHas('users', [
        'phone' => '01012345678',
        'sales_id' => $sale->id,
        'owner_name' => 'Mahmoud Hassan',
        'owner_phone' => '01122334455',
    ]);
});

test('admin can create user with nullable sales and owner fields omitted', function () {
    $response = $this->postJson('/api/admin/users', [
        'phone' => '01087654321',
        'password' => 'password123',
        'restuarant_name' => 'No Sales Cafe',
        'auto_request_code' => false,
    ]);

    $response->assertCreated()
        ->assertJson([
            'status' => true,
            'data' => [
                'sales_id' => null,
                'owner_name' => null,
                'owner_phone' => null,
                'sale' => null,
            ],
        ]);
});

test('creating user with non-existent sales_id fails validation', function () {
    $response = $this->postJson('/api/admin/users', [
        'phone' => '01055556666',
        'password' => 'password123',
        'restuarant_name' => 'Invalid Sales Cafe',
        'sales_id' => 999999,
        'auto_request_code' => false,
    ]);

    $response->assertUnprocessable()
        ->assertJsonValidationErrors(['sales_id']);
});

test('admin can list, filter by sales_id, search by owner fields, show, and update user', function () {
    $sale1 = Sale::factory()->create(['name' => 'Sales Rep One', 'status' => true]);
    $sale2 = Sale::factory()->create(['name' => 'Sales Rep Two', 'status' => true]);

    $user1 = User::factory()->create([
        'role' => 'user',
        'restuarant_name' => 'Rest One',
        'sales_id' => $sale1->id,
        'owner_name' => 'Tarek Owner',
        'owner_phone' => '01234567890',
    ]);

    User::factory()->create([
        'role' => 'user',
        'restuarant_name' => 'Rest Two',
        'sales_id' => $sale2->id,
        'owner_name' => 'Omar Owner',
        'owner_phone' => '01598765432',
    ]);

    // Filter by sales_id
    $indexResponse = $this->getJson("/api/admin/users?sales_id={$sale1->id}");
    $indexResponse->assertOk()
        ->assertJsonCount(1, 'data.data')
        ->assertJsonPath('data.data.0.id', $user1->id)
        ->assertJsonPath('data.data.0.sale.name', 'Sales Rep One')
        ->assertJsonPath('data.data.0.owner_name', 'Tarek Owner')
        ->assertJsonPath('data.data.0.owner_phone', '01234567890');

    // Search by owner_phone
    $searchResponse = $this->getJson('/api/admin/users?search=01598765432');
    $searchResponse->assertOk()
        ->assertJsonCount(1, 'data.data')
        ->assertJsonPath('data.data.0.owner_name', 'Omar Owner');

    // Show user
    $showResponse = $this->getJson("/api/admin/users/{$user1->id}");
    $showResponse->assertOk()
        ->assertJsonPath('data.sales_id', $sale1->id)
        ->assertJsonPath('data.sale.name', 'Sales Rep One')
        ->assertJsonPath('data.owner_name', 'Tarek Owner')
        ->assertJsonPath('data.owner_phone', '01234567890');

    // Update user sales_id and owner fields
    $updateResponse = $this->putJson("/api/admin/users/{$user1->id}", [
        'sales_id' => $sale2->id,
        'owner_name' => 'Tarek Updated',
        'owner_phone' => '01200001111',
    ]);

    $updateResponse->assertOk()
        ->assertJsonPath('data.sales_id', $sale2->id)
        ->assertJsonPath('data.sale.name', 'Sales Rep Two')
        ->assertJsonPath('data.owner_name', 'Tarek Updated')
        ->assertJsonPath('data.owner_phone', '01200001111');

    // Clear nullable fields
    $clearResponse = $this->putJson("/api/admin/users/{$user1->id}", [
        'sales_id' => null,
        'owner_name' => null,
        'owner_phone' => null,
    ]);

    $clearResponse->assertOk()
        ->assertJsonPath('data.sales_id', null)
        ->assertJsonPath('data.sale', null)
        ->assertJsonPath('data.owner_name', null)
        ->assertJsonPath('data.owner_phone', null);
});

test('deleting a sale sets user sales_id to null', function () {
    $sale = Sale::factory()->create(['name' => 'Temporary Sale', 'status' => true]);
    $user = User::factory()->create([
        'role' => 'user',
        'sales_id' => $sale->id,
    ]);

    $sale->delete();

    expect($user->fresh()->sales_id)->toBeNull();
});
