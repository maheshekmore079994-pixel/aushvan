<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Catalog\ProductQuery;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\HeldBill;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Bills on hold (B10). Any counter of the shop may resume any held bill: the customer may come back to the
 * other counter. The stored lines are only what the sale screen needs to rebuild its cart; the server prices
 * them again when the cart is resumed, so a price or stock change in between is seen, never hidden.
 */
class HeldBillController extends Controller
{
    public const MAX_HELD = 50;

    public function index(Request $request): JsonResponse
    {
        $held = HeldBill::where('store_id', $request->user()->store_id)->with('user:id,name')->orderBy('created_at')->get();

        return response()->json(['data' => $held->map(fn (HeldBill $h) => [
            'id' => $h->id,
            'label' => $h->label,
            'held_by' => $h->user->name,
            'held_at' => $h->created_at->toIso8601String(),
            'items' => count($h->lines),
        ])]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'label' => ['required', 'string', 'max:60'],
            'customer_id' => ['nullable', 'integer'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.product_id' => ['required', 'integer'],
            'lines.*.unit' => ['nullable', 'in:pack,base'],
            'lines.*.qty' => ['required', 'integer', 'min:1', 'max:10000000'],
            'lines.*.batch_id' => ['nullable', 'integer'],
            'lines.*.discount_percent' => ['nullable', 'numeric', 'min:0', 'max:100', 'regex:/^\d{1,3}(\.\d{1,2})?$/'],
            'lines.*.price_paise' => ['nullable', 'integer', 'min:1', 'max:100000000000'],
        ]);
        $storeId = $request->user()->store_id;

        if (HeldBill::where('store_id', $storeId)->count() >= self::MAX_HELD) {
            return response()->json(['code' => 'too_many_held', 'message' => 'Too many bills are on hold. Resume or delete one first.'], 409);
        }
        $customer = isset($data['customer_id']) ? Customer::where('store_id', $storeId)->find($data['customer_id']) : null;

        $held = HeldBill::create([
            'store_id' => $storeId,
            'user_id' => $request->user()->id,
            'customer_id' => $customer?->id,
            'label' => trim($data['label']),
            // Only the fields the cart is made of; nothing the client could smuggle in.
            'lines' => array_map(fn (array $line) => [
                'product_id' => (int) $line['product_id'],
                'unit' => $line['unit'] ?? 'pack',
                'qty' => (int) $line['qty'],
                'batch_id' => isset($line['batch_id']) ? (int) $line['batch_id'] : null,
                'discount_percent' => (string) ($line['discount_percent'] ?? '0'),
                'price_paise' => isset($line['price_paise']) ? (int) $line['price_paise'] : null,
            ], $data['lines']),
        ])->refresh();

        return response()->json(['id' => $held->id, 'label' => $held->label], 201);
    }

    /** The held cart with today's product details, so the sale screen can show and re-price it. */
    public function show(Request $request, HeldBill $heldBill): JsonResponse
    {
        abort_unless($heldBill->store_id === $request->user()->store_id, 404);

        $products = ProductQuery::withStock(ProductQuery::forStore($heldBill->store_id))
            ->where('is_active', true)
            ->whereIn('products.id', array_column($heldBill->lines, 'product_id'))
            ->with(['units.unit', 'medicine.schedule', 'batches' => fn ($q) => $q->where('qty_sellable', '>', 0)])
            ->get()->keyBy('id');

        $lines = [];
        $dropped = [];
        foreach ($heldBill->lines as $line) {
            $product = $products->get($line['product_id']);
            if ($product === null) {
                $dropped[] = Product::withTrashed()->find($line['product_id'])?->name ?? '#'.$line['product_id'];

                continue;
            }
            $lines[] = $line + ['product' => SaleController::posProduct($product)];
        }

        $customer = $heldBill->customer_id ? $heldBill->customer()->where('is_active', true)->first() : null;

        return response()->json([
            'id' => $heldBill->id,
            'label' => $heldBill->label,
            'customer' => $customer ? $customer->only(['id', 'name', 'mobile', 'balance_paise', 'credit_limit_paise']) : null,
            'lines' => $lines,
            'dropped' => $dropped, // products no longer on sale; the screen says so
        ]);
    }

    public function destroy(Request $request, HeldBill $heldBill): JsonResponse
    {
        abort_unless($heldBill->store_id === $request->user()->store_id, 404);
        $heldBill->delete();

        return response()->json(null, 204);
    }
}
