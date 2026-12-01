<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Coupon;
use App\Models\OperationLog;
use App\Support\AdminListQuery;
use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class CouponController extends Controller
{
    /** Catalog labels only; coupon operators do not need general catalog access. */
    public function productOptions(Request $request)
    {
        $pageSize = AdminListQuery::pageSize($request, 50, [
            'q' => 'nullable|string|max:200', 'include' => 'nullable|integer|min:1|max:' . PHP_INT_MAX,
        ]);
        $query = Product::query()->select(['id', 'name', 'is_active']);
        if ($request->filled('q')) {
            $query->where('name', 'ilike', \App\Support\SqlLike::contains((string) $request->input('q')));
        }
        // Search can select live products and keep an existing inactive binding.
        $query->where(fn ($q) => $q->where('is_active', true)
            ->when($request->filled('include'), fn ($q) => $q->orWhere('id', $request->integer('include'))));
        $page = $query->ordered()->paginate($pageSize);
        $data = $page->items();
        if ($request->filled('include') && $page->currentPage() === 1
            && ! collect($data)->contains('id', $request->integer('include'))) {
            $included = Product::select(['id', 'name', 'is_active'])->find($request->integer('include'));
            if ($included) { array_unshift($data, $included); }
        }
        return response()->json(['data' => $data, 'total' => $page->total()]);
    }

    public function index(Request $request)
    {
        $pageSize = AdminListQuery::pageSize($request, 20, [
            'code' => 'nullable|string|max:50',
            'type' => 'nullable|in:fixed,percent',
            'product_id' => 'nullable|integer|min:1',
            'is_active' => 'nullable|boolean',
        ]);
        // Alias must not be `used_count`: that is a real column, and withCount would
        // overwrite it in the payload so the admin sees a different number from the one
        // the redemption limit is actually enforced against.
        $query = Coupon::with('product:id,name')->withCount('orders as orders_count');

        // The table renders a search form for these two; without the filters it
        // submitted them and got the unfiltered list back.
        if (filled($request->input('code'))) {
            $query->where('code', 'ilike', \App\Support\SqlLike::contains((string) $request->input('code')));
        }
        if ($request->filled('type')) {
            $query->where('type', $request->input('type'));
        }

        if ($request->filled('product_id')) {
            $query->where('product_id', $request->input('product_id'));
        }
        if ($request->filled('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        $coupons = $query->orderByDesc('id')->paginate($pageSize);

        $products = Product::where('is_active', true)->ordered()->get(['id', 'name']);

        return response()->json([
            'data' => $coupons->items(),
            'total' => $coupons->total(),
            'products' => $products,
        ]);
    }

    public function store(Request $request)
    {
        if (is_string($request->input('code'))) {
            $trimmedCode = trim($request->input('code'));
            $request->merge(['code' => $trimmedCode === '' ? null : $trimmedCode]);
        }
        $data = $request->validate([
            'code' => 'nullable|string|max:50|unique:coupons,code',
            'type' => 'required|in:fixed,percent',
            // A percent coupon is a percentage; above 100 it is a discount larger than
            // the order, and the total lands on the 0.01 floor in both checkout paths.
            // The max:100 rule existed only in a FormRequest no controller uses.
            'value' => [
                'required', 'numeric', 'min:0.01', 'decimal:0,2', 'max:99999999.99',
                function (string $attr, $value, \Closure $fail) use ($request) {
                    if ($request->input('type') === 'percent' && is_numeric($value)
                        && preg_match('/^\d+(?:\.\d{1,2})?$/D', (string) $value)
                        && bccomp((string) $value, '100', 2) > 0) {
                        $fail('百分比折扣不能超过 100。');
                    }
                },
            ],
            'product_id' => 'nullable|integer|min:1|exists:products,id',
            // 0 is the unlimited sentinel and the column default, so min:1 made every
            // coupon created with the default impossible to save again.
            'max_uses' => 'nullable|integer|min:0|max:2147483647',
            'min_amount' => 'nullable|numeric|min:0|decimal:0,2|max:99999999.99',
            'starts_at' => 'nullable|date|after_or_equal:1970-01-01|before_or_equal:9999-12-31 23:59:59',
            'is_active' => 'boolean',
            'expires_at' => array_filter(['nullable', 'date', 'after_or_equal:1970-01-01', 'before_or_equal:9999-12-31 23:59:59', $request->filled('starts_at') ? 'after:starts_at' : null]),
        ]);

        if (empty($data['code'])) {
            $data['code'] = strtoupper(Str::random(8));
        }
        $data['min_amount'] = $data['min_amount'] ?? 0;
        $data['max_uses'] = $data['max_uses'] ?? 0;
        foreach (['starts_at', 'expires_at'] as $dateKey) {
            if (array_key_exists($dateKey, $data)) {
                $data[$dateKey] = AdminListQuery::normalizeDateTime($data[$dateKey]);
            }
        }

        $coupon = Coupon::create($data);
        OperationLog::log('创建优惠码', 'coupon', $coupon->id, $coupon->code);

        return response()->json($coupon, 201);
    }

    public function update(Request $request, Coupon $coupon)
    {
        if (is_string($request->input('code'))) {
            $trimmedCode = trim($request->input('code'));
            $request->merge(['code' => $trimmedCode === '' ? null : $trimmedCode]);
        }
        $request->merge([
            'starts_at' => AdminListQuery::normalizeDateTime($request->input('starts_at', $coupon->starts_at?->format('Y-m-d H:i:s'))),
            'expires_at' => AdminListQuery::normalizeDateTime($request->input('expires_at', $coupon->expires_at?->format('Y-m-d H:i:s'))),
        ]);
        $data = $request->validate([
            'code' => 'nullable|string|max:50|unique:coupons,code,' . $coupon->id,
            'type' => 'required|in:fixed,percent',
            // A percent coupon is a percentage; above 100 it is a discount larger than
            // the order, and the total lands on the 0.01 floor in both checkout paths.
            // The max:100 rule existed only in a FormRequest no controller uses.
            'value' => [
                'required', 'numeric', 'min:0.01', 'decimal:0,2', 'max:99999999.99',
                function (string $attr, $value, \Closure $fail) use ($request) {
                    if ($request->input('type') === 'percent' && is_numeric($value)
                        && preg_match('/^\d+(?:\.\d{1,2})?$/D', (string) $value)
                        && bccomp((string) $value, '100', 2) > 0) {
                        $fail('百分比折扣不能超过 100。');
                    }
                },
            ],
            'product_id' => 'nullable|integer|min:1|exists:products,id',
            // 0 is the unlimited sentinel and the column default, so min:1 made every
            // coupon created with the default impossible to save again.
            'max_uses' => 'nullable|integer|min:0|max:2147483647',
            'min_amount' => 'nullable|numeric|min:0|decimal:0,2|max:99999999.99',
            'starts_at' => 'nullable|date|after_or_equal:1970-01-01|before_or_equal:9999-12-31 23:59:59',
            'is_active' => 'boolean',
            'expires_at' => array_filter(['nullable', 'date', 'after_or_equal:1970-01-01', 'before_or_equal:9999-12-31 23:59:59', $request->filled('starts_at') ? 'after:starts_at' : null]),
        ]);

        foreach (['min_amount', 'max_uses'] as $key) {
            if (array_key_exists($key, $data) && $data[$key] === null) {
                $data[$key] = 0;
            }
        }
        foreach (['starts_at', 'expires_at'] as $dateKey) {
            if (array_key_exists($dateKey, $data)) {
                $data[$dateKey] = AdminListQuery::normalizeDateTime($data[$dateKey]);
            }
        }
        if (array_key_exists('code', $data) && !$data['code']) {
            $data['code'] = $coupon->code;
        }

        $coupon->update($data);
        OperationLog::log('更新优惠码', 'coupon', $coupon->id, $coupon->code);

        return response()->json($coupon);
    }

    public function destroy(Coupon $coupon)
    {
        if ($coupon->orders()->exists()) {
            return response()->json(['message' => '该优惠码已有历史订单关联，无法直接删除；请将其切换为停用状态。'], 422);
        }
        OperationLog::log('删除优惠码', 'coupon', $coupon->id, $coupon->code);
        $coupon->delete();

        return response()->json(['message' => 'ok']);
    }
}
