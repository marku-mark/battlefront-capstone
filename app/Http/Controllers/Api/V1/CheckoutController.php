<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Cart\CheckoutUnavailableException;
use App\Actions\Checkout\PrepareCheckout;
use App\Http\Controllers\Controller;
use App\Http\Requests\CheckoutPreviewRequest;
use App\Http\Resources\Api\V1\CheckoutResource;
use App\Models\User;
use App\Services\Order\DirectPurchase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class CheckoutController extends Controller
{
    public function startDirectPurchase(Request $request, DirectPurchase $purchase): JsonResponse
    {
        /** @var User $customer */
        $customer = $request->user();
        $data = $request->validate([
            'product_id' => ['required', 'integer', 'min:1'],
            'quantity' => ['required', 'integer', 'min:1', 'max:4294967295'],
        ]);
        $key = $purchase->startMobile($customer, (int) $data['product_id'], (int) $data['quantity']);

        return response()->json(['data' => ['direct_purchase_key' => $key]], 201);
    }

    public function show(CheckoutPreviewRequest $request, PrepareCheckout $prepareCheckout): CheckoutResource
    {
        /** @var User $customer */
        $customer = $request->user();

        try {
            return new CheckoutResource($prepareCheckout->execute($customer, $request->cartItemIds()));
        } catch (CheckoutUnavailableException $exception) {
            throw ValidationException::withMessages(['cart' => $exception->getMessage()]);
        }
    }
}
