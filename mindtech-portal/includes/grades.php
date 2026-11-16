<?php
// Shared automatic grade computation helper used by instructor, student, and admin views.

function grade_categories(): array {
    return [
        'activity'   => 'Activity',
        'laboratory' => 'Laboratory',
        'quiz'       => 'Quiz',
        'exam'       => 'Exam',
        'other'      => 'Other',
    ];
}

function default_grading_weights(): array {
    return [
        'activity'   => 20.00,
        'laboratory' => 25.00,
        'quiz'       => 25.00,
        'exam'       => 30.00,
        'other'      => 0.00,
    ];
}

function fmt_grade(string|float|int|null $n, int $decimals = 2): string {
    if ($n === null || $n === '') return '';
    return rtrim(rtrim(number_format((float) $n, $decimals, '.', ''), '0'), '.');
}

function get_class_weights(PDO $pdo, int $classId): array {
    $weights = default_grading_weights();
    $stmt = $pdo->prepare('SELECT category, weight FROM grading_weights WHERE class_id = ?');
    $stmt->execute([$classId]);
    $rows = $stmt->fetchAll();

    if (!empty($rows)) {
        foreach (array_keys($weights) as $cat) {
            $weights[$cat] = 0.00;
        }
        foreach ($rows as $r) {
            if (isset($weights[$r['category']])) {
                $weights[$r['category']] = (float) $r['weight'];
            }
        }
    }
    return $weights;
}

/**
 * Computes category breakdowns, attendance summary, and overall weighted grade
 * for all enrolled students in a class (or a single student when $onlyStudentId is provided).
 */
