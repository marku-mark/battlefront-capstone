<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BranchController;
use App\Http\Controllers\Api\V1\CartController;
use App\Http\Controllers\Api\V1\CartItemController;
use App\Http\Controllers\Api\V1\ChatbotController;
use App\Http\Controllers\Api\V1\CheckoutController;
use App\Http\Controllers\Api\V1\CustomerPasswordController;
use App\Http\Controllers\Api\V1\CustomerReturnRequestController;
use App\Http\Controllers\Api\V1\EmailVerificationController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\OrderCancellationController;
use App\Http\Controllers\Api\V1\OrderCancellationRequestController;
use App\Http\Controllers\Api\V1\OrderController;
use App\Http\Controllers\Api\V1\OrderPaymentProofController;
use App\Http\Controllers\Api\V1\OrderPaymentRetryController;
use App\Http\Controllers\Api\V1\PcBuildController;
use App\Http\Controllers\Api\V1\PcBuilderController;
use App\Http\Controllers\Api\V1\ProductController;
use App\Http\Controllers\Api\V1\ProductDwellController;
use App\Http\Controllers\Api\V1\ProfileController;
use App\Http\Controllers\Api\V1\PushDeviceController;
use App\Http\Controllers\Api\V1\RecommendationController;
use App\Http\Controllers\Api\V1\WishlistController;
use App\Http\Controllers\CustomerRefundProofController;
use App\Http\Controllers\DeliveryLocationController;
use App\Http\Controllers\DeliveryQuoteController;
use App\Http\Controllers\PayMongoWebhookController;
use App\Http\Controllers\ProductViewController;
use App\Http\Controllers\RecommendationInteractionController;
use App\Http\Middleware\AuthorizeApiChatbot;
use App\Http\Middleware\AuthorizeApiCustomerOrGuest;
use App\Http\Middleware\AuthorizeApiRecommendations;
use Illuminate\Support\Facades\Route;

Route::post('paymongo/webhook', PayMongoWebhookController::class)->name('paymongo.webhook');

