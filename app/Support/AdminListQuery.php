<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class AdminListQuery
{
    /**
     * Validate pagination parameters shared by admin list endpoints.
     *
     * @return array{0:int,1:int} [page, perPage]
     */
    public static function paginateParams(
        Request $request,
        string $pageKey = 'current',
        string $sizeKey = 'pageSize',
        int $default = 10,
        int $max = 100
    ): array {
        $params = $request->validate([
            $pageKey => 'sometimes|integer|min:1',
            $sizeKey => "sometimes|integer|min:1|max:{$max}",
        ]);
        $page = (int) ($params[$pageKey] ?? 1);
        $perPage = (int) ($params[$sizeKey] ?? $default);
        return [max(1, $page), max(1, min($max, $perPage))];
    }

    public static function applySimple(Request $request, Builder $builder, string $columns): void
    {
        self::validate($request, $columns);
        foreach ($request->input('filter', []) as $filter) {
            $builder->where(function (Builder $query) use ($filter) {
                $value = $filter['value'];
                if (is_array($value)) {
                    $query->whereIn($filter['id'], $value);
                } else {
                    $query->where($filter['id'], 'like', "%{$value}%");
                }
            });
        }
        foreach ($request->input('sort', []) as $sort) {
            $builder->orderBy($sort['id'], filter_var($sort['desc'], FILTER_VALIDATE_BOOLEAN) ? 'DESC' : 'ASC');
        }
    }

    public static function validate(Request $request, string $columns, array $extraFilters = []): void
    {
        $fields = explode(' ', $columns);
        if (is_string($request->input('sort'))) {
            $direction = $request->input('sort_type', 'DESC');
            if (!is_string($direction) || !in_array(strtoupper($direction), ['ASC', 'DESC'], true)) {
                throw ValidationException::withMessages(['sort_type' => 'Invalid sort direction.']);
            }
            $request->merge(['sort' => [['id' => $request->input('sort'), 'desc' => strtoupper($direction) === 'DESC']]]);
        }
        $request->validate([
            'filter' => 'sometimes|array|list|max:100',
            'filter.*' => 'required|array',
            'filter.*.id' => ['required', 'string', Rule::in(array_merge($fields, $extraFilters))],
            'filter.*.value' => 'present',
            'filter.*.logic' => 'sometimes|in:and,or',
            'sort' => 'sometimes|array|list|max:20',
            'sort.*' => 'required|array',
            'sort.*.id' => ['required', 'string', Rule::in($fields)],
            'sort.*.desc' => ['present', function ($key, $value, $fail) {
                if (!in_array($value, [true, false, 0, 1, '0', '1', 'true', 'false'], true)) $fail('Invalid sort direction.');
            }],
        ]);
        foreach ($request->input('filter', []) as $index => $row) {
            $value = $row['value'];
            if (is_array($value) && (!array_is_list($value) || count($value) > 1000
                || array_filter($value, static fn ($item) => !is_scalar($item)))) {
                throw ValidationException::withMessages(["filter.$index.value" => 'Expected a list of scalar values.']);
            }
        }
    }
}
