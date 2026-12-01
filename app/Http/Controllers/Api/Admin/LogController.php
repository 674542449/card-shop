<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\OperationLog;
use App\Support\AdminListQuery;
use Illuminate\Http\Request;

class LogController extends Controller
{
    public function index(Request $request)
    {
        $pageSize = AdminListQuery::pageSize($request, 20, [
            'action' => 'nullable|string|max:100',
            'target_type' => 'nullable|string|max:100',
            'admin' => 'nullable|string|max:100',
            'date_from' => 'nullable|date_format:Y-m-d|after_or_equal:1970-01-01|before_or_equal:9999-12-31',
            'date_to' => 'nullable|date_format:Y-m-d|after_or_equal:1970-01-01|before_or_equal:9999-12-31',
            'start_date' => 'nullable|date_format:Y-m-d|after_or_equal:1970-01-01|before_or_equal:9999-12-31',
            'end_date' => 'nullable|date_format:Y-m-d|after_or_equal:1970-01-01|before_or_equal:9999-12-31',
        ]);
        $query = OperationLog::with('admin:id,username');

        if ($request->filled('action')) {
            $query->where('action', 'ilike', \App\Support\SqlLike::contains((string) $request->action));
        }
        if ($request->filled('target_type')) {
            $query->where('target_type', $request->target_type);
        }
        if ($request->filled('admin')) {
            $adminPattern = \App\Support\SqlLike::contains((string) $request->input('admin'));
            $query->whereHas('admin', fn ($q) => $q->where('username', 'ilike', $adminPattern));
        }

        // The table submits start_date/end_date from its date-range column.
        $dateFrom = $request->input('start_date', $request->input('date_from'));
        $dateTo = $request->input('end_date', $request->input('date_to'));
        if (filled($dateFrom)) {
            $query->where('created_at', '>=', $dateFrom);
        }
        if (filled($dateTo)) {
            $query->where('created_at', '<=', $dateTo . ' 23:59:59');
        }

        $logs = $query->orderByDesc('id')->paginate($pageSize);

        return response()->json([
            'data' => $logs->items(),
            'total' => $logs->total(),
        ]);
    }
}
