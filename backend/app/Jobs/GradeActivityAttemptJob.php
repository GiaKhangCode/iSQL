<?php

namespace App\Jobs;

use App\Services\ActivityAttemptService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Chấm toàn bộ một lượt làm bài đã nộp (hàng đợi `grading`). */
class GradeActivityAttemptJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;
    /** Giây tối đa cho một lần chấm; phải nhỏ hơn REDIS_QUEUE_RETRY_AFTER. */
    public int $timeout = 600;

    public function __construct(
        public string $activityId,
        public string $userId,
        public string $source,
        public string $submittedAt
    ) {
    }

    /** @return array<int, int> giây chờ trước mỗi lần thử lại */
    public function backoff(): array
    {
        return [5, 15, 60, 180];
    }

    public function handle(ActivityAttemptService $attempts): void
    {
        // Worker không giữ request nào của người dùng nên chờ được khóa sandbox lâu hơn; trong request thì giữ nguyên.
        if ($this->job && $this->job->getConnectionName() !== 'sync') {
            config([
                'database.connections.sqlsrv.lock_wait'     => 150,
                'database.connections.sqlsrv.lock_yield_ms' => 150,
            ]);
        }

        $attempts->gradeAttempt($this->activityId, $this->userId, $this->source, $this->submittedAt);
    }

    public function failed(?\Throwable $e): void
    {
        app(ActivityAttemptService::class)->markGradingFailed(
            $this->activityId,
            $this->userId,
            $this->submittedAt,
            $e?->getMessage() ?? 'Unknown error'
        );
    }
}
