<?php
/**
 * DEMO DATA ONLY. Load the students of Students_Performance_Dataset.csv, enroll each in one of the courses in the
 * catalogue and score them with the model, so the dashboards have something to show.
 *
 *   php tools/import_dataset.php ml/data/Students_Performance_Dataset.csv [--limit=N] [--advisors=advisor1,advisor2]
 *                                [--semester="2026/1"] [--with-final]
 *
 * Needs classes that have a lecturer (database/seed_courses.sql + database/seed_demo.sql); students are spread over those classes. The dataset's own IDs (S1000...) are replaced with IDs in the system's
 * Student ID format  B + faculty (00-15) + enrolment year + 5-digit number  (e.g. B122210001); the mapping is printed for
 * the first rows. Students are spread over the catalogue courses in turn. Real students enroll themselves instead.
 * The final exam score is NOT stored unless you pass --with-final.
 */
if (PHP_SAPI !== 'cli') {
    exit("Run this from the command line.\n");
}
require __DIR__ . '/../includes/bootstrap.php';
require __DIR__ . '/../includes/records.php';

$file = null;
$opt = [];
foreach (array_slice($argv, 1) as $a) {
    if (str_starts_with($a, '--')) {
        [$k, $v] = array_pad(explode('=', substr($a, 2), 2), 2, '1');
        $opt[$k] = $v;
    } else {
        $file = $a;
    }
}
if (!$file || !is_file($file)) {
    exit("Usage: php tools/import_dataset.php <file.csv> [--limit=N] [--advisors=a1,a2] [--semester=X] [--with-final]\n");
}
$pdo = db();
$courses = $pdo->query('SELECT c.id, c.code FROM courses c JOIN course_lecturers cl ON cl.course_id = c.id ORDER BY c.id')->fetchAll();
if (!$courses) {
    exit("No classes with a lecturer yet. Import database/seed_courses.sql and database/seed_demo.sql first.\n");
}
$semester = $opt['semester'] ?? ($GLOBALS['SPP_CONFIG']['default_semester'] ?? 'Current');
$advisors = [];
foreach (array_filter(array_map('trim', explode(',', $opt['advisors'] ?? ''))) as $aid) {
    $st = $pdo->prepare("SELECT id FROM users WHERE user_id = ? AND role = 'advisor'");
    $st->execute([$aid]);
    if ($id = $st->fetchColumn()) {
        $advisors[] = (int) $id;
    }
}
$faculty = ['CS' => '03', 'Engineering' => '05', 'Business' => '08', 'Mathematics' => '12'];   // demo mapping department -> faculty code

$fh = fopen($file, 'rb');
$header = array_map('trim', fgetcsv($fh, 0, ',', '"', ''));
$header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0]);
$ix = array_flip($header);
foreach (['Student_ID', 'Midterm_Score', 'Assignments_Avg', 'Quizzes_Avg', 'Participation_Score', 'Projects_Score'] as $need) {
    if (!isset($ix[$need])) {
        exit("The CSV has no $need column.\n");
    }
}
$limit = (int) ($opt['limit'] ?? 100000);
$t = microtime(true);
$n = 0;
$skipped = 0;
$pdo->beginTransaction();
while (($row = fgetcsv($fh, 0, ',', '"', '')) !== false && $n < $limit) {
    if (count(array_filter($row, fn($v) => trim((string) $v) !== '')) === 0) {
        continue;
    }
    $g = fn(string $h) => isset($ix[$h]) ? trim((string) $row[$ix[$h]]) : '';
    $dept = $g('Department');
    $matric = 'B' . ($faculty[$dept] ?? '00') . sprintf('%02d', 22 + $n % 5) . sprintf('%05d', 10001 + $n);
    $course = $courses[$n % count($courses)];
    $name = trim($g('First_Name') . ' ' . $g('Last_Name'));
    $marks = [
        'advisorDbId' => $advisors ? $advisors[$n % count($advisors)] : null,
        'studyHours' => rec_num($g('Study_Hours_per_Week')), 'sleep' => rec_num($g('Sleep_Hours_per_Night')),
        'stress' => ($s = rec_num($g('Stress_Level (1-10)'))) !== null ? (int) round($s) : null,
        'attendance' => rec_num($g('Attendance (%)')), 'final' => isset($opt['with-final']) ? rec_num($g('Final_Score')) : null,
        'scores' => [
            'midterm' => rec_num($g('Midterm_Score')), 'assignments' => rec_num($g('Assignments_Avg')), 'quizzes' => rec_num($g('Quizzes_Avg')),
            'participation' => rec_num($g('Participation_Score')), 'projects' => rec_num($g('Projects_Score')),
        ],
    ];
    if (in_array(null, $marks['scores'], true) || $name === '') {
        $skipped++;
        $n++;
        continue;
    }
    [$enrId] = rec_enroll($matric, $name, (int) $course['id'], $semester);
    $pdo->prepare('UPDATE student_records SET department = ? WHERE matric_no = ?')->execute([$dept ?: null, $matric]);
    rec_write_marks(null, rec_enrollment($enrId), $marks);
    if ($n < 3) {
        echo "  {$g('Student_ID')} -> $matric  $name ($dept)  enrolled in {$course['code']}\n";
    }
    $n++;
}
$pdo->commit();
fclose($fh);
printf("Loaded %d students (%d skipped) in %.1fs, spread over %d courses, semester %s.\n", $n - $skipped, $skipped, microtime(true) - $t, count($courses), $semester);
