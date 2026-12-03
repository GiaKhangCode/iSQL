<?php

namespace App\Services\Grading;

use App\Models\Assignment;
use App\Models\Submission;

/**
 * Sinh viên được thấy điểm khi nào.
 *
 * - Luyện tập và bài tập thường: thấy ngay.
 * - Ca thi của kỳ thi (examination_id có giá trị): chỉ khi kỳ thi bật "công bố điểm" VÀ giảng viên đã chấm, lưu điểm
 *   bài đó (evaluated_score). Không có bước công bố riêng; bật/tắt công tắc có hiệu lực với cả bài đã chấm.
 *
 * Bài thi đã công bố chỉ cho sinh viên thấy điểm giảng viên chấm (điểm cuối, điểm và nhận xét từng câu), không thấy
 * điểm tự động hay kết quả chấm tự động.
 */
final class ScoreVisibility
{
    public static function isExam(?Assignment $activity): bool
    {
        return $activity !== null && !empty($activity->examination_id);
    }

    /** Thấy điểm ngay khi nộp, không cần chờ chấm tay. */
    public static function immediate(?Assignment $activity): bool
    {
        return !self::isExam($activity);
    }

    public static function visible(?Assignment $activity, ?Submission $submission): bool
    {
        if (!self::isExam($activity)) {
            return true;
        }

        return $activity->show_scores_after_submit && $submission?->evaluated_score !== null;
    }

    /** Điều kiện SQL trên bảng `submissions`: bài nộp mà sinh viên chưa được thấy điểm. */
    public static function hiddenSql(): string
    {
        return 'EXISTS (SELECT 1 FROM assignments hidden WHERE hidden.id = submissions.context'
            . ' AND hidden.examination_id IS NOT NULL'
            . ' AND (COALESCE(hidden.show_scores_after_submit, 0) = 0 OR submissions.evaluated_score IS NULL))';
    }

    /**
     * Kết quả từng câu của bài thi đã công bố, bản gửi cho sinh viên: bài làm, điểm và nhận xét giảng viên chấm.
     *
     * @param  array<int, array<string, mixed>>  $sections
     * @return array<int, array<string, mixed>>
     */
    public static function manualSections(array $sections): array
    {
        $keep = array_flip(['id', 'description', 'query', 'manualScore', 'manualMaxScore', 'manualFeedback']);

        return array_values(array_map(fn (array $section) => [
            'part'      => $section['part'] ?? null,
            'questions' => array_values(array_map(
                fn (array $question) => array_intersect_key($question, $keep),
                $section['questions'] ?? []
            )),
        ], $sections));
    }
}
