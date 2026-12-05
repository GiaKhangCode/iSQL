<?php

namespace App\Jobs;

use App\Services\UserImportService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Một bước import tài khoản từ CSV (hàng đợi `imports`). Xem UserImportService.
 *
 * Dữ liệu job chứa mật khẩu thô của các dòng chưa băm nên được mã hóa khi nằm trong Redis
 * (và trong failed_jobs nếu job hỏng).
 */
class ImportUsersJob implements ShouldQueue, ShouldBeEncrypted
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Chạy lại sẽ băm lại hoặc ghi trùng: hỏng là báo lỗi cho người import, không thử lại. */
    public int $tries = 1;
    /** Một phần chỉ băm UserImportService::CHUNK dòng; phần cuối ghi tối đa 1000 dòng. */
    public int $timeout = 300;

    /**
     * @param array<int, array<string, mixed>> $pending
     * @param array<int, array<string, mixed>> $hashed
     */
    public function __construct(
        public string $importId,
        public string $actorId,
        public array $pending,
        public array $hashed
    ) {
        $this->onQueue('imports');
    }

    public function handle(UserImportService $imports): void
    {
        $imports->process($this->importId, $this->actorId, $this->pending, $this->hashed);
    }

    public function failed(?\Throwable $e): void
    {
        app(UserImportService::class)->fail($this->importId, 'Lỗi hệ thống khi tạo tài khoản. Không tài khoản nào được tạo.');
    }
}
