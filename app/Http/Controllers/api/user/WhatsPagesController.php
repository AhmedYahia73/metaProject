<?php

namespace App\Http\Controllers\api\user;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Package;
use App\Models\WhatsItem;
use App\Services\EcommerceStoreService;
use App\Services\EmbeddedSignupService;
use App\Services\MetaWhatsAppService;
use App\trait\image;
use App\trait\paymob;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class WhatsPagesController extends Controller
{
    use image, paymob;

    public function __construct(
        protected MetaWhatsAppService $metaService
    ) {}

    /**
     * Get available packages for WhatsApp subscription.
     */
    public function whats_packages(Request $request): JsonResponse
    {
        $request->validate([
            'lang' => 'sometimes|in:ar,en',
        ]);
        $rawLang = $request->query('lang', $request->header('Accept-Language', 'ar'));
        $lang = str_starts_with(strtolower((string) $rawLang), 'en') ? 'en' : 'ar';

        $whats_packages = Package::with(['discount', 'tax'])
            ->where(function ($query) {
                $query->where('type', 'all')
                    ->orWhere('type', 'whats')
                    ->orWhere('type', 'confirmation_order');
            })
            ->latest()
            ->get()
            ->map(function (Package $package) use ($lang) {
                $names = is_array($package->name)
                    ? $package->name
                    : (json_decode((string) $package->name, true) ?: []);

                $localizedName = $names[$lang] ?? $names['en'] ?? $names['ar'] ?? (is_string($package->name) ? $package->name : '');

                return [
                    'id' => $package->id,
                    'name' => $localizedName,
                    'names' => $names,
                    'msg_number' => $package->msg_number,
                    'price' => $package->price,
                    'months' => $package->months,
                    'discount_id' => $package->discount_id,
                    'tax_id' => $package->tax_id,
                    'discount' => $package->discount,
                    'tax' => $package->tax,
                    'created_at' => $package->created_at,
                    'updated_at' => $package->updated_at,
                ];
            });

        return response()->json([
            'status' => true,
            'lang' => $lang,
            'whats_packages' => $whats_packages,
        ]);
    }

    /**
     * List all WhatsApp numbers (WhatsItems) for the authenticated user.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $items = $user->whatsItems()->latest()->get()
            ->map(function (WhatsItem $item) {
                $subInfo = $item->getSubscriptionInfo();

                return [
                    'id' => $item->id,
                    'user_id' => $item->user_id,
                    'phone' => $item->phone,
                    'phone_number_id' => $item->phone_number_id,
                    'waba_id' => $item->waba_id,
                    'access_token' => $item->access_token,
                    'phone_status' => $item->phone_status,
                    'phone_verified_at' => $item->phone_verified_at,
                    'android_link' => $item->android_link,
                    'ios_link' => $item->ios_link,
                    'website_url' => $item->website_url,
                    'api_link' => $item->api_link,
                    'login_link' => $item->login_link,
                    'user_name' => $item->user_name,
                    'password' => $item->password,
                    'products_link' => $item->products_link,
                    'user_data' => $item->user_data,
                    'msg_number' => $item->msg_number,
                    'order_msg' => (int) $item->order_msg,
                    'order_start_date' => $item->order_start_date?->toDateString(),
                    'order_end_date' => $item->order_end_date?->toDateString(),
                    'ai_context' => $item->ai_context,
                    'ai_file' => $item->ai_file,
                    'subscription_status' => $subInfo['subscription_status'],
                    'available_msgs' => $subInfo['available_msgs'],
                    'profile_picture' => $item->getProfilePictureUrl(),
                    'order_confirmation_enabled' => (bool) $item->order_confirmation_enabled,
                    'ecommerce_platform' => $item->ecommerce_platform ?? 'woocommerce',
                    'client_id' => $item->user_name,
                    'client_secret' => $item->password,
                    'store_webhook_token' => $item->store_webhook_token,
                    'store_webhook_url' => $item->getStoreWebhookUrl(),
                    'api_key' => $item->getApiKey(),
                    'api_confirm_url' => $item->api_confirm_url,
                    'api_reject_url' => $item->api_reject_url,
                    'api_edit_url' => $item->api_edit_url,
                ];
            });

        return response()->json([
            'status' => true,
            'data' => $items,
        ]);
    }

    public function ai_data($id)
    {

        $data = WhatsItem::findOrFail($id);

        return response()->json([
            'ai_context' => $data->ai_context,
            'ai_file' => $data->ai_file,
            'api_link' => $data->api_link,
            'login_link' => $data->login_link,
            'user_name' => $data->user_name,
            'password' => $data->password,
            'products_link' => $data->products_link,
            'user_data' => $data->user_data,
        ]);
    }

    /**
     * Alias for index to match route 'whats/pages'.
     */
    public function pages(Request $request): JsonResponse
    {
        return $this->index($request);
    }

    /**
     * Add a new WhatsApp phone number for the authenticated restaurant.
     */
    public function store(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'phone' => 'required|string|max:50',
            'verified_name' => 'sometimes|nullable|string|max:255',
            'android_link' => 'sometimes|nullable|string|max:500',
            'ios_link' => 'sometimes|nullable|string|max:500',
            'website_url' => 'sometimes|nullable|string|max:500',
            'api_link' => 'sometimes|nullable|string|max:500',
            'login_link' => 'sometimes|nullable|string|max:500',
            'user_name' => 'sometimes|nullable|string|max:255',
            'password' => 'sometimes|nullable|string|max:255',
            'client_id' => 'sometimes|nullable|string|max:255',
            'client_secret' => 'sometimes|nullable|string|max:500',
            'secret' => 'sometimes|nullable|string|max:500',
            'products_link' => 'sometimes|nullable|string|max:500',
            'product_link' => 'sometimes|nullable|string|max:500',
            'auto_request_code' => 'sometimes|boolean',
            'code_method' => 'sometimes|in:SMS,VOICE',
            'ai_context' => 'sometimes|nullable|string',
            'ai_file' => 'sometimes|nullable||file|mimes:txt,text,md|extensions:md|max:2048',
            'order_confirmation_enabled' => 'sometimes|boolean',
            'ecommerce_platform' => 'sometimes|nullable|in:woocommerce,shopify,custom',
            'shopify_access_token' => 'sometimes|nullable|string',
            'api_confirm_url' => 'sometimes|nullable|url|max:500',
            'api_reject_url' => 'sometimes|nullable|url|max:500',
            'api_edit_url' => 'sometimes|nullable|url|max:500',
            'custom_api_key' => 'sometimes|nullable|string|max:255',
        ]);

        if ($request->filled('client_id') && empty($validated['user_name'])) {
            $validated['user_name'] = $request->input('client_id');
        }
        if ($request->filled('client_secret') && empty($validated['password'])) {
            $validated['password'] = $request->input('client_secret');
        } elseif ($request->filled('secret') && empty($validated['password'])) {
            $validated['password'] = $request->input('secret');
        }

        if ($request->has('product_link') && ! $request->has('products_link')) {
            $validated['products_link'] = $request->input('product_link');
        }

        $phoneNumberId = null;
        $metaResponseInfo = null;

        $verifiedName = $validated['verified_name']
            ?? ($user->restuarant_name ?: ($user->name ?: 'Restaurant'));

        if ($this->metaService->isConfigured()) {
            $addResult = $this->metaService->addPhoneNumber(
                phone: $validated['phone'],
                verifiedName: $verifiedName
            );

            if ($addResult['success']) {
                $phoneNumberId = $addResult['phone_number_id'] ?? null;

                $shouldSendCode = $request->boolean('auto_request_code', true);
                if ($phoneNumberId && $shouldSendCode) {
                    $codeMethod = $request->input('code_method', 'SMS');
                    $codeResult = $this->metaService->requestCode($phoneNumberId, $codeMethod);
                    $metaResponseInfo = [
                        'meta_registered' => true,
                        'phone_number_id' => $phoneNumberId,
                        'otp_sent' => $codeResult['success'],
                        'otp_message' => $codeResult['message'] ?? null,
                    ];
                } else {
                    $metaResponseInfo = [
                        'meta_registered' => true,
                        'phone_number_id' => $phoneNumberId,
                        'otp_sent' => false,
                    ];
                }
            } else {
                $metaResponseInfo = [
                    'meta_registered' => false,
                    'error' => $addResult['error_message'] ?? $addResult['message'] ?? 'Meta API error.',
                    'error_details' => $addResult['message'] ?? null,
                    'error_code' => $addResult['error_code'] ?? null,
                    'error_subcode' => $addResult['error_subcode'] ?? null,
                    'error_user_title' => $addResult['error_user_title'] ?? null,
                    'error_user_msg' => $addResult['error_user_msg'] ?? null,
                ];
            }
        }

        $aiFilePath = null;
        if ($request->hasFile('ai_file')) {
            $aiFilePath = $this->upload($request, 'ai_file', 'whats/ai_files');
        } elseif (isset($validated['ai_file']) && is_string($validated['ai_file'])) {
            $aiFilePath = $validated['ai_file'];
        }

        $orderConfirmationEnabled = $request->boolean('order_confirmation_enabled', false);
        if ($orderConfirmationEnabled) {
            WhatsItem::where('user_id', $user->id)->update(['order_confirmation_enabled' => false]);
        }

        $whatsItem = WhatsItem::create([
            'user_id' => $user->id,
            'phone' => $validated['phone'],
            'phone_number_id' => $phoneNumberId,
            'waba_id' => $this->metaService->getWabaId(),
            'access_token' => $this->metaService->getSystemUserToken(),
            'android_link' => $validated['android_link'] ?? null,
            'ios_link' => $validated['ios_link'] ?? null,
            'website_url' => $validated['website_url'] ?? null,
            'api_link' => $validated['api_link'] ?? null,
            'login_link' => $validated['login_link'] ?? null,
            'user_name' => $validated['user_name'] ?? null,
            'password' => $validated['password'] ?? null,
            'products_link' => $validated['products_link'] ?? null,
            'ai_context' => $validated['ai_context'] ?? null,
            'ai_file' => $aiFilePath,
            'phone_status' => 'pending_otp',
            'msg_number' => 0,
            'order_confirmation_enabled' => $orderConfirmationEnabled,
            'ecommerce_platform' => $validated['ecommerce_platform'] ?? 'woocommerce',
            'store_webhook_token' => bin2hex(random_bytes(16)),
            'shopify_access_token' => $validated['shopify_access_token'] ?? null,
        ]);

        return response()->json([
            'status' => true,
            'message' => 'WhatsApp number added successfully. Verification OTP has been initiated.',
            'data' => $whatsItem,
            'meta' => $metaResponseInfo,
        ], Response::HTTP_CREATED);
    }

    /**
     * Show a single WhatsApp item for the authenticated user.
     */
    public function show(Request $request, WhatsItem $whatsItem): JsonResponse
    {
        $this->authorizeItem($request->user(), $whatsItem);

        return response()->json([
            'status' => true,
            'data' => $whatsItem->makeVisible('user_data'),
        ]);
    }

    /**
     * Update an existing WhatsApp item.
     */
    public function update(Request $request, WhatsItem $whatsItem): JsonResponse
    {
        $this->authorizeItem($request->user(), $whatsItem);

        $validated = $request->validate([
            'android_link' => 'sometimes|nullable|string|max:500',
            'ios_link' => 'sometimes|nullable|string|max:500',
            'website_url' => 'sometimes|nullable|string|max:500',
            'api_link' => 'sometimes|nullable|string|max:500',
            'login_link' => 'sometimes|nullable|string|max:500',
            'user_name' => 'sometimes|nullable|string|max:255',
            'password' => 'sometimes|nullable|string|max:255',
            'client_id' => 'sometimes|nullable|string|max:255',
            'client_secret' => 'sometimes|nullable|string|max:500',
            'secret' => 'sometimes|nullable|string|max:500',
            'products_link' => 'sometimes|nullable|string|max:500',
            'product_link' => 'sometimes|nullable|string|max:500',
            'ai_context' => 'sometimes|nullable|string',
            'ai_file' => 'sometimes|nullable||file|mimes:txt,text,md|extensions:md|max:2048',
            'user_data' => 'sometimes|nullable',
            'order_confirmation_enabled' => 'sometimes|boolean',
            'ecommerce_platform' => 'sometimes|nullable|in:woocommerce,shopify,custom',
            'shopify_access_token' => 'sometimes|nullable|string',
            'api_confirm_url' => 'sometimes|nullable|url|max:500',
            'api_reject_url' => 'sometimes|nullable|url|max:500',
            'api_edit_url' => 'sometimes|nullable|url|max:500',
            'custom_api_key' => 'sometimes|nullable|string|max:255',
        ]);

        if ($request->filled('client_id') && empty($validated['user_name'])) {
            $validated['user_name'] = $request->input('client_id');
        }
        if ($request->filled('client_secret') && empty($validated['password'])) {
            $validated['password'] = $request->input('client_secret');
        } elseif ($request->filled('secret') && empty($validated['password'])) {
            $validated['password'] = $request->input('secret');
        }

        if ($request->has('product_link') && ! $request->has('products_link')) {
            $validated['products_link'] = $request->input('product_link');
        }

        if ($request->hasFile('ai_file')) {
            $updatedPath = $this->update_image($request, $whatsItem->ai_file, 'ai_file', 'whats/ai_files');
            if ($updatedPath) {
                $validated['ai_file'] = $updatedPath;
            }
        } elseif ($request->exists('ai_file') && is_string($request->input('ai_file'))) {
            $validated['ai_file'] = $request->input('ai_file');
        } else {
            unset($validated['ai_file']);
        }

        if ($request->has('user_data')) {
            $validated['user_data'] = $request->input('user_data');
        } elseif (array_key_exists('api_link', $validated) && filled($validated['api_link'])) {
            $validated['user_data'] = $whatsItem->fetchProductsPayloadFromApiLink($validated['api_link']);
        }

        if ($request->has('order_confirmation_enabled') && $request->boolean('order_confirmation_enabled')) {
            WhatsItem::where('user_id', $request->user()->id)
                ->where('id', '!=', $whatsItem->id)
                ->update(['order_confirmation_enabled' => false]);
            $validated['order_confirmation_enabled'] = true;

            if (empty($whatsItem->store_webhook_token)) {
                $validated['store_webhook_token'] = bin2hex(random_bytes(16));
            }
        }

        $whatsItem->update($validated);

        $fresh = $whatsItem->fresh()->makeVisible('user_data');
        $freshArray = $fresh->toArray();
        $freshArray['store_webhook_url'] = $fresh->getStoreWebhookUrl();
        $freshArray['client_id'] = $fresh->user_name;
        $freshArray['client_secret'] = $fresh->password;

        return response()->json([
            'status' => true,
            'message' => 'WhatsApp item updated successfully.',
            'data' => $freshArray,
        ]);
    }

    /**
     * Connect or verify Shopify credentials and generate access token.
     */
    public function connectShopify(Request $request, WhatsItem $whatsItem): JsonResponse
    {
        $this->authorizeItem($request->user(), $whatsItem);

        $validated = $request->validate([
            'website_url' => 'sometimes|nullable|string|max:500',
            'client_id' => 'sometimes|nullable|string|max:255',
            'user_name' => 'sometimes|nullable|string|max:255',
            'secret' => 'sometimes|nullable|string|max:500',
            'client_secret' => 'sometimes|nullable|string|max:500',
            'password' => 'sometimes|nullable|string|max:500',
            'access_token' => 'sometimes|nullable|string|max:500',
            'shopify_access_token' => 'sometimes|nullable|string|max:500',
            'order_confirmation_enabled' => 'sometimes|boolean',
        ]);

        $domain = $validated['website_url'] ?? $whatsItem->website_url;
        $clientId = $validated['client_id'] ?? ($validated['user_name'] ?? $whatsItem->user_name);
        $secret = $validated['access_token']
            ?? ($validated['shopify_access_token']
            ?? ($validated['secret']
            ?? ($validated['client_secret']
            ?? ($validated['password']
            ?? $whatsItem->shopify_access_token
            ?? $whatsItem->password))));

        /** @var EcommerceStoreService $storeService */
        $storeService = app(EcommerceStoreService::class);
        $result = $storeService->connectShopify($whatsItem, $domain, $clientId, $secret);

        if ($request->has('order_confirmation_enabled')) {
            $orderConfirmationEnabled = $request->boolean('order_confirmation_enabled');
            if ($orderConfirmationEnabled) {
                WhatsItem::where('user_id', $request->user()->id)
                    ->where('id', '!=', $whatsItem->id)
                    ->update(['order_confirmation_enabled' => false]);
            }
            $whatsItem->update([
                'order_confirmation_enabled' => $orderConfirmationEnabled,
            ]);
        }

        $fresh = $whatsItem->fresh();
        $freshArray = $fresh->toArray();
        $freshArray['store_webhook_url'] = $fresh->getStoreWebhookUrl();
        $freshArray['client_id'] = $fresh->user_name;
        $freshArray['client_secret'] = $fresh->password;

        return response()->json([
            'status' => $result['status'],
            'message' => $result['message'],
            'data' => $freshArray,
            'shopify' => $result,
        ], $result['status'] ? Response::HTTP_OK : Response::HTTP_BAD_REQUEST);
    }

    /**
     * Delete a WhatsApp item.
     * Also deregisters the phone number from Meta Cloud API and unsubscribes the WABA webhook if applicable.
     */
    public function destroy(Request $request, WhatsItem $whatsItem): JsonResponse
    {
        $this->authorizeItem($request->user(), $whatsItem);

        // 1. Deregister phone number from Meta Cloud API if registered
        if (! empty($whatsItem->phone_number_id)) {
            $token = ($whatsItem->token_type === 'customer' && ! empty($whatsItem->access_token))
                ? $whatsItem->access_token
                : null;

            $this->metaService->deregisterNumber($whatsItem->phone_number_id, $token);
        }

        // 2. If it is an Embedded Signup WABA and no other numbers use this WABA, unsubscribe app webhook
        if (! empty($whatsItem->customer_waba_id)) {
            $hasOtherNumbers = WhatsItem::where('customer_waba_id', $whatsItem->customer_waba_id)
                ->where('id', '!=', $whatsItem->id)
                ->exists();

            if (! $hasOtherNumbers && ! empty($whatsItem->access_token)) {
                app(EmbeddedSignupService::class)->unsubscribeAppFromWaba(
                    $whatsItem->customer_waba_id,
                    $whatsItem->access_token
                );
            }
        }

        // 3. Clear avatar cache & local files
        Cache::forget("whats_item_avatar_{$whatsItem->id}_{$whatsItem->phone_number_id}");

        if ($whatsItem->ai_file) {
            $this->deleteImage($whatsItem->ai_file);
        }

        // 4. Delete database record
        $whatsItem->delete();

        return response()->json([
            'status' => true,
            'message' => 'WhatsApp item deleted and deregistered from Meta successfully.',
        ]);
    }

    /**
     * Request verification OTP code for this WhatsApp item.
     */
    public function requestCode(Request $request, WhatsItem $whatsItem): JsonResponse
    {
        $user = $request->user();
        $this->authorizeItem($user, $whatsItem);

        $validated = $request->validate([
            'code_method' => 'sometimes|in:SMS,VOICE',
            'language' => 'sometimes|string|max:10',
        ]);

        if (empty($whatsItem->phone_number_id)) {
            $addResult = $this->metaService->addPhoneNumber(
                phone: $whatsItem->phone,
                verifiedName: $user->restuarant_name
            );

            if (! $addResult['success']) {
                return response()->json([
                    'status' => false,
                    'message' => 'Cannot request code: '.($addResult['message'] ?? 'Failed to add phone to Meta.'),
                ], Response::HTTP_BAD_REQUEST);
            }

            $whatsItem->update([
                'phone_number_id' => $addResult['phone_number_id'],
                'waba_id' => $this->metaService->getWabaId(),
                'access_token' => $whatsItem->access_token ?: $this->metaService->getSystemUserToken(),
            ]);
        }

        $codeMethod = $validated['code_method'] ?? 'SMS';
        $language = $validated['language'] ?? 'ar';

        $result = $this->metaService->requestCode($whatsItem->phone_number_id, $codeMethod, $language);

        if ($result['success']) {
            return response()->json([
                'status' => true,
                'message' => "Verification code sent to {$whatsItem->phone} via {$codeMethod}.",
                'data' => $result['data'] ?? [],
                'whats_item' => $whatsItem->fresh(),
            ]);
        }

        return response()->json([
            'status' => false,
            'message' => $result['message'] ?? 'Failed to send verification code.',
        ], Response::HTTP_BAD_REQUEST);
    }

    /**
     * Verify OTP code and register phone number on WhatsApp Cloud API.
     */
    public function verifyAndRegister(Request $request, WhatsItem $whatsItem): JsonResponse
    {
        $user = $request->user();
        $this->authorizeItem($user, $whatsItem);

        $validated = $request->validate([
            'code' => 'required|string|max:10',
            'pin' => 'required|string|size:6|regex:/^[0-9]+$/',
        ]);

        if (empty($whatsItem->phone_number_id)) {
            return response()->json([
                'status' => false,
                'message' => 'WhatsApp item does not have a phone_number_id from Meta. Request a code first.',
            ], Response::HTTP_BAD_REQUEST);
        }

        // 1. Verify OTP code
        $verifyResult = $this->metaService->verifyCode($whatsItem->phone_number_id, $validated['code']);

        if (! $verifyResult['success']) {
            return response()->json([
                'status' => false,
                'message' => $verifyResult['message'] ?? 'Invalid verification code.',
            ], Response::HTTP_BAD_REQUEST);
        }

        // 2. Register number on Cloud API using PIN
        $registerResult = $this->metaService->registerNumber($whatsItem->phone_number_id, $validated['pin']);

        if (! $registerResult['success']) {
            $whatsItem->update(['phone_status' => 'verified']);

            return response()->json([
                'status' => false,
                'message' => 'Code verified, but failed to register on Cloud API: '.($registerResult['message'] ?? ''),
                'phone_status' => 'verified',
                'data' => $whatsItem->fresh(),
            ], Response::HTTP_BAD_REQUEST);
        }

        // 3. Mark active and verified
        $whatsItem->update([
            'phone_status' => 'active',
            'phone_verified_at' => now(),
            'start_date' => now()->toDateString(),
            'end_date' => now()->addMonth()->toDateString(),
            'msg_number' => 1000,
            'access_token' => $whatsItem->access_token ?: $this->metaService->getSystemUserToken(),
        ]);

        // 4. Ensure broadcast template exists on Meta
        $this->metaService->ensureBroadcastTemplate($whatsItem);

        return response()->json([
            'status' => true,
            'message' => 'Phone number verified and registered on WhatsApp Cloud API successfully!',
            'data' => $whatsItem->fresh(),
        ]);
    }

    /**
     * Sync phone number status directly from Meta Graph API.
     */
    public function syncMetaStatus(Request $request, WhatsItem $whatsItem): JsonResponse
    {
        $this->authorizeItem($request->user(), $whatsItem);

        if (empty($whatsItem->phone_number_id)) {
            return response()->json([
                'status' => false,
                'message' => 'WhatsApp item does not have a phone_number_id from Meta.',
            ], Response::HTTP_BAD_REQUEST);
        }

        $details = $this->metaService->getPhoneNumberDetails($whatsItem->phone_number_id);

        if (! $details['success']) {
            return response()->json([
                'status' => false,
                'message' => $details['message'] ?? 'Failed to retrieve details from Meta.',
            ], Response::HTTP_BAD_REQUEST);
        }

        $metaData = $details['data'] ?? [];
        $codeStatus = $metaData['code_verification_status'] ?? null;
        $status = $metaData['status'] ?? null;

        if ($status === 'CONNECTED' || $codeStatus === 'VERIFIED') {
            $whatsItem->update([
                'phone_status' => 'active',
                'phone_verified_at' => $whatsItem->phone_verified_at ?: now(),
            ]);
        }

        return response()->json([
            'status' => true,
            'message' => 'Meta status synced successfully.',
            'data' => [
                'whats_item_id' => $whatsItem->id,
                'phone_status' => $whatsItem->fresh()->phone_status,
                'meta' => $metaData,
            ],
        ]);
    }

    /**
     * Request a WhatsApp subscription order for a WhatsItem.
     */
    public function requestSubscription(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'whats_item_id' => 'required|exists:whats_items,id',
            'package_id' => [
                'required',
                Rule::exists('packages', 'id')->where(function ($query) {
                    $query->whereIn('type', ['whats', 'all', 'confirmation_order']);
                }),
            ],
            'android_link' => 'sometimes|nullable|string|max:500',
            'ios_link' => 'sometimes|nullable|string|max:500',
            'website_url' => 'sometimes|nullable|string|max:500',
            'api_link' => 'sometimes|nullable|string|max:500',
            'login_link' => 'sometimes|nullable|string|max:500',
            'user_name' => 'sometimes|nullable|string|max:255',
            'password' => 'sometimes|nullable|string|max:255',
            'products_link' => 'sometimes|nullable|string|max:500',
            'ai_context' => 'sometimes|nullable|string',
            'ai_file' => 'sometimes|nullable||file|mimes:txt,text,md|extensions:md|max:2048',
        ], [
            'package_id.exists' => 'The selected package is invalid or not available for WhatsApp.',
        ]);

        $whatsItem = WhatsItem::where('user_id', $user->id)->findOrFail($validated['whats_item_id']);

        // Check if there is already a pending order for this WhatsApp item
        $pendingOrder = Order::where('whats_item_id', $whatsItem->id)
            ->where('status', 'pending')
            ->exists();

        if ($pendingOrder) {
            return response()->json([
                'status' => false,
                'message' => 'This WhatsApp number already has a pending subscription request awaiting approval.',
            ], Response::HTTP_CONFLICT);
        }

        // Update optional links and AI config on the WhatsApp item
        $itemUpdate = [];

        if ($request->has('android_link')) {
            $itemUpdate['android_link'] = $validated['android_link'] ?? null;
        }

        if ($request->has('ios_link')) {
            $itemUpdate['ios_link'] = $validated['ios_link'] ?? null;
        }

        if ($request->has('website_url')) {
            $itemUpdate['website_url'] = $validated['website_url'] ?? null;
        }

        if ($request->has('api_link')) {
            $itemUpdate['api_link'] = $validated['api_link'] ?? null;
        }

        if ($request->has('login_link')) {
            $itemUpdate['login_link'] = $validated['login_link'] ?? null;
        }

        if ($request->has('user_name')) {
            $itemUpdate['user_name'] = $validated['user_name'] ?? null;
        }

        if ($request->has('password')) {
            $itemUpdate['password'] = $validated['password'] ?? null;
        }

        if ($request->has('products_link')) {
            $itemUpdate['products_link'] = $validated['products_link'] ?? null;
        }

        if ($request->has('ai_context')) {
            $itemUpdate['ai_context'] = $validated['ai_context'] ?? null;
        }

        if ($request->hasFile('ai_file')) {
            $updatedPath = $this->update_image($request, $whatsItem->ai_file, 'ai_file', 'whats/ai_files');
            if ($updatedPath) {
                $itemUpdate['ai_file'] = $updatedPath;
            }
        } elseif ($request->exists('ai_file') && is_string($request->input('ai_file'))) {
            if ($whatsItem->ai_file && $whatsItem->ai_file !== $request->input('ai_file')) {
                $this->deleteImage($whatsItem->ai_file);
            }
            $itemUpdate['ai_file'] = $request->input('ai_file');
        }

        if (! empty($itemUpdate)) {
            $whatsItem->update($itemUpdate);
        }

        $package = Package::with(['discount', 'tax'])->findOrFail($validated['package_id']);

        $pricing = $this->calculatePackagePricing($package);
        $basePrice = $pricing['price'];
        $totalDiscount = $pricing['total_discount'];
        $totalTax = $pricing['total_tax'];
        $finalPrice = $pricing['final_price'];
        $msgs = (int) $package->msg_number;

        $order = Order::create([
            'package_id' => $package->id,
            'user_id' => $user->id,
            'total_discount' => $totalDiscount,
            'total_tax' => $totalTax,
            'price' => $basePrice,
            'final_price' => $finalPrice,
            'msgs' => $msgs,
            'status' => 'faild',
            'channel' => 'whatsapp',
            'is_template' => (bool) $package->is_template,
            'whats_item_id' => $whatsItem->id,
            'from' => null,
            'to' => null,
        ]);

        $paymobUrl = $this->getPaymobPaymentLink($order);

        Log::info('WhatsApp subscription requested', [
            'user_id' => $user->id,
            'whats_item_id' => $whatsItem->id,
            'order_id' => $order->id,
        ]);

        return response()->json([
            'status' => true,
            'message' => 'Subscription request submitted. Please complete payment.',
            'data' => [
                'order_id' => $order->id,
                'whats_item_id' => $whatsItem->id,
                'phone' => $whatsItem->phone,
                'package' => [
                    'id' => $package->id,
                    'name' => $package->name,
                    'msg_number' => $msgs,
                    'months' => $package->months,
                ],
                'price' => round($basePrice, 2),
                'total_discount' => round($totalDiscount, 2),
                'total_tax' => round($totalTax, 2),
                'final_price' => round($finalPrice, 2),
                'status' => $order->status,
                'whats_item' => $whatsItem->fresh(),
                'payment_url' => $paymobUrl,
                'paymob_url' => $paymobUrl,
            ],
        ], Response::HTTP_CREATED);
    }

    public function directSubscription(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'whats_item_id' => 'required|exists:whats_items,id',
        ]);

        $whatsItem = WhatsItem::where('user_id', $user->id)->findOrFail($validated['whats_item_id']);

        // Update optional links and AI config on the WhatsApp item
        $itemUpdate = [
            'msg_number' => 30000,
            'start_date' => now(),
            'end_date' => now()->addDays(30),
            'phone_status' => 'verified',
            'phone_verified_at' => now(),
        ];

        if (! empty($itemUpdate)) {
            $whatsItem->update($itemUpdate);
        }

        return response()->json([
            'status' => true,
            'message' => 'YOU SUBSCRIPED SUCCESS.',
        ], Response::HTTP_CREATED);
    }

    public function unSubscription(Request $request): JsonResponse
    {
        $user = $request->user();

        if (empty($user->facebook_access_token)) {
            return response()->json([
                'status' => false,
                'message' => 'Your account is not linked to Facebook/Instagram. Please login via Facebook/Instagram first.',
            ], Response::HTTP_FORBIDDEN);
        }

        $validated = $request->validate([
            'whats_item_id' => 'required|exists:whats_items,id',
        ]);

        // Find or create InstagramItem

        $whatsItem = WhatsItem::where('user_id', $user->id)->findOrFail($validated['whats_item_id']);

        $itemUpdate = [
            'msg_number' => 0,
            'start_date' => null,
            'end_date' => null,
        ];

        $whatsItem->update($itemUpdate);

        return response()->json([
            'status' => true,
            'message' => 'YOU SUBSCRIPED SUCCESS.',
        ], Response::HTTP_CREATED);
    }

    /**
     * Get user's WhatsApp items with template subscription status.
     */
    public function templateStatusItems(Request $request): JsonResponse
    {
        $user = $request->user();
        $today = Carbon::today()->toDateString();

        $items = WhatsItem::where('user_id', $user->id)
            ->latest()
            ->get()
            ->map(function (WhatsItem $item) use ($today) {
                $hasActiveDates = ! empty($item->t_start_date) && ! empty($item->t_end_date)
                    && $item->t_start_date->toDateString() <= $today
                    && $item->t_end_date->toDateString() >= $today;

                $isPackageActive = $hasActiveDates && ((int) $item->t_msg_number > 0);

                return [
                    'id' => $item->id,
                    'phone' => $item->phone,
                    'is_package_active' => $isPackageActive,
                    't_msg_number' => (int) $item->t_msg_number,
                    't_start_date' => $item->t_start_date?->toDateString(),
                    't_end_date' => $item->t_end_date?->toDateString(),
                    'phone_status' => $item->phone_status,
                ];
            });

        return response()->json([
            'status' => true,
            'data' => $items,
        ]);
    }

    /**
     * Authorize that the WhatsItem belongs to the authenticated user.
     */
    private function authorizeItem(mixed $user, WhatsItem $whatsItem): void
    {
        abort_if(
            $whatsItem->user_id !== $user->id,
            Response::HTTP_NOT_FOUND,
            'WhatsApp item not found for this user.'
        );
    }
}
