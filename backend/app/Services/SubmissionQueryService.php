<?php

namespace App\Services;

use App\Models\Assignment;
use App\Models\AssignmentProblem;
use App\Models\Problem;
use App\Models\Submission;
use App\Models\ExamRegrade;
use App\Models\User;
use App\Models\WorkspaceSubmissionResult;
use App\Services\Access\StaffAccess;
use App\Services\Concerns\PaginatesByTime;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Đọc bài nộp: danh sách của sinh viên, chi tiết một bài, bài làm của sinh viên trong hoạt động, đối chiếu một câu.
 * Việc dựng JSON nằm ở SubmissionViewService; quyền xem ở SubmissionAccessService.
 */
class SubmissionQueryService
{
    use PaginatesByTime;

    private const RECENT_LIMIT = 5;
    /** Kết quả đã chấm xong; bài đang chờ chấm hoặc chưa trả lời không tính vào tỷ lệ đạt. */
    private const DECIDED_RESULTS = ['Accepted', 'Wrong Answer', 'Runtime Error', 'Time Limit Exceeded', 'Partial', 'Rejected'];

    public function __construct(
        protected readonly SubmissionViewService $views,
        protected readonly SubmissionAccessService $access,
        protected readonly SubmissionReviewService $reviewService,
        protected readonly StaffAccess $staff,
    ) {
    }

    /**
     * GET /submissions: một trang bài nộp chính thức của chính người dùng. Lọc, tìm, sắp xếp và cắt trang
     * đều làm trong SQL để chỉ đọc đúng số dòng cần hiển thị.
     *
     * $filters: page, perPage, order (asc|desc theo thời gian nộp), source, result, search, context,
     * dateFrom / dateTo (Y-m-d theo giờ Việt Nam), focus (id bài nộp: trả về trang chứa bài đó).
     *
     * @return array{data: array<int, array<string, mixed>>, total: int, page: int, perPage: int}
     */
    public function paginateForStudent(User $user, array $filters): array
    {
        $query = $this->officialSubmissions($user);
        $this->applySource($query, (string) ($filters['source'] ?? ''));

        if (($context = trim((string) ($filters['context'] ?? ''))) !== '') {
            $query->where('context', $context);
        }

        if (($result = trim((string) ($filters['result'] ?? ''))) !== '') {
            $this->whereDisplayedResult($query, [$result]);
        }

        if (($search = trim((string) ($filters['search'] ?? ''))) !== '') {
            $titleContains = fn (Builder $q) => $this->orWhereContains($q, 'title', $search);
            $query->where(function (Builder $q) use ($titleContains) {
                $q->whereIn('problem_id', $titleContains(Problem::query()->select('id')))
                    ->orWhereIn('context', $titleContains(Assignment::query()->select('id')));
            });
        }

        $this->whereVietnamDays($query, 'submitted_at', $filters['dateFrom'] ?? null, $filters['dateTo'] ?? null);
        $page = $this->paginateByTime($query, 'submitted_at', $filters);

        return [
            'data'    => $this->studentRows($page['items']),
            'total'   => $page['total'],
            'page'    => $page['page'],
            'perPage' => $page['perPage'],
        ];
    }

    /**
     * GET /submissions/history: mọi lần nộp (gồm cả lần lưu từng câu) của chính người dùng cho MỘT bài
     * trong một ngữ cảnh, mới nhất trước. Workspace dùng để dựng lại lịch sử và đếm số lượt đã nộp.
     */
    public function historyForProblem(User $user, string $problemId, string $context, string $source): array
    {
        $query = Submission::where('user_id', $user->id)
            ->where('problem_id', $problemId)
            ->where('context', $context);
        $this->applySource($query, $source);

        return $this->studentRows(
            $query->orderByDesc('submitted_at')->orderByDesc('id')->get()
        );
    }

