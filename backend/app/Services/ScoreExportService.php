<?php

namespace App\Services;

use App\Models\Assignment;
use App\Models\ClassEnrollment;
use App\Models\ClassModel;
use App\Models\StudentIdentity;
use App\Models\Submission;
use App\Models\User;
use App\Services\Access\StaffAccess;

/**
 * Bảng điểm một lớp để giảng viên xuất ra Excel (trang Thống kê lớp).
 *
 * Quy tắc điểm (giống trang thống kê): mỗi sinh viên, mỗi bài toán lấy bài nộp chính thức có điểm cao nhất (bằng điểm
 * thì lần nộp sau), ưu tiên điểm giảng viên chấm tay; cộng lại theo số điểm của từng bài toán rồi đổi sang thang 10.
 * Khác trang thống kê: nộp thiếu bài toán thì bài thiếu tính 0 (vẫn có điểm). Chưa nộp gì thì ô để trống (null).
 * Ca thi của kỳ thi: chỉ có điểm khi kỳ thi đã công bố điểm và mọi bài đã nộp đều được chấm tay; không thì cả cột trống.
 */
class ScoreExportService
{
    public function __construct(
        protected readonly StaffAccess $staff,
    ) {
    }

    /** Lớp giảng viên được xuất điểm, kèm các bài tập / ca thi giao cho từng lớp. */
    public function options(User $user): array
    {
        $classes = $this->scopedClasses($user)->get();
        $activities = Assignment::with('classes:id')
            ->whereHas('classes', fn ($q) => $q->whereIn('classes.id', $classes->pluck('id')))
            ->orderBy('created_at')
            ->get();

        return [
            'classes' => $classes->map(fn (ClassModel $class) => [
                'id'         => (string) $class->id,
                'course'     => (string) $class->course,
                'term'       => (string) $class->term,
                'activities' => $activities
                    ->filter(fn (Assignment $a) => $a->classes->contains('id', $class->id))
                    ->map(fn (Assignment $a) => $this->activitySummary($a))
                    ->values()->all(),
            ])->values()->all(),
        ];
    }

    /** Bảng điểm của lớp cho các hoạt động đã chọn (chỉ những hoạt động giao cho lớp đó). */
    public function export(User $user, string $classId, array $activityIds): array
    {
        $class = $this->scopedClasses($user)->where('id', $classId)->first();
        abort_unless($class, 404, 'Không tìm thấy lớp hoặc bạn không phụ trách lớp này.');

        $activities = Assignment::with('assignmentProblems')
            ->whereIn('id', array_values(array_unique(array_map('strval', $activityIds))))
            ->whereHas('classes', fn ($q) => $q->where('classes.id', $class->id))
            ->orderBy('created_at')
            ->get();
        abort_if($activities->isEmpty(), 422, 'Chọn ít nhất một bài tập của lớp này.');

        $studentIds = ClassEnrollment::where('class_id', $class->id)->pluck('student_id')->map(fn ($id) => (string) $id)->all();
        $students = User::whereIn('id', $studentIds)->get(['id', 'name', 'email']);
        $codes = StudentIdentity::whereIn('user_id', $studentIds)->pluck('student_code', 'user_id');

        $best = $this->bestSubmissions($activities->pluck('id')->all(), $studentIds);

        $columns = [];
        $scores = [];
        foreach ($activities as $activity) {
            [$column, $byStudent] = $this->activityScores($activity, $best[(string) $activity->id] ?? []);
            $columns[] = $column;
            $scores[(string) $activity->id] = $byStudent;
        }

        $rows = $students->map(function (User $student) use ($codes, $scores) {
            $id = (string) $student->id;
            $code = (string) ($codes[$id] ?? '') ?: strtolower(trim(explode('@', (string) $student->email)[0] ?? ''));

            return [
                'studentCode' => $code,
                'name'        => (string) $student->name,
                'email'       => (string) $student->email,
                'scores'      => array_map(fn (array $byStudent) => $byStudent[$id] ?? null, $scores),
            ];
        })->sortBy(fn (array $row) => $row['studentCode'] . ' ' . $row['name'])->values()->all();

        return [
            'class'      => ['id' => (string) $class->id, 'course' => (string) $class->course, 'term' => (string) $class->term],
            'activities' => $columns,
            'students'   => $rows,
        ];
    }

