<?php

namespace App\Http\Controllers\Administration;

use App\Actions\Order\PrepareSalesTransactionPrint;
use App\Http\Controllers\Controller;
use App\Http\Requests\Administration\OrderIndexRequest;
use App\Http\Requests\Administration\ShipmentIndexRequest;
use App\Models\Order;
use App\Repositories\Order\AdministratorOrderRepository;
use App\Services\AdministratorOrderPresenter;
use Illuminate\Http\Request;
use Illuminate\Http\Response as DocumentResponse;
use Inertia\Inertia;
use Inertia\Response;

class OrderController extends Controller
{
    public function __construct(
        private readonly AdministratorOrderRepository $orderRepository,
        private readonly AdministratorOrderPresenter $presenter,
    ) {}

    /**
     * Display the administrator order directory.
     */
    public function index(OrderIndexRequest $request): Response
    {
        $filters = $request->validated();
        if (($filters['view'] ?? null) === 'shipments') {
            $filters = ShipmentIndexRequest::normalizeFilters($filters);

            return Inertia::render('Administration/Orders/Shipments', $this->presenter->shipmentDirectory(
                $this->orderRepository->shipmentDirectory($filters), $filters, $request->user(),
            ));
        }
        $statusFilter = $filters['status'] ?? 'active';
        $filters['status'] = $statusFilter;
        $directory = $this->orderRepository->directory($filters, $statusFilter);

        return Inertia::render('Administration/Orders/Index', $this->presenter->directory($directory, $filters, $statusFilter));
    }

    /**
     * Display complete processing details for an order.
     */
    public function show(Request $request, Order $order): Response
    {
        $order = $this->orderRepository->loadDetails($order);

        return Inertia::render('Administration/Orders/Show', $this->presenter->detail($order, $request->user()));
    }

    public function printSalesTransaction(Order $order, PrepareSalesTransactionPrint $prepare): DocumentResponse
    {
        return response()->view('orders.sales-transaction', $prepare->execute($order), 200, [
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
