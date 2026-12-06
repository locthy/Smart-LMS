<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Pedagogical explanation (TreeSHAP translation) and intervention email draft generator.
 *
 * @package    local_early_warning
 * @copyright  2026 Smart-LMS Team
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_early_warning;

defined('MOODLE_INTERNAL') || die();

/**
 * Translates FastAPI TreeSHAP feature contributions into localized (EN/VI) pedagogical advice and email drafts.
 */
class intervention_advisor {
    /**
     * Resolve target language ('en' or 'vi') from explicit override, course setting, or user UI.
     *
     * @param \stdClass|null $course Optional course record (uses $course->lang when set).
     * @param string|null $lang Optional explicit language code.
     * @return string Normalized language code ('en' or 'vi').
     */
    public static function resolve_language(?\stdClass $course = null, ?string $lang = null): string {
        $candidates = [];
        if ($lang !== null && $lang !== '') {
            $candidates[] = $lang;
        }
        if ($course !== null && !empty($course->lang)) {
            $candidates[] = $course->lang;
        }
        if ((!defined('CLI_SCRIPT') || !CLI_SCRIPT) && function_exists('current_language')) {
            $candidates[] = current_language();
        }

        foreach ($candidates as $candidate) {
            $short = strtolower(substr(trim((string)$candidate), 0, 2));
            if ($short === 'en' || $short === 'vi') {
                return $short;
            }
        }

        return 'vi';
    }

    /**
     * Extract Top-3 TreeSHAP feature contributions from the FastAPI evaluation response.
     *
     * @param \stdClass $evaluation FastAPI prediction response.
     * @param \stdClass $f Student feature vector.
     * @return array List of stdClass{feature, value, shap_value}.
     */
    private static function extract_top_shap_features(\stdClass $evaluation, \stdClass $f): array {
        if (!empty($evaluation->top_features) && is_array($evaluation->top_features)) {
            $items = [];
            foreach (array_slice($evaluation->top_features, 0, 3) as $item) {
                $obj = (object)$item;
                $name = (string)($obj->feature ?? '');
                if ($name === '') {
                    continue;
                }
                $items[] = (object)[
                    'feature' => $name,
                    'value' => $obj->value ?? ($f->{$name} ?? 0),
                    'shap_value' => (float)($obj->shap_value ?? 0.0),
                ];
            }
            if (!empty($items)) {
                return $items;
            }
        }

        $contribs = (array)($evaluation->shap_contributions ?? []);
        if (empty($contribs)) {
            return [];
        }

        uasort($contribs, static fn($a, $b): int => abs((float)$b) <=> abs((float)$a));
        $items = [];
        foreach (array_slice($contribs, 0, 3, true) as $name => $shap) {
            $items[] = (object)[
                'feature' => (string)$name,
                'value' => $f->{$name} ?? 0,
                'shap_value' => (float)$shap,
            ];
        }
        return $items;
    }