    /**
     * GET /submissions/summary: số liệu thẻ "Tổng quan học tập". Kết quả đếm theo kết quả HIỂN THỊ,
     * nên bài thi đang ẩn điểm không lộ đúng/sai qua tỷ lệ đạt.
     *
     * @return array{total: int, decided: int, accepted: int, recent: array<int, array<string, mixed>>}
     */
    public function summaryForStudent(User $user): array
    {
        $official = $this->officialSubmissions($user);

        $decided = clone $official;
        $this->whereDisplayedResult($decided, self::DECIDED_RESULTS);
        $accepted = clone $official;
        $this->whereDisplayedResult($accepted, ['Accepted']);

        $recent = (clone $official)->orderByDesc('submitted_at')
            ->orderByDesc('id')
            ->limit(self::RECENT_LIMIT)
            ->get();

        return [
            'total'    => $official->count(),
            'decided'  => $decided->count(),
            'accepted' => $accepted->count(),
            'recent'   => $this->studentRows($recent),
        ];
    }

    /** Bài nộp của người dùng, bỏ các lần lưu từng câu. */
    private function officialSubmissions(User $user): Builder
    {
        return Submission::where('user_id', $user->id)
            ->whereDoesntHave('workspaceResult', function ($q) {
                $q->whereRaw("JSON_EXTRACT(sections, '$[0]._questionSubmission.part') IS NOT NULL");
            });
    }

    private function applySource(Builder $query, string $source): void
    {
        $source = trim($source);
        if ($source === '') {
            return;
        }

        if (in_array($source, ['Assignments', 'Assignment'], true)) {
            $query->whereIn('source', ['Assignments', 'Assignment']);
        } else {
            $query->where('source', $source);
        }
    }

    /**
     * Lọc theo kết quả sinh viên nhìn thấy: hoạt động ẩn điểm thì mọi bài hiện là "Submitted"
     * (cùng quy tắc với SubmissionViewService::studentRow).
     *
     * @param array<int, string> $results
     */
    private function whereDisplayedResult(Builder $query, array $results): void
    {
        $placeholders = implode(',', array_fill(0, count($results), '?'));
        $query->whereRaw(
            "(CASE WHEN EXISTS (SELECT 1 FROM assignments hidden WHERE hidden.id = submissions.context"
            . " AND COALESCE(hidden.show_scores_after_submit, 0) = 0) THEN 'Submitted'"
            . " ELSE COALESCE(NULLIF(submissions.result, ''), 'Submitted') END) IN ({$placeholders})",
            $results
        );
    }

    /** Dựng các dòng trả cho sinh viên, nạp dữ liệu liên quan một lần cho cả tập. */
    private function studentRows(Collection $subs): array
    {
        $problemIds = $subs->pluck('problem_id')->unique()->all();
        $problemsMap = !empty($problemIds) ? Problem::whereIn('id', $problemIds)->get()->keyBy('id') : collect([]);

        $contextIds = $subs->pluck('context')->filter(fn ($c) => $c && $c !== 'Practice')->unique()->values()->all();
        $activitiesMap = !empty($contextIds) ? Assignment::whereIn('id', $contextIds)->get()->keyBy('id') : collect([]);

        $apRows = !empty($contextIds) && !empty($problemIds)
            ? AssignmentProblem::whereIn('assignment_id', $contextIds)->whereIn('problem_id', $problemIds)->get()
            : collect([]);
        $apMap = [];
        foreach ($apRows as $ap) {
            $apMap["{$ap->assignment_id}:{$ap->problem_id}"] = $ap;
        }

        $subIds = $subs->pluck('id')->all();
        $wsMap = !empty($subIds) ? WorkspaceSubmissionResult::whereIn('submission_id', $subIds)->get()->keyBy('submission_id') : collect([]);
        $regradesMap = ExamRegrade::mapForSubmissions($subs);

        return $subs->map(function (Submission $sub) use ($problemsMap, $activitiesMap, $apMap, $wsMap, $regradesMap) {
            $activity = ($sub->context && $sub->context !== 'Practice') ? $activitiesMap->get($sub->context) : null;

            return $this->views->studentRow(
                $sub,
                $problemsMap->get($sub->problem_id),
                $activity,
                $activity ? ($apMap["{$activity->id}:{$sub->problem_id}"] ?? null) : null,
                $wsMap->get($sub->id),
                $regradesMap->get($sub->id)
            );
        })->values()->all();
    }