// Version 1 endpoints: (note: mobile is customer-centric only it's exclude administration responsibility/operations.)
Route::prefix('v1')
    ->name('api.v1.')
    ->middleware('throttle:api-v1')
    ->group(function (): void {
        Route::get('health', fn () => response()->json([
            'data' => ['status' => 'ok'],
        ]))->name('health');

        // authentication
        Route::post('auth/register', [AuthController::class, 'register'])
            ->middleware('throttle:registration')->name('auth.register');
        Route::post('auth/login', [AuthController::class, 'login'])
            ->middleware('throttle:login')->name('auth.login');
        Route::post('auth/email/verify', [EmailVerificationController::class, 'verify'])
            ->middleware('throttle:30,1')->name('auth.email.verify');
        Route::post('auth/email/resend', [EmailVerificationController::class, 'resend'])
            ->middleware('throttle:30,1')->name('auth.email.resend');

        // products
        Route::get('products', [ProductController::class, 'index'])->name('products.index');
        Route::get('products/filters', [ProductController::class, 'filters'])->name('products.filters');
        Route::get('products/{product}', [ProductController::class, 'show'])
            ->whereNumber('product')->name('products.show');
        Route::post('products/{product}/view', [ProductViewController::class, 'store'])
            ->middleware([AuthorizeApiRecommendations::class, 'throttle:60,1'])->whereNumber('product')->name('products.view');
        Route::post('products/{product}/dwell', ProductDwellController::class)
            ->middleware([AuthorizeApiRecommendations::class, 'throttle:60,1'])->whereNumber('product')->name('products.dwell');

        // branch
        Route::middleware(AuthorizeApiCustomerOrGuest::class)->group(function (): void {
            Route::get('pc-builder', [PcBuilderController::class, 'index'])->name('pc-builder.index');
            Route::post('pc-builder/options', [PcBuilderController::class, 'options'])->middleware('throttle:30,1')->name('pc-builder.options');
            Route::post('pc-builder/validate', [PcBuilderController::class, 'validate'])->middleware('throttle:30,1')->name('pc-builder.validate');
            Route::get('pc-builds/shared/{token}', [PcBuildController::class, 'showShared'])->whereUuid('token')->name('pc-builds.shared.show');
        });

        Route::get('branches', [BranchController::class, 'index'])->name('branches.index');

        // recommendations
        Route::middleware(AuthorizeApiRecommendations::class)->group(function (): void {
            Route::get('recommendations', [RecommendationController::class, 'feed'])->name('recommendations.feed');
            Route::post('recommendations/interactions', RecommendationInteractionController::class)
                ->name('recommendations.interactions.store');
        });

        // chatbot
        Route::post('chatbot', [ChatbotController::class, 'store'])
            ->middleware([AuthorizeApiChatbot::class, 'throttle:chatbot'])->name('chatbot.store');

        // auth customers endpoint
        Route::middleware(['auth:sanctum', 'can:use-customer-cart'])->group(function (): void {
            Route::prefix('pc-builds')->name('pc-builds.')->group(function (): void {
                Route::get('/', [PcBuildController::class, 'index'])->name('index');
                Route::post('/', [PcBuildController::class, 'store'])->middleware('throttle:30,1')->name('store');
                Route::patch('{uuid}', [PcBuildController::class, 'update'])->whereUuid('uuid')->middleware('throttle:30,1')->name('update');
                Route::post('{uuid}/duplicate', [PcBuildController::class, 'duplicate'])->whereUuid('uuid')->middleware('throttle:30,1')->name('duplicate');
                Route::delete('{uuid}', [PcBuildController::class, 'destroy'])->whereUuid('uuid')->middleware('throttle:30,1')->name('destroy');
                Route::post('{uuid}/share', [PcBuildController::class, 'share'])->whereUuid('uuid')->middleware('throttle:30,1')->name('share');
                Route::delete('{uuid}/share', [PcBuildController::class, 'stopSharing'])->whereUuid('uuid')->middleware('throttle:30,1')->name('share.destroy');
                Route::post('{uuid}/cart', [PcBuildController::class, 'addToCart'])->whereUuid('uuid')->middleware('throttle:20,1')->name('cart.store');
            });
            Route::put('profile/password', CustomerPasswordController::class)->middleware('throttle:6,1')->name('profile.password');
            Route::get('wishlist', [WishlistController::class, 'index'])->name('wishlist.index');
            Route::post('wishlist', [WishlistController::class, 'store'])->middleware('throttle:60,1')->name('wishlist.store');
            Route::delete('wishlist/{product}', [WishlistController::class, 'destroy'])->whereNumber('product')->name('wishlist.destroy');
            Route::get('orders/{order}/refund-payments/{payment}/proof/{evidence}', CustomerRefundProofController::class)
                ->whereNumber(['order', 'payment', 'evidence'])->name('orders.refund-payments.proof.show');
            Route::get('orders/{order}/return-requests', [CustomerReturnRequestController::class, 'index'])
                ->whereNumber('order')->name('orders.return-requests.index');
            Route::post('orders/{order}/return-requests', [CustomerReturnRequestController::class, 'store'])
                ->whereNumber('order')->name('orders.return-requests.store');
            Route::get('orders/{order}/return-requests/{returnRequest}', [CustomerReturnRequestController::class, 'show'])
                ->whereNumber(['order', 'returnRequest'])->name('orders.return-requests.show');
            Route::post('orders/{order}/return-requests/{returnRequest}/withdraw', [CustomerReturnRequestController::class, 'withdraw'])
                ->whereNumber(['order', 'returnRequest'])->name('orders.return-requests.withdraw');
            Route::post('auth/logout', [AuthController::class, 'logout'])->name('auth.logout');

            // personalized recommendations
            Route::get('recommendations/personalized', [RecommendationController::class, 'personalized'])
                ->name('recommendations.personalized');

            // notifications and push devices
            Route::get('notifications', [NotificationController::class, 'index'])->name('notifications.index');
            Route::get('notifications/unread-count', [NotificationController::class, 'unreadCount'])->name('notifications.unread-count');
            Route::patch('notifications/read-all', [NotificationController::class, 'readAll'])->name('notifications.read-all');
            Route::patch('notifications/{notification}/read', [NotificationController::class, 'update'])->whereUuid('notification')->name('notifications.update');
            Route::get('push-devices/{device}', [PushDeviceController::class, 'show'])->whereUuid('device')->name('push-devices.show');
            Route::put('push-devices/{device}', [PushDeviceController::class, 'update'])->whereUuid('device')->name('push-devices.update');
            Route::delete('push-devices/{device}', [PushDeviceController::class, 'destroy'])->whereUuid('device')->name('push-devices.destroy');

            // profile
            Route::get('profile', [ProfileController::class, 'show'])->name('profile.show');
            Route::patch('profile', [ProfileController::class, 'update'])->name('profile.update');

            // cart
            Route::get('cart', [CartController::class, 'index'])->name('cart.index');

            // cart items
            Route::post('cart/items', [CartItemController::class, 'store'])->name('cart.items.store');
            Route::patch('cart/items/{cartItem}', [CartItemController::class, 'update'])
                ->whereNumber('cartItem')->name('cart.items.update');
            Route::delete('cart/items/{cartItem}', [CartItemController::class, 'destroy'])
                ->whereNumber('cartItem')->name('cart.items.destroy');

            // checkout preview
            Route::get('checkout', [CheckoutController::class, 'show'])->name('checkout.show');
            Route::post('checkout/buy-now', [CheckoutController::class, 'startDirectPurchase'])->name('checkout.buy-now');
            Route::get('delivery-locations', [DeliveryLocationController::class, 'index'])->name('delivery-locations.index');
            Route::get('checkout/delivery-quote', [DeliveryQuoteController::class, 'show'])->name('checkout.delivery-quote.show');

            // orders
            Route::get('orders', [OrderController::class, 'index'])->name('orders.index');
            Route::post('orders', [OrderController::class, 'store'])->name('orders.store');
            Route::post('orders/{order}/cancellation-requests', OrderCancellationRequestController::class)
                ->whereNumber('order')->name('orders.cancellation-requests.store');
            Route::post('orders/{order}/cancel', OrderCancellationController::class)
                ->whereNumber('order')->name('orders.cancel.store');
            Route::post('orders/{order}/paymongo/retry', OrderPaymentRetryController::class)
                ->middleware('throttle:paymongo-retry')
                ->whereNumber('order')->name('orders.paymongo.retry');
            Route::get('orders/{order}', [OrderController::class, 'show'])
                ->whereNumber('order')->name('orders.show');
            Route::post('orders/{order}/payment-proof', OrderPaymentProofController::class)
                ->whereNumber('order')->name('orders.payment-proof.store');

        });
    });