    /**
     * Format a single TreeSHAP feature contribution into an accurate EN/VI pedagogical sentence.
     *
     * @param string $feature Feature name.
     * @param mixed $value Exact student metric value.
     * @param float $shap TreeSHAP contribution (>0 increases risk, <0 reduces risk).
     * @param string $lang Normalized language ('en' or 'vi').
     * @return string
     */
    private static function format_shap_reason(string $feature, $value, float $shap, string $lang): string {
        $increasesrisk = $shap > 0;
        $impact = $lang === 'en'
            ? sprintf('%s risk (SHAP %+.3f)', $increasesrisk ? 'increases' : 'reduces', $shap)
            : sprintf('%s rủi ro (SHAP %+.3f)', $increasesrisk ? 'tăng' : 'giảm', $shap);

        $templates = [
            'vi' => [
                'max_consecutive_days_without_access' => static fn($v): string => sprintf(
                    'Chuỗi ngày không truy cập dài nhất: %d ngày liên tiếp [%s].',
                    (int)$v,
                    $impact
                ),
                'days_with_logs_avg' => static fn($v): string => sprintf(
                    'Tần suất truy cập trung bình: %.2f ngày hoạt động/tuần [%s].',
                    (float)$v,
                    $impact
                ),
                'first_log_days_diff' => static fn($v): string => sprintf(
                    'Thời điểm bắt đầu vào khóa học: sau ngày khai giảng %d ngày [%s].',
                    (int)$v,
                    $impact
                ),
                'missed_assigns' => static fn($v): string => sprintf(
                    'Số bài tập chưa nộp: %d bài [%s].',
                    (int)$v,
                    $impact
                ),
                'delay_avg' => static fn($v): string => sprintf(
                    'Độ trễ nộp bài trung bình: %.1f giờ so với hạn chót [%s].',
                    (float)$v,
                    $impact
                ),
                'quiz_avg_score' => static fn($v): string => sprintf(
                    'Điểm kiểm tra trung bình: %.1f/100 [%s].',
                    (float)$v,
                    $impact
                ),
                'quiz_drop_pct' => static fn($v): string => sprintf(
                    'Biến động giảm điểm quiz: %.1f%% [%s].',
                    (float)$v,
                    $impact
                ),
                'course_progress' => static fn($v): string => sprintf(
                    'Tiến độ khóa học hiện tại: %.0f%% [%s].',
                    ((float)$v) * 100.0,
                    $impact
                ),
                'total_weeks' => static fn($v): string => sprintf(
                    'Tổng thời lượng khóa học: %d tuần [%s].',
                    (int)$v,
                    $impact
                ),
            ],
            'en' => [
                'max_consecutive_days_without_access' => static fn($v): string => sprintf(
                    'Longest inactivity streak: %d consecutive day(s) without access [%s].',
                    (int)$v,
                    $impact
                ),
                'days_with_logs_avg' => static fn($v): string => sprintf(
                    'Average engagement frequency: %.2f active day(s)/week [%s].',
                    (float)$v,
                    $impact
                ),
                'first_log_days_diff' => static fn($v): string => sprintf(
                    'Course entry timing: %d day(s) after course start [%s].',
                    (int)$v,
                    $impact
                ),
                'missed_assigns' => static fn($v): string => sprintf(
                    'Unsubmitted assignments: %d missed assignment(s) [%s].',
                    (int)$v,
                    $impact
                ),
                'delay_avg' => static fn($v): string => sprintf(
                    'Average submission delay: %.1f hour(s) past deadline [%s].',
                    (float)$v,
                    $impact
                ),
                'quiz_avg_score' => static fn($v): string => sprintf(
                    'Average quiz score: %.1f/100 [%s].',
                    (float)$v,
                    $impact
                ),
                'quiz_drop_pct' => static fn($v): string => sprintf(
                    'Quiz score decline: %.1f%% [%s].',
                    (float)$v,
                    $impact
                ),
                'course_progress' => static fn($v): string => sprintf(
                    'Current course progress: %.0f%% [%s].',
                    ((float)$v) * 100.0,
                    $impact
                ),
                'total_weeks' => static fn($v): string => sprintf(
                    'Total course duration: %d week(s) [%s].',
                    (int)$v,
                    $impact
                ),
            ],
        ];

        $langmap = $templates[$lang];
        if (isset($langmap[$feature])) {
            return $langmap[$feature]($value);
        }

        return sprintf('%s = %s [%s].', $feature, is_scalar($value) ? (string)$value : json_encode($value), $impact);
    }

    /**
     * Generate plain-language pedagogical explanations (EN or VI) from Top-3 TreeSHAP contributions.
     *
     * @param \stdClass $evaluation Prediction response from FastAPI (/risk/predict).
     * @param object|array $features Student feature snapshot.
     * @param string|null $lang Optional explicit language ('en' or 'vi').
     * @param \stdClass|null $course Optional course record for course-level language detection.
     * @return string Formatted pedagogical explanation.
     */
    public static function generateAdvice(
        \stdClass $evaluation,
        $features,
        ?string $lang = null,
        ?\stdClass $course = null
    ): string {
        $f = (object)$features;
        $targetlang = self::resolve_language($course, $lang);
        $topfeatures = self::extract_top_shap_features($evaluation, $f);

        $reasons = [];
        foreach ($topfeatures as $item) {
            $reasons[] = self::format_shap_reason(
                $item->feature,
                $item->value,
                $item->shap_value,
                $targetlang
            );
        }

        if (empty($reasons)) {
            $quizavg = (float)($f->quiz_avg_score ?? 0.0);
            $daysavg = (float)($f->days_with_logs_avg ?? 0.0);
            if ($targetlang === 'en') {
                return sprintf(
                    'Steady learning progress: Maintaining %.2f active days/week and averaging %.1f/100 on quizzes.',
                    $daysavg,
                    $quizavg
                );
            }
            return sprintf(
                'Tiến độ học tập ổn định: Duy trì trung bình %.2f ngày hoạt động/tuần và điểm kiểm tra trung bình %.1f/100.',
                $daysavg,
                $quizavg
            );
        }

        return implode("\n", array_map(static fn(string $r): string => '- ' . $r, $reasons));
    }

