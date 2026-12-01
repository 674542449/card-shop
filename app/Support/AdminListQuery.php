<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** Consistent limits for the paginated admin tables and their API callers. */
final class AdminListQuery
{
    public static function pageSize(Request $request, int $default = 20, array $filters = []): int
    {
        $request->validate(array_merge([
            'page' => 'sometimes|integer|min:1|max:1000000',
            'pageSize' => 'sometimes|integer|min:1|max:200',
            'per_page' => 'sometimes|integer|min:1|max:200',
        ], $filters));

        return (int) $request->input('per_page', $request->input('pageSize', $default));
    }

    public static function normalizeDateTime(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return Carbon::parse((string) $value)
            ->setTimezone((string) config('app.timezone'))
            ->format('Y-m-d H:i:s');
    }
}
