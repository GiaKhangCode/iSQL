<?php

namespace App\Services\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Phân trang phía server cho các danh sách sắp theo một cột thời gian (id làm khóa phụ), kèm lọc theo ngày
 * và tìm chuỗi không phân biệt hoa thường, không phân biệt dấu.
 */
trait PaginatesByTime
{
    /**
     * @param array<string, mixed> $filters page, perPage, order (asc|desc), focus
     * @param string               $focusColumn cột mà `focus` trỏ tới: trả về trang chứa dòng đó
     * @return array{items: \Illuminate\Database\Eloquent\Collection, total: int, page: int, perPage: int}
     */
    protected function paginateByTime(Builder $query, string $timeColumn, array $filters, string $focusColumn = 'id'): array
    {
        $direction = ($filters['order'] ?? 'desc') === 'asc' ? 'asc' : 'desc';
        $perPage = max(1, min(100, (int) ($filters['perPage'] ?? 15)));
        $total = (clone $query)->count();
        $page = max(1, (int) ($filters['page'] ?? 1));

        if ($focus = $filters['focus'] ?? null) {
            $page = $this->pageOf($query, $timeColumn, $focusColumn, (string) $focus, $direction, $perPage) ?? $page;
        }
        $page = min($page, max(1, (int) ceil($total / $perPage)));

        $items = $query->orderBy($timeColumn, $direction)
            ->orderBy('id', $direction)
            ->forPage($page, $perPage)
            ->get();

        return ['items' => $items, 'total' => $total, 'page' => $page, 'perPage' => $perPage];
    }

    /** Ngày lọc (Y-m-d) là ngày theo giờ Việt Nam, còn cột thời gian lưu UTC. */
    protected function whereVietnamDays(Builder $query, string $timeColumn, ?string $from, ?string $to): void
    {
        if ($from) {
            $query->where($timeColumn, '>=', Carbon::parse($from, 'Asia/Ho_Chi_Minh')->startOfDay()->utc());
        }
        if ($to) {
            $query->where($timeColumn, '<', Carbon::parse($to, 'Asia/Ho_Chi_Minh')->addDay()->startOfDay()->utc());
        }
    }

    /**
     * Cột chứa chuỗi con; collation 0900_ai_ci để "do" khớp cả "Đỗ" (unicode_ci không coi đ là d).
     * $column chỉ nhận tên cột viết cứng trong code.
     */
    protected function orWhereContains(Builder $query, string $column, string $term): Builder
    {
        return $query->orWhereRaw(
            "{$column} COLLATE utf8mb4_0900_ai_ci LIKE ?",
            ['%' . addcslashes($term, '\\%_') . '%']
        );
    }

    /** Số trang chứa dòng cần tìm trong danh sách đã lọc; null nếu dòng đó không thuộc danh sách. */
    private function pageOf(Builder $query, string $timeColumn, string $focusColumn, string $focus, string $direction, int $perPage): ?int
    {
        $target = (clone $query)->where($focusColumn, $focus)->first();
        if (!$target) {
            return null;
        }

        $at = $target->getRawOriginal($timeColumn);
        $id = $target->getKey();
        $ahead = $direction === 'asc' ? '<' : '>';
        $before = (clone $query)->where(function (Builder $q) use ($timeColumn, $at, $ahead, $id) {
            $q->where($timeColumn, $ahead, $at)
                ->orWhere(fn (Builder $tie) => $tie->where($timeColumn, $at)->where('id', $ahead, $id));
        })->count();

        return intdiv($before, $perPage) + 1;
    }
}
