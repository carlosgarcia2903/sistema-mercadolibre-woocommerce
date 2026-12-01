<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\WebOrder;
use App\Services\Site\CustomerAuth;
use App\Services\Web\WebOrderPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** «Mis compras»: solo las órdenes del sitio creadas con la sesión del cliente (nunca por correo). */
class CustomerOrderController extends Controller
{
    public function __construct(protected CustomerAuth $auth, protected WebOrderPresenter $present)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $f = $request->validate(['page' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:50']]);
        if (!($customer = $this->auth->session($request->header('X-Customer-Token'))?->customer)) {
            return $this->expired();
        }
        $page = WebOrder::with('order.sales')->where('customer_id', $customer->id)->orderByDesc('id')->paginate((int) ($f['per_page'] ?? 10));

        return response()->json([
            'data' => $page->getCollection()->map(fn ($w) => $this->present->summary($w))->values(),
            'meta' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'last_page' => $page->lastPage()],
        ], 200, ['Cache-Control' => 'no-store']);
    }

    public function show(Request $request, string $number): JsonResponse
    {
        if (!($customer = $this->auth->session($request->header('X-Customer-Token'))?->customer)) {
            return $this->expired();
        }
        $web = WebOrder::with('order.sales.product.images')->where('customer_id', $customer->id)
            ->whereHas('order', fn ($q) => $q->where('platform_order_id', $number))->first();

        return $web
            ? response()->json(['data' => $this->present->detail($web)], 200, ['Cache-Control' => 'no-store'])
            : response()->json(['message' => 'Orden no encontrada.'], 404);
    }

    protected function expired(): JsonResponse
    {
        return response()->json(['message' => 'La sesión no es válida o venció.', 'code' => 'session_expired'], 401, ['Cache-Control' => 'no-store']);
    }
}
