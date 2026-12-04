<?php

namespace App\Services;

use App\Jobs\ImportUsersJob;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Import tài khoản từ CSV trên hàng đợi `imports`.
 *
 * Băm mật khẩu (bcrypt) tốn khoảng 0,1–0,2 giây mỗi dòng nên 1000 dòng vượt xa giới hạn 30 giây của một request.
 * Request chỉ kiểm tra file rồi trả mã lượt import; job băm từng phần CHUNK dòng, mỗi phần là một job riêng
 * (job chấm bài trên hàng đợi `grading` được chen vào giữa các phần), phần cuối ghi tất cả trong một transaction.
 * Tiến độ nằm trong cache để giao diện hỏi lại.
 */
class UserImportService
{
    public const CHUNK = 25;
    private const TTL_SECONDS = 86400;

    public function __construct(private readonly UserService $users)
    {
    }

    /**
     * Bắt đầu một lượt import với các dòng đã kiểm tra hợp lệ. Trả về trạng thái ban đầu (có id).
     *
     * @param array<int, array<string, mixed>> $rows
     */
    public function start(array $rows, User $actor): array
    {
        $id = (string) Str::uuid();
        $this->put($id, [
            'id'              => $id,
            'actor_id'        => (string) $actor->id,
            'status'          => 'queued',
            'total_processed' => count($rows),
            'hashed_count'    => 0,
            'success_count'   => 0,
            'failed_count'    => 0,
            'errors'          => [],
            'message'         => null,
        ]);

        ImportUsersJob::dispatch($id, (string) $actor->id, array_values($rows), []);

        return $this->status($id, $actor);
    }

    /** Trạng thái một lượt import của chính người hỏi; 404 nếu không có hoặc của người khác. */
    public function status(string $id, User $actor): array
    {
        $state = $this->get($id);
        if ($state === null || $state['actor_id'] !== (string) $actor->id) {
            throw new HttpException(404, 'Không tìm thấy lượt import này.');
        }
        unset($state['actor_id']);

        return $state;
    }

    /**
     * Một bước của job: băm thêm một phần, rồi hoặc đặt job cho phần kế tiếp, hoặc ghi tất cả.
     *
     * @param array<int, array<string, mixed>> $pending dòng chưa băm (còn mật khẩu thô)
     * @param array<int, array<string, mixed>> $hashed  dòng đã băm (có 'hashed_password', không còn 'password')
     */
    public function process(string $id, string $actorId, array $pending, array $hashed): void
    {
        $state = $this->get($id);
        // Job bị chạy lại (hết retry_after khi máy chậm) sau khi lượt import đã xong hoặc đã lỗi: bỏ qua.
        if ($state === null || in_array($state['status'], ['done', 'failed'], true)) {
            return;
        }

        foreach (array_splice($pending, 0, self::CHUNK) as $row) {
            $row['hashed_password'] = Hash::make($row['password']);
            unset($row['password']);
            $hashed[] = $row;
        }

        if ($pending !== []) {
            $this->put($id, [...$state, 'status' => 'running', 'hashed_count' => count($hashed)]);
            ImportUsersJob::dispatch($id, $actorId, $pending, $hashed);

            return;
        }

        $this->put($id, [...$state, 'status' => 'saving', 'hashed_count' => count($hashed)]);
        try {
            $created = $this->users->insertImportedUsers($hashed, User::find($actorId));
        } catch (UniqueConstraintViolationException) {
            // Một email trong file vừa được tạo ở nơi khác sau khi file đã được kiểm tra. Không ghi thông báo
            // gốc: nó chép cả câu lệnh kèm bản băm mật khẩu.
            $this->fail($id, 'Có email trong tệp vừa được tạo ở nơi khác. Không tài khoản nào được tạo, hãy nhập lại tệp.');

            return;
        } catch (ValidationException $e) {
            $this->fail($id, collect($e->errors())->flatten()->first() ?? $e->getMessage());

            return;
        } catch (HttpException $e) {
            $this->fail($id, $e->getMessage());

            return;
        }

        $this->put($id, [
            ...$this->get($id),
            'status'        => 'done',
            'success_count' => count($created),
            'failed_count'  => 0,
        ]);
    }

    /** Lỗi ngoài dự kiến (job hỏng): không tài khoản nào được tạo vì việc ghi nằm trong một transaction. */
    public function fail(string $id, string $message): void
    {
        $state = $this->get($id);
        if ($state === null) {
            return;
        }
        Log::warning("Import tài khoản {$id} thất bại: {$message}");
        $this->put($id, [
            ...$state,
            'status'        => 'failed',
            'success_count' => 0,
            'failed_count'  => $state['total_processed'],
            'message'       => $message,
        ]);
    }

    private function key(string $id): string
    {
        return "user-import:{$id}";
    }

    private function get(string $id): ?array
    {
        $value = Cache::get($this->key($id));

        return is_array($value) ? $value : null;
    }

    private function put(string $id, array $state): void
    {
        Cache::put($this->key($id), $state, self::TTL_SECONDS);
    }
}