    private function scopedClasses(User $user)
    {
        $query = ClassModel::query()->orderBy('term')->orderBy('id');
        if (!$this->staff->seesEverything($user)) {
            $query->where('instructor_id', $user->id);
        }

        return $query;
    }

    private function activitySummary(Assignment $activity): array
    {
        $isExamination = !empty($activity->examination_id);

        return [
            'id'        => (string) $activity->id,
            'title'     => (string) $activity->title,
            'isExam'    => (bool) ($isExamination || $activity->exam_mode),
            'published' => !$isExamination || (bool) $activity->show_scores_after_submit,
            'closes'    => $activity->closes?->toIso8601String(),
        ];
    }

    /**
     * Bài nộp đại diện cho mỗi (hoạt động, sinh viên, bài toán): điểm tự động cao nhất, bằng điểm thì lần nộp sau.
     * Chỉ bài nộp chính thức (không tính lần lưu từng câu).
     *
     * @return array<string, array<string, array<string, Submission>>> [hoạt động][sinh viên][bài toán]
     */
    private function bestSubmissions(array $activityIds, array $studentIds): array
    {
        if ($studentIds === []) {
            return [];
        }
        $subs = Submission::whereIn('context', $activityIds)
            ->whereIn('user_id', $studentIds)
            ->whereIn('source', ['Assignments', 'ExamSession', 'Assignment'])
            ->whereDoesntHave('workspaceResult', function ($q) {
                $q->whereRaw("JSON_EXTRACT(sections, '$[0]._questionSubmission.part') IS NOT NULL");
            })
            ->orderByDesc('submitted_at')
            ->get(['id', 'context', 'user_id', 'problem_id', 'score', 'evaluated_score', 'submitted_at']);

        $best = [];
        foreach ($subs as $sub) {
            $current = $best[(string) $sub->context][(string) $sub->user_id][(string) $sub->problem_id] ?? null;
            if ($current === null || (float) ($sub->score ?? 0) > (float) ($current->score ?? 0)) {
                $best[(string) $sub->context][(string) $sub->user_id][(string) $sub->problem_id] = $sub;
            }
        }

        return $best;
    }

    /**
     * @param  array<string, array<string, Submission>>  $byStudent [sinh viên][bài toán]
     * @return array{0: array<string, mixed>, 1: array<string, float|null>}
     */
    private function activityScores(Assignment $activity, array $byStudent): array
    {
        $points = [];
        foreach ($activity->assignmentProblems as $ap) {
            $points[(string) $ap->problem_id] = max(1.0, (float) $ap->points);
        }
        $total = array_sum($points);
        $column = $this->activitySummary($activity);
        $column['note'] = null;

        $isExamination = !empty($activity->examination_id);
        if ($isExamination && !$activity->show_scores_after_submit) {
            $column['note'] = 'unpublished';

            return [$column, []];
        }

        $scores = [];
        foreach ($byStudent as $studentId => $problems) {
            $raw = 0.0;
            $counted = false;
            foreach ($problems as $problemId => $sub) {
                if (!isset($points[$problemId])) {
                    continue;
                }
                if ($isExamination && $sub->evaluated_score === null) {
                    $column['note'] = 'ungraded';

                    return [$column, []];
                }
                $value = $sub->evaluated_score !== null ? (float) $sub->evaluated_score : (float) ($sub->score ?? 0);
                $raw += min($points[$problemId], max(0.0, $value));
                $counted = true;
            }
            if ($counted && $total > 0) {
                $scores[(string) $studentId] = round(min(10.0, $raw / $total * 10.0), 2);
            }
        }

        return [$column, $scores];
    }
}