function compute_class_standing(PDO $pdo, int $classId, ?int $onlyStudentId = null): array {
    $categories = grade_categories();
    $weights = get_class_weights($pdo, $classId);

    // 1. Fetch assessments in this class grouped by category
    $aStmt = $pdo->prepare(
        'SELECT id, category, max_score FROM assessments WHERE class_id = ? ORDER BY id ASC'
    );
    $aStmt->execute([$classId]);
    $assessments = $aStmt->fetchAll();

    $catMax = array_fill_keys(array_keys($categories), 0.0);
    $catCount = array_fill_keys(array_keys($categories), 0);
    $assessmentMap = [];

    foreach ($assessments as $a) {
        $aid = (int) $a['id'];
        $cat = $a['category'];
        $max = (float) $a['max_score'];
        if (isset($catMax[$cat])) {
            $catMax[$cat] += $max;
            $catCount[$cat]++;
            $assessmentMap[$aid] = ['category' => $cat, 'max_score' => $max];
        }
    }

    // Sum of weights for categories that have at least one assessment
    $activeWeightSum = 0.0;
    foreach ($weights as $cat => $w) {
        if ($w > 0 && $catMax[$cat] > 0) {
            $activeWeightSum += $w;
        }
    }

    // 2. Fetch enrolled students
    if ($onlyStudentId !== null) {
        $stStmt = $pdo->prepare(
            'SELECT u.id AS student_id, u.first_name, u.last_name, u.username
             FROM enrollments e
             JOIN users u ON u.id = e.student_id
             WHERE e.class_id = ? AND e.student_id = ?
             LIMIT 1'
        );
        $stStmt->execute([$classId, $onlyStudentId]);
    } else {
        $stStmt = $pdo->prepare(
            'SELECT u.id AS student_id, u.first_name, u.last_name, u.username
             FROM enrollments e
             JOIN users u ON u.id = e.student_id
             WHERE e.class_id = ?
             ORDER BY u.last_name ASC, u.first_name ASC, u.id ASC'
        );
        $stStmt->execute([$classId]);
    }
    $enrolled = $stStmt->fetchAll();

    // 3. Fetch scores for this class
    $scoresByStudent = [];
    if (!empty($enrolled) && !empty($assessmentMap)) {
        if ($onlyStudentId !== null) {
            $scStmt = $pdo->prepare(
                'SELECT s.assessment_id, s.student_id, s.score
                 FROM scores s
                 JOIN assessments a ON a.id = s.assessment_id
                 WHERE a.class_id = ? AND s.student_id = ?'
            );
            $scStmt->execute([$classId, $onlyStudentId]);
        } else {
            $scStmt = $pdo->prepare(
                'SELECT s.assessment_id, s.student_id, s.score
                 FROM scores s
                 JOIN assessments a ON a.id = s.assessment_id
                 WHERE a.class_id = ?'
            );
            $scStmt->execute([$classId]);
        }
        foreach ($scStmt->fetchAll() as $row) {
            $sid = (int) $row['student_id'];
            $aid = (int) $row['assessment_id'];
            $scoresByStudent[$sid][$aid] = (float) $row['score'];
        }
    }

    // 4. Fetch attendance summary per student
    $attByStudent = [];
    if (!empty($enrolled)) {
        if ($onlyStudentId !== null) {
            $attStmt = $pdo->prepare(
                'SELECT student_id,
                        SUM(status = "present") AS present_cnt,
                        SUM(status = "late")    AS late_cnt,
                        SUM(status = "absent")  AS absent_cnt,
                        SUM(status = "excused") AS excused_cnt,
                        COUNT(*)                AS total_cnt
                 FROM attendance
                 WHERE class_id = ? AND student_id = ?
                 GROUP BY student_id'
            );
            $attStmt->execute([$classId, $onlyStudentId]);
        } else {
            $attStmt = $pdo->prepare(
                'SELECT student_id,
                        SUM(status = "present") AS present_cnt,
                        SUM(status = "late")    AS late_cnt,
                        SUM(status = "absent")  AS absent_cnt,
                        SUM(status = "excused") AS excused_cnt,
                        COUNT(*)                AS total_cnt
                 FROM attendance
                 WHERE class_id = ?
                 GROUP BY student_id'
            );
            $attStmt->execute([$classId]);
        }
        foreach ($attStmt->fetchAll() as $row) {
            $attByStudent[(int) $row['student_id']] = $row;
        }
    }

    // 5. Compute standing per student
    $studentRows = [];
    foreach ($enrolled as $st) {
        $sid = (int) $st['student_id'];
        $catEarned = array_fill_keys(array_keys($categories), 0.0);
        $catGradedCount = array_fill_keys(array_keys($categories), 0);

        foreach ($assessmentMap as $aid => $meta) {
            $cat = $meta['category'];
            if (isset($scoresByStudent[$sid][$aid])) {
                $catEarned[$cat] += $scoresByStudent[$sid][$aid];
                $catGradedCount[$cat]++;
            }
        }

        $catBreakdowns = [];
        $weightedAccum = 0.0;
        foreach ($categories as $cat => $label) {
            $max = $catMax[$cat];
            $earned = $catEarned[$cat];
            $w = $weights[$cat];
            $pct = $max > 0 ? ($earned / $max) * 100.0 : null;
            $contribution = ($pct !== null && $w > 0) ? ($pct * $w) / 100.0 : 0.0;

            if ($pct !== null && $w > 0) {
                $weightedAccum += ($pct * $w);
            }

            $catBreakdowns[$cat] = [
                'label'        => $label,
                'weight'       => $w,
                'count'        => $catCount[$cat],
                'graded_count' => $catGradedCount[$cat],
                'earned'       => $earned,
                'max'          => $max,
                'pct'          => $pct !== null ? round($pct, 2) : null,
                'contribution' => round($contribution, 2),
            ];
        }

        $overallGrade = $activeWeightSum > 0 ? round($weightedAccum / $activeWeightSum, 2) : null;

        $att = $attByStudent[$sid] ?? null;
        $attTotal = $att ? (int) $att['total_cnt'] : 0;
        $attAttended = $att ? ((int) $att['present_cnt'] + (int) $att['late_cnt'] + (int) $att['excused_cnt']) : 0;
        $attRate = $attTotal > 0 ? round(($attAttended / $attTotal) * 100.0, 1) : null;

        $studentRows[$sid] = [
            'student_id'   => $sid,
            'name'         => trim($st['first_name'] . ' ' . $st['last_name']),
            'username'     => $st['username'],
            'categories'   => $catBreakdowns,
            'overall'      => $overallGrade,
            'passed'       => $overallGrade !== null ? ($overallGrade >= 75.0) : null,
            'att_total'    => $attTotal,
            'att_present'  => $att ? (int) $att['present_cnt'] : 0,
            'att_late'     => $att ? (int) $att['late_cnt'] : 0,
            'att_absent'   => $att ? (int) $att['absent_cnt'] : 0,
            'att_excused'  => $att ? (int) $att['excused_cnt'] : 0,
            'att_rate'     => $attRate,
        ];
    }

    return [
        'weights'           => $weights,
        'active_weight_sum' => $activeWeightSum,
        'cat_max'           => $catMax,
        'cat_count'         => $catCount,
        'students'          => $studentRows,
    ];
}