    /**
     * Draft a supportive intervention email (EN or VI) for the instructor to review and send.
     *
     * @param \stdClass $student Student user record.
     * @param \stdClass $course Course record.
     * @param \stdClass $evaluation Prediction response from FastAPI (/risk/predict).
     * @param string $advice Pedagogical explanation from generateAdvice().
     * @param string|null $lang Optional explicit language ('en' or 'vi').
     * @return \stdClass Object containing subject and body.
     */
    public static function draftInterventionEmail(
        \stdClass $student,
        \stdClass $course,
        \stdClass $evaluation,
        string $advice,
        ?string $lang = null
    ): \stdClass {
        $targetlang = self::resolve_language($course, $lang);
        $studentname = trim(($student->firstname ?? '') . ' ' . ($student->lastname ?? ''));
        if ($studentname === '') {
            $studentname = $student->username ?? ($targetlang === 'en' ? 'Student' : 'bạn');
        }
        $coursename = $course->fullname ?? ($course->shortname ?? ($targetlang === 'en' ? 'the course' : 'khóa học'));
        $level = (string)($evaluation->risk_level ?? risk_manager::RISK_BORDERLINE);

        if ($targetlang === 'en') {
            if ($level === risk_manager::RISK_AT_RISK) {
                $subject = "[Smart-LMS] Academic Check-in & Support for {$coursename}";
                $body = "Dear {$studentname},\n\n"
                    . "Your instructor for {$coursename} noticed that your recent learning progress shows a few challenges:\n"
                    . "{$advice}\n\n"
                    . "We want to support you in getting back on track. "
                    . "Please reply to this email or book a slot during this week's office hours so we can work through any difficulties with the lectures or assignments together.\n\n"
                    . "Best regards,\nInstructor, {$coursename}";
            } else if ($level === risk_manager::RISK_BORDERLINE) {
                $subject = "[Smart-LMS] Learning Progress Reminder for {$coursename}";
                $body = "Dear {$studentname},\n\n"
                    . "The learning system for {$coursename} flagged a few areas to keep an eye on:\n"
                    . "{$advice}\n\n"
                    . "Please set aside time to review this week's materials and submit upcoming assignments ahead of the deadline. "
                    . "If any topic is unclear, feel free to reach out or post in the course forum.\n\n"
                    . "Wishing you a great week,\nInstructor, {$coursename}";
            } else {
                $subject = "[Smart-LMS] Positive Learning Progress in {$coursename}";
                $body = "Dear {$studentname},\n\n"
                    . "Great job maintaining strong learning momentum in {$coursename}.\n"
                    . "{$advice}\n\n"
                    . "Keep up the proactive effort in the coming weeks!\n\n"
                    . "Best regards,\nInstructor, {$coursename}";
            }
        } else if ($level === risk_manager::RISK_AT_RISK) {
            $subject = "[Smart-LMS] Thăm hỏi và hỗ trợ học tập môn {$coursename}";
            $body = "Chào {$studentname},\n\n"
                . "Giảng viên phụ trách môn {$coursename} nhận thấy tiến độ học tập của bạn trong thời gian gần đây đang gặp một số trở ngại:\n"
                . "{$advice}\n\n"
                . "Thầy/Cô rất mong muốn đồng hành để giúp bạn kịp thời bắt nhịp lại với lớp. "
                . "Bạn vui lòng phản hồi email này hoặc đặt lịch trao đổi trực tiếp trong giờ tiếp sinh viên (office hours) tuần này để chúng ta cùng tháo gỡ khó khăn về bài giảng hoặc bài tập nhé.\n\n"
                . "Trân trọng,\nGiảng viên môn {$coursename}";
        } else if ($level === risk_manager::RISK_BORDERLINE) {
            $subject = "[Smart-LMS] Nhắc nhở tiến độ học tập môn {$coursename}";
            $body = "Chào {$studentname},\n\n"
                . "Hệ thống học tập môn {$coursename} ghi nhận một vài điểm bạn cần lưu ý để giữ vững kết quả:\n"
                . "{$advice}\n\n"
                . "Bạn hãy dành thời gian rà soát lại các tài liệu tuần hiện tại và hoàn thành sớm các bài tập sắp đến hạn. "
                . "Nếu có phần kiến thức nào chưa rõ, đừng ngần ngại nhắn tin hoặc trao đổi trên diễn đàn môn học nhé.\n\n"
                . "Chúc bạn học tốt,\nGiảng viên môn {$coursename}";
        } else {
            $subject = "[Smart-LMS] Ghi nhận tiến độ tích cực môn {$coursename}";
            $body = "Chào {$studentname},\n\n"
                . "Chúc mừng bạn đang duy trì phong độ học tập rất tốt ở môn {$coursename}.\n"
                . "{$advice}\n\n"
                . "Hãy tiếp tục phát huy tinh thần học tập chủ động này trong các tuần tiếp theo nhé!\n\n"
                . "Trân trọng,\nGiảng viên môn {$coursename}";
        }

        return (object)[
            'subject' => $subject,
            'body' => $body,
        ];
    }
}