    /** GET /submissions/{id}. */
    public function show(User $user, string $id): array
    {
        $sub = Submission::findOrFail($id);
        $this->access->assertCanView($user, $sub);

        return $this->views->teacherView($sub, $user);
    }

    /**
     * Bài làm của một sinh viên cho một bài của hoạt động: lần nộp chính thức có điểm tự động cao nhất
     * (bằng điểm thì lấy lần nộp sau cùng), hoặc bản nháp nếu chưa nộp.
     */
    public function studentWork(User $user, string $activityId, string $studentId, string $problemId): array
    {
        abort_unless($this->staff->isStaff($user), 403, 'Only instructors can view student work.');

        $activity = Assignment::findOrFail($activityId);
        $this->access->assertCanViewStudentWork($user, $activity, $studentId);

        $ap = AssignmentProblem::where('assignment_id', $activityId)
            ->where('problem_id', $problemId)
            ->firstOrFail();

        $sub = Submission::where('context', $activityId)
            ->where('user_id', $studentId)
            ->where('problem_id', $problemId)
            ->whereIn('source', ['Assignments', 'ExamSession', 'Assignment'])
            ->whereDoesntHave('workspaceResult', function ($q) {
                $q->whereRaw("JSON_EXTRACT(sections, '$[0]._questionSubmission.part') IS NOT NULL");
            })
            ->orderByDesc('score')
            ->orderByDesc('submitted_at')
            ->orderByDesc('id')
            ->first();

        if ($sub) {
            return $this->views->teacherView($sub, $user);
        }

        return $this->views->unsubmittedWork($activity, $ap, $studentId, $problemId);
    }

    /**
     * POST /submissions/{id}/inspect: chạy lại bài làm của một câu so với đáp án mẫu hiện tại (không đổi điểm đã lưu).
     */
    public function inspect(User $user, string $id, ?string $part, string $questionId): array
    {
        $sub = Submission::findOrFail($id);
        abort_unless($this->access->canGradeSubmission($user, $sub), 403, 'Chỉ Giảng viên và Admin mới có quyền đối chiếu bài nộp.');

        $problem = Problem::with(['testCases.scripts', 'sqlSolutions', 'stageExercises'])->findOrFail($sub->problem_id);
        $part = strtoupper((string) ($part ?? 'SQL'));

        $activity = ($sub->context && $sub->context !== 'Practice') ? Assignment::find($sub->context) : null;
        $ap = $activity
            ? AssignmentProblem::where('assignment_id', $activity->id)->where('problem_id', $problem->id)->first()
            : null;
        $student = User::find($sub->user_id);
        $ws = WorkspaceSubmissionResult::find($sub->id);
        $history = Submission::where('user_id', $sub->user_id)
            ->where('problem_id', $sub->problem_id)
            ->where('source', $sub->source)
            ->where('context', $sub->context)
            ->orderBy('submitted_at')
            ->get();

        $reviewSections = $this->reviewService->buildReviewSections(
            $sub,
            $problem,
            $ap,
            ($ws && is_array($ws->sections)) ? $ws->sections : [],
            $activity,
            $student,
            $history
        );

        $targetQuestion = null;
        foreach ($reviewSections as $sec) {
            if (strtoupper((string) ($sec['part'] ?? '')) === $part) {
                foreach (($sec['questions'] ?? []) as $q) {
                    if (($q['id'] ?? '') === $questionId) {
                        $targetQuestion = $q;
                        break 2;
                    }
                }
            }
        }

        if (!$targetQuestion) {
            abort(404, 'Question not found in this submission');
        }

        return $this->reviewService->inspectQuestion($problem, $ap, $part, $targetQuestion);
    }
}
