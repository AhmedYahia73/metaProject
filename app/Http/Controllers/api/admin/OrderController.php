<?php

namespace App\Http\Controllers\api\admin;

use App\Http\Controllers\Controller;
use App\Models\InstagramItem;
use App\Models\MessengerAccount;
use App\Models\Order;
use App\Models\Package;
use App\Models\TelegramAccount;
use App\Models\User;
use App\Services\MetaPageTokenService;
use App\trait\image;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class OrderController extends Controller
{
    use image;

    /**
     * Display a listing of orders (paginated).
     *
     * @queryParam page integer The page number. Example: 1
     * @queryParam per_page integer Number of orders per page (default: 15). Example: 15
     * @queryParam user_id integer Filter orders by user ID. Example: 1
     * @queryParam package_id integer Filter orders by package ID. Example: 2
     * @queryParam search string Search by order ID, customer name, or phone. Example: Ahmed
     * @queryParam paginate boolean Whether to paginate the results (default: true). Example: true
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'page' => 'sometimes|integer|min:1',
            'per_page' => 'sometimes|integer|min:1|max:100',
            'user_id' => 'sometimes|exists:users,id',
            'package_id' => 'sometimes|exists:packages,id',
            'search' => 'sometimes|string|max:255',
            'paginate' => 'sometimes|boolean',
            'status' => 'sometimes|in:pending,approved,rejected',
            'channel' => 'sometimes|in:whatsapp,messenger,instagram,telegram',
        ]);

        $query = Order::with(['package:id,name', 'user:id,name,phone',
            'whatsItem:id,phone', 'messengerAccount:id,page_name', 'instagramItem:id,username,name',
            'telegramAccount:id,bot_name,bot_username', 'tiktokAccount:id,username'])->latest();

        if ($request->filled('user_id')) {
            $query->where('user_id', $request->user_id);
        }

        if ($request->filled('package_id')) {
            $query->where('package_id', $request->package_id);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        } else {
            $query->whereNotIn('status', ['faild', 'failed']);
        }

        if ($request->filled('channel')) {
            $query->where('channel', $request->channel);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('id', $search)
                    ->orWhereHas('user', function ($uq) use ($search) {
                        $uq->where('name', 'like', "%{$search}%")
                            ->orWhere('phone', 'like', "%{$search}%");
                    });
            });
        }

        $isPaginated = $request->boolean('paginate', true);
        $perPage = $request->integer('per_page', 15);

        $transform = function ($order) {
            return [
                'id' => $order->id,
                'package_name' => $order->package?->name,
                'user_name' => $order->user?->name,
                'user_phone' => $order->user?->phone,
                'total_discount' => (float) $order->total_discount,
                'total_tax' => (float) $order->total_tax,
                'price' => (float) $order->price,
                'final_price' => (float) $order->final_price,
                'msgs' => (int) $order->msgs,
                'from' => $order->from ? Carbon::parse($order->from)->toDateString() : null,
                'to' => $order->to ? Carbon::parse($order->to)->toDateString() : null,
                'status' => $order->status,
                'channel' => $order->channel,
                'whats_item' => $order->whatsItem ? [
                    'id' => $order->whatsItem->id,
                    'phone' => $order->whatsItem->phone,
                ] : null,
                'messengerAccount' => $order->messengerAccount ? [
                    'id' => $order->messengerAccount->id,
                    'page_name' => $order->messengerAccount->page_name,
                ] : null,
                'instagram_item' => $order->instagramItem ? [
                    'id' => $order->instagramItem->id,
                    'username' => $order->instagramItem->username,
                    'name' => $order->instagramItem->name,
                ] : null,
                'telegram_account' => $order->telegramAccount ? [
                    'id' => $order->telegramAccount->id,
                    'bot_name' => $order->telegramAccount->bot_name,
                    'bot_username' => $order->telegramAccount->bot_username,
                ] : null,
            ];
        };

        if ($isPaginated) {
            $orders = $query->paginate($perPage);
            $orders->through($transform);

            return response()->json([
                'status' => true,
                'data' => $orders,
                'pagination' => [
                    'current_page' => $orders->currentPage(),
                    'last_page' => $orders->lastPage(),
                    'per_page' => $orders->perPage(),
                    'total' => $orders->total(),
                    'from' => $orders->firstItem(),
                    'to' => $orders->lastItem(),
                    'has_more' => $orders->hasMorePages(),
                ],
            ]);
        }

        $orders = $query->get()->map($transform);

        return response()->json([
            'status' => true,
            'data' => $orders,
        ]);
    }

    /**
     * Store a newly created order with automated calculations.
     */
    // public function store(Request $request): JsonResponse
    // {
    //     $validated = $request->validate([
    //         'user_id' => 'required|exists:users,id',
    //         'from' => 'required|date',
    //         'package_id' => 'required_without:packag_id|nullable|exists:packages,id',
    //     ]);

    //     $packageId = $validated['package_id'] ?? $validated['packag_id'];
    //     $package = Package::with(['discount', 'tax'])->findOrFail($packageId);
    //     $user = User::findOrFail($validated['user_id']);

    //     $basePrice = (float) $package->price;
    //     $fromDate = Carbon::parse($validated['from']);

    //     // 1. Check and calculate discount
    //     $totalDiscount = 0.0;
    //     $discount = $package->discount;

    //     if ($discount) {
    //         $isWithinPeriod = true;

    //         if ($discount->from && $fromDate->lt(Carbon::parse($discount->from)->startOfDay())) {
    //             $isWithinPeriod = false;
    //         }

    //         if ($discount->to && $fromDate->gt(Carbon::parse($discount->to)->endOfDay())) {
    //             $isWithinPeriod = false;
    //         }

    //         if ($isWithinPeriod) {
    //             if ($discount->type === 'percentage') {
    //                 $totalDiscount = ($basePrice * (float) $discount->amount) / 100;
    //             } else {
    //                 $totalDiscount = (float) $discount->amount;
    //             }

    //             // Discount cannot exceed base price
    //             $totalDiscount = min($totalDiscount, $basePrice);
    //         }
    //     }

    //     // 2. Calculate tax on the price after discount
    //     $priceAfterDiscount = max(0.0, $basePrice - $totalDiscount);
    //     $totalTax = 0.0;
    //     $tax = $package->tax;

    //     if ($tax) {
    //         if ($tax->type === 'percentage') {
    //             $totalTax = ($priceAfterDiscount * (float) $tax->amount) / 100;
    //         } else {
    //             $totalTax = (float) $tax->amount;
    //         }
    //     }

    //     // 3. Final price = package price - total discount + total tax
    //     $finalPrice = $basePrice - $totalDiscount + $totalTax;

    //     // 4. End date 'to' = from + package months
    //     $months = max(1, (int) $package->months);
    //     $toDate = $fromDate->copy()->addMonths($months);

    //     // 5. Total messages = package months * msg_number
    //     $msgs = (int) $package->msg_number;

    //     // 6. Save order
    //     $order = Order::create([
    //         'package_id' => $package->id,
    //         'user_id' => $user->id,
    //         'total_discount' => round($totalDiscount, 2),
    //         'total_tax' => round($totalTax, 2),
    //         'price' => round($basePrice, 2),
    //         'final_price' => round($finalPrice, 2),
    //         'from' => $fromDate->toDateString(),
    //         'to' => $toDate->toDateString(),
    //         'msgs' => $msgs,
    //     ]);

    //     // Increment user's message quota
    //     $user->increment('msg_number', $msgs);

    //     $order->load(['package:id,name', 'user:id,name,phone']);

    //     return response()->json([
    //         'status' => true,
    //         'message' => 'Order created successfully.',
    //         'data' => [
    //             'id' => $order->id,
    //             'package_id' => $order->package_id,
    //             'package_name' => $order->package?->name,
    //             'total_discount' => (float) $order->total_discount,
    //             'total_tax' => (float) $order->total_tax,
    //             'price' => (float) $order->price,
    //             'final_price' => (float) $order->final_price,
    //             'user_id' => $order->user_id,
    //             'user_name' => $order->user?->name,
    //             'user_phone' => $order->user?->phone,
    //             'msgs' => (int) $order->msgs,
    //             'from' => $order->from ? Carbon::parse($order->from)->toDateString() : null,
    //             'to' => $order->to ? Carbon::parse($order->to)->toDateString() : null,
    //         ],
    //     ], Response::HTTP_CREATED);
    // }

    /**
     * Return lists of users (id, name) and packages (id, name[en]) for selects.
     */
    public function lists(): JsonResponse
    {
        $users = User::select('id', 'name')->latest()->get();

        $packages = Package::select('id', 'name')->latest()->get()->map(function ($package) {
            $nameEn = is_array($package->name)
                ? ($package->name['en'] ?? reset($package->name))
                : $package->name;

            return [
                'id' => $package->id,
                'name' => $nameEn,
            ];
        });

        return response()->json([
            'status' => true,
            'data' => [
                'users' => $users,
                'packages' => $packages,
            ],
        ]);
    }

    /**
     * Display a specific order.
     */
    public function show(Order $order): JsonResponse
    {
        $order->load(['package:id,name', 'user:id,name,phone', 'whatsItem:id,phone', 'messengerAccount:id,page_name', 'instagramItem:id,username,name']);

        return response()->json([
            'status' => true,
            'data' => [
                'id' => $order->id,
                'package_id' => $order->package_id,
                'package_name' => $order->package?->name,
                'total_discount' => (float) $order->total_discount,
                'total_tax' => (float) $order->total_tax,
                'price' => (float) $order->price,
                'final_price' => (float) $order->final_price,
                'user_id' => $order->user_id,
                'user_name' => $order->user?->name,
                'user_phone' => $order->user?->phone,
                'msgs' => (int) $order->msgs,
                'from' => $order->from ? Carbon::parse($order->from)->toDateString() : null,
                'to' => $order->to ? Carbon::parse($order->to)->toDateString() : null,
                'status' => $order->status,
                'channel' => $order->channel,
                'messenger_account_id' => $order->messenger_account_id,
                'whats_item_id' => $order->whats_item_id,
                'instagram_item_id' => $order->instagram_item_id,
                'whats_item' => $order->whatsItem ? [
                    'id' => $order->whatsItem->id,
                    'phone' => $order->whatsItem->phone,
                ] : null,
                'messenger_account' => $order->messengerAccount ? [
                    'id' => $order->messengerAccount->id,
                    'page_name' => $order->messengerAccount->page_name,
                ] : null,
                'instagram_item' => $order->instagramItem ? [
                    'id' => $order->instagramItem->id,
                    'username' => $order->instagramItem->username,
                    'name' => $order->instagramItem->name,
                ] : null,
                'telegram_account' => $order->telegramAccount ? [
                    'id' => $order->telegramAccount->id,
                    'bot_name' => $order->telegramAccount->bot_name,
                    'bot_username' => $order->telegramAccount->bot_username,
                ] : null,
                'tiktok_account' => $order->tiktokAccount ? [
                    'id' => $order->tiktokAccount->id,
                    'username' => $order->tiktokAccount->username,
                ] : null,
                'created_at' => $order->created_at,
            ],
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Order Status Actions
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Approve a pending order.
     *
     * - Sets from = today, to = today + package.months, status = approved.
     * - For Messenger orders: activates the MessengerAccount and subscribes the page.
     * - For Instagram orders: activates the InstagramItem and adds message quota.
     * - For WhatsApp orders: increments the whatsItem's msg_number quota.
     */
    public function approve(Request $request, Order $order): JsonResponse
    {
        if (! $order->isPending()) {
            return response()->json([
                'status' => false,
                'message' => "Order #{$order->id} is already {$order->status} and cannot be approved.",
            ], Response::HTTP_CONFLICT);
        }

        $validated = $request->validate([
            'ai_context' => 'sometimes|nullable|string',
            'ai_file' => $request->hasFile('ai_file')
                ? 'sometimes|nullable|file|mimes:txt,text,md|extensions:md|max:2048'
                : 'sometimes|nullable|string',
            'website_url' => 'sometimes|nullable|string|max:500',
        ]);

        $package = Package::findOrFail($order->package_id);
        $fromDate = Carbon::today();
        $months = max(1, (int) $package->months);
        $toDate = $fromDate->copy()->addMonths($months);

        $order->update([
            'status' => 'approved',
            'from' => $fromDate->toDateString(),
            'to' => $toDate->toDateString(),
        ]);

        $activationResult = [];

        if ($order->isMessenger()) {
            /** @var MessengerAccount|null $account */
            $account = $order->messengerAccount;

            if ($account) {
                $accountUpdate = ['status' => 'active'];

                if ($request->has('ai_context')) {
                    $accountUpdate['ai_context'] = $validated['ai_context'] ?? null;
                }

                if ($request->has('website_url')) {
                    $accountUpdate['website_url'] = $validated['website_url'] ?? null;
                }

                if ($request->hasFile('ai_file')) {
                    $uploadedPath = $this->upload($request, 'ai_file', 'messenger/ai_files');
                    if ($uploadedPath) {
                        $accountUpdate['ai_file'] = $uploadedPath;
                    }
                } elseif ($request->has('ai_file') && is_string($request->input('ai_file'))) {
                    $accountUpdate['ai_file'] = $request->input('ai_file');
                }

                $msgsToAdd = $order->msgs ?: (int) $package->msg_number;
                $accountUpdate['msg_number'] = ((int) $account->msg_number) + $msgsToAdd;
                $accountUpdate['start_date'] = $fromDate->toDateString();
                $accountUpdate['end_date'] = $toDate->toDateString();

                $account->update($accountUpdate);

                // Subscribe the Facebook Page to receive messages & comments via our webhook
                $subscribed = app(MetaPageTokenService::class)->subscribeFacebookPage(
                    $account->page_id,
                    $account->page_access_token
                );

                $activationResult = [
                    'messenger_page_id' => $account->page_id,
                    'messenger_page_name' => $account->page_name,
                    'messenger_subscribed' => $subscribed,
                    'webhook_url' => url('/api/messenger-webhook'),
                    'verify_token' => $account->verify_token,
                    'msg_number' => $account->msg_number,
                    'start_date' => $account->fresh()->start_date?->toDateString(),
                    'end_date' => $account->fresh()->end_date?->toDateString(),
                    'website_url' => $account->fresh()->website_url,
                ];
            }
        } elseif ($order->isInstagram()) {
            /** @var InstagramItem|null $instagramItem */
            $instagramItem = $order->instagramItem;

            if ($instagramItem) {
                $itemUpdate = ['status' => 'active'];

                if ($request->has('ai_context')) {
                    $itemUpdate['ai_context'] = $validated['ai_context'] ?? null;
                }

                if ($request->has('website_url')) {
                    $itemUpdate['website_url'] = $validated['website_url'] ?? null;
                }

                if ($request->hasFile('ai_file')) {
                    $uploadedPath = $this->upload($request, 'ai_file', 'instagram/ai_files');
                    if ($uploadedPath) {
                        $itemUpdate['ai_file'] = $uploadedPath;
                    }
                } elseif ($request->has('ai_file') && is_string($request->input('ai_file'))) {
                    $itemUpdate['ai_file'] = $request->input('ai_file');
                }

                $msgsToAdd = $order->msgs ?: (int) $package->msg_number;
                $itemUpdate['msg_number'] = ((int) $instagramItem->msg_number) + $msgsToAdd;
                $itemUpdate['start_date'] = $fromDate->toDateString();
                $itemUpdate['end_date'] = $toDate->toDateString();

                $instagramItem->update($itemUpdate);

                // Subscribe Instagram Business Account & connected Page to webhook events
                if ($instagramItem->access_token) {
                    app(MetaPageTokenService::class)->subscribeInstagramAccount(
                        $instagramItem->instagram_id,
                        $instagramItem->access_token,
                        $instagramItem->page_id
                    );
                }

                $activationResult = [
                    'instagram_item_id' => $instagramItem->id,
                    'instagram_id' => $instagramItem->instagram_id,
                    'username' => $instagramItem->username,
                    'webhook_url' => url('/api/instagram-webhook'),
                    'verify_token' => $instagramItem->verify_token,
                    'msg_number' => $instagramItem->fresh()->msg_number,
                    'start_date' => $instagramItem->fresh()->start_date?->toDateString(),
                    'end_date' => $instagramItem->fresh()->end_date?->toDateString(),
                    'ai_context' => $instagramItem->fresh()->ai_context,
                    'ai_file' => $instagramItem->fresh()->ai_file,
                    'website_url' => $instagramItem->fresh()->website_url,
                ];
            }
        } elseif ($order->isTelegram()) {
            /** @var TelegramAccount|null $telegramAccount */
            $telegramAccount = $order->telegramAccount;

            if ($telegramAccount) {
                $accountUpdate = ['status' => 'active'];

                if ($request->has('ai_context')) {
                    $accountUpdate['ai_context'] = $validated['ai_context'] ?? null;
                }

                if ($request->has('website_url')) {
                    $accountUpdate['website_url'] = $validated['website_url'] ?? null;
                }

                if ($request->hasFile('ai_file')) {
                    $uploadedPath = $this->upload($request, 'ai_file', 'telegram/ai_files');
                    if ($uploadedPath) {
                        $accountUpdate['ai_file'] = $uploadedPath;
                    }
                } elseif ($request->has('ai_file') && is_string($request->input('ai_file'))) {
                    $accountUpdate['ai_file'] = $request->input('ai_file');
                }

                $msgsToAdd = $order->msgs ?: (int) $package->msg_number;
                $accountUpdate['msg_number'] = ((int) $telegramAccount->msg_number) + $msgsToAdd;
                $accountUpdate['start_date'] = $fromDate->toDateString();
                $accountUpdate['end_date'] = $toDate->toDateString();

                $telegramAccount->update($accountUpdate);

                $activationResult = [
                    'telegram_account_id' => $telegramAccount->id,
                    'bot_id' => $telegramAccount->bot_id,
                    'bot_username' => $telegramAccount->bot_username,
                    'webhook_url' => url("/api/telegram-webhook/{$telegramAccount->id}"),
                    'msg_number' => $telegramAccount->fresh()->msg_number,
                    'start_date' => $telegramAccount->fresh()->start_date?->toDateString(),
                    'end_date' => $telegramAccount->fresh()->end_date?->toDateString(),
                    'ai_context' => $telegramAccount->fresh()->ai_context,
                    'ai_file' => $telegramAccount->fresh()->ai_file,
                    'website_url' => $telegramAccount->fresh()->website_url,
                ];
            }
        } elseif ($order->isTikTok()) {
            /** @var TikTokAccount|null $tiktokAccount */
            $tiktokAccount = $order->tiktokAccount;

            if ($tiktokAccount) {
                $accountUpdate = ['status' => 'active'];

                if ($request->has('ai_context')) {
                    $accountUpdate['ai_context'] = $validated['ai_context'] ?? null;
                }

                if ($request->has('website_url')) {
                    $accountUpdate['website_url'] = $validated['website_url'] ?? null;
                }

                if ($request->hasFile('ai_file')) {
                    $uploadedPath = $this->upload($request, 'ai_file', 'tiktok/ai_files');
                    if ($uploadedPath) {
                        $accountUpdate['ai_file'] = $uploadedPath;
                    }
                } elseif ($request->has('ai_file') && is_string($request->input('ai_file'))) {
                    $accountUpdate['ai_file'] = $request->input('ai_file');
                }

                $msgsToAdd = $order->msgs ?: (int) $package->msg_number;
                $accountUpdate['msg_number'] = ((int) $tiktokAccount->msg_number) + $msgsToAdd;
                $accountUpdate['start_date'] = $fromDate->toDateString();
                $accountUpdate['end_date'] = $toDate->toDateString();

                $tiktokAccount->update($accountUpdate);

                $activationResult = [
                    'tiktok_account_id' => $tiktokAccount->id,
                    'username' => $tiktokAccount->username,
                    'webhook_url' => url("/api/tiktok-webhook/{$tiktokAccount->id}"),
                    'msg_number' => $tiktokAccount->fresh()->msg_number,
                    'start_date' => $tiktokAccount->fresh()->start_date?->toDateString(),
                    'end_date' => $tiktokAccount->fresh()->end_date?->toDateString(),
                    'ai_context' => $tiktokAccount->fresh()->ai_context,
                    'ai_file' => $tiktokAccount->fresh()->ai_file,
                    'website_url' => $tiktokAccount->fresh()->website_url,
                ];
            }

        } else {
            // WhatsApp: message quota and optional ai_context / ai_file / website_url
            $whatsItem = $order->whatsItem;
            $msgsToAdd = $order->msgs ?: (int) $package->msg_number;

            if ($whatsItem) {
                $isConfirmationOrder = $package->type === 'confirmation_order';
                if ($isConfirmationOrder) {
                    $whatsItemUpdate = [
                        'order_start_date' => $fromDate->toDateString(),
                        'order_end_date' => $toDate->toDateString(),
                        'phone_status' => 'active',
                    ];
                } elseif ($order->is_template) {
                    $whatsItemUpdate = [
                        't_start_date' => $fromDate->toDateString(),
                        't_end_date' => $toDate->toDateString(),
                        'phone_status' => 'active',
                    ];
                } else {
                    $whatsItemUpdate = [
                        'start_date' => $fromDate->toDateString(),
                        'end_date' => $toDate->toDateString(),
                        'phone_status' => 'active',
                    ];
                }

                if ($request->has('ai_context')) {
                    $whatsItemUpdate['ai_context'] = $validated['ai_context'] ?? null;
                }

                if ($request->has('website_url')) {
                    $whatsItemUpdate['website_url'] = $validated['website_url'] ?? null;
                }

                if ($request->hasFile('ai_file')) {
                    $uploadedPath = $this->upload($request, 'ai_file', 'whats/ai_files');
                    if ($uploadedPath) {
                        $whatsItemUpdate['ai_file'] = $uploadedPath;
                    }
                } elseif ($request->has('ai_file') && is_string($request->input('ai_file'))) {
                    $whatsItemUpdate['ai_file'] = $request->input('ai_file');
                }

                if ($isConfirmationOrder) {
                    $whatsItemUpdate['order_msg'] = ((int) $whatsItem->order_msg) + $msgsToAdd;
                } elseif ($order->is_template) {
                    $whatsItemUpdate['t_msg_number'] = ((int) $whatsItem->t_msg_number) + $msgsToAdd;
                } else {
                    $whatsItemUpdate['msg_number'] = ((int) $whatsItem->msg_number) + $msgsToAdd;
                }
                $whatsItem->update($whatsItemUpdate);

                $freshItem = $whatsItem->fresh();
                $activationResult = [
                    'whats_item_id' => $whatsItem->id,
                    'phone' => $whatsItem->phone,
                    'whatsapp_msgs_added' => $msgsToAdd,
                    'is_template' => (bool) $order->is_template,
                    'is_confirmation_order' => $isConfirmationOrder,
                    'msg_number' => $freshItem->msg_number,
                    't_msg_number' => $freshItem->t_msg_number,
                    'order_msg' => $freshItem->order_msg,
                    'start_date' => $freshItem->start_date?->toDateString(),
                    'end_date' => $freshItem->end_date?->toDateString(),
                    't_start_date' => $freshItem->t_start_date?->toDateString(),
                    't_end_date' => $freshItem->t_end_date?->toDateString(),
                    'order_start_date' => $freshItem->order_start_date?->toDateString(),
                    'order_end_date' => $freshItem->order_end_date?->toDateString(),
                    'ai_context' => $freshItem->ai_context,
                    'ai_file' => $freshItem->ai_file,
                    'website_url' => $freshItem->website_url,
                ];
            } else {
                $activationResult = [
                    'whatsapp_msgs_added' => $msgsToAdd,
                ];
            }
        }

        Log::info("Order #{$order->id} approved", [
            'channel' => $order->channel,
            'user_id' => $order->user_id,
            'from' => $fromDate->toDateString(),
            'to' => $toDate->toDateString(),
        ]);

        return response()->json([
            'status' => true,
            'message' => "Order #{$order->id} approved successfully.",
            'data' => [
                'order_id' => $order->id,
                'status' => 'approved',
                'channel' => $order->channel,
                'from' => $fromDate->toDateString(),
                'to' => $toDate->toDateString(),
                'activation' => $activationResult,
            ],
        ]);
    }

    /**
     * Reject a pending order.
     *
     * - Sets status = rejected.
     * - For Messenger orders: keeps the MessengerAccount as disabled (audit trail).
     */
    public function reject(Request $request, Order $order): JsonResponse
    {
        if (! $order->isPending()) {
            return response()->json([
                'status' => false,
                'message' => "Order #{$order->id} is already {$order->status} and cannot be rejected.",
            ], Response::HTTP_CONFLICT);
        }

        $request->validate([
            'reason' => 'sometimes|nullable|string|max:500',
        ]);

        $order->update(['status' => 'rejected']);

        // Keep MessengerAccount as disabled — acts as audit trail
        // The user can submit a new request with a different package

        Log::info("Order #{$order->id} rejected", [
            'channel' => $order->channel,
            'user_id' => $order->user_id,
            'reason' => $request->input('reason'),
        ]);

        return response()->json([
            'status' => true,
            'message' => "Order #{$order->id} rejected.",
            'data' => [
                'order_id' => $order->id,
                'status' => 'rejected',
                'reason' => $request->input('reason'),
            ],
        ]);
    }
}
