<?php
/**
 * Brings an older database up to the current schema. Used by tools/upgrade_db.php and run automatically
 * (once per login session) by db(), so a database that was created by an earlier version of this project keeps working
 * after the files are replaced, even if nobody ran the upgrade by hand.
 *
 *   1. courses.lecturer_id -> course_lecturers, then drops the old column.
 *   2. Splits any course row that had several lecturers into one row per lecturer (a class = one subject with one lecturer).
 *   3. Allows duplicate course codes and enforces one lecturer per course row.
 *   4. enrollments: the five mark columns may be empty (a student enrolls first; marks come later).
 *   5. Drops enrollments.lecturer_id (NOT NULL, from an intermediate version) that made every enroll fail.
 *   6. Creates course_lecturers / chat_messages if they are missing.
 */
declare(strict_types=1);

/** True when nothing needs upgrading (cheap checks only). */
function spp_schema_current(PDO $pdo): bool
{
    $q = fn(string $sql) => $pdo->query($sql)->fetchColumn();
    if ($q("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('course_lecturers', 'chat_messages')") < 2) {
        return false;
    }
    if ($q("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'chat_messages' AND COLUMN_NAME = 'session_id'") == 0) {
        return false;
    }
    if ($q("SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'enrollments' AND COLUMN_NAME = 'midterm_score'") !== 'YES') {
        return false;
    }
    if ($q("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'courses' AND COLUMN_NAME = 'lecturer_id'") > 0) {
        return false;
    }
    // an intermediate version put a NOT NULL lecturer_id on enrollments; the lecturer now comes from course_lecturers
    if ($q("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'enrollments' AND COLUMN_NAME = 'lecturer_id'") > 0) {
        return false;
    }
    if ($q("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'courses' AND INDEX_NAME = 'uq_courses_code'") > 0) {
        return false;
    }
    // one lecturer per course row = a unique index on course_lecturers(course_id) alone
    return (int) $q("SELECT COUNT(*) FROM (SELECT INDEX_NAME FROM information_schema.STATISTICS
                      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'course_lecturers' AND NON_UNIQUE = 0
                      GROUP BY INDEX_NAME HAVING COUNT(*) = 1 AND MAX(COLUMN_NAME) = 'course_id') t") > 0;
}

/** Run the upgrade (safe to repeat). $say receives one progress line at a time. */
function spp_upgrade_db(PDO $pdo, ?callable $say = null): void
{
    $say ??= static function (string $m): void {
    };
    $pdo->query("SELECT GET_LOCK('spp_upgrade', 30)")->fetchColumn();   // two requests must not upgrade at the same time
    try {
        if (spp_schema_current($pdo)) {
            return;
        }
        $pdo->exec('CREATE TABLE IF NOT EXISTS chat_messages (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id BIGINT UNSIGNED NOT NULL, session_id VARCHAR(64) NULL, sender ENUM(\'user\', \'bot\') NOT NULL,
            content TEXT NOT NULL, intent VARCHAR(32) NULL, course_code VARCHAR(20) NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_chat_user (user_id, id), INDEX idx_chat_session (user_id, session_id), CONSTRAINT fk_chat_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE) ENGINE=InnoDB');
        $col = fn(string $t, string $c) => (bool) $pdo->query(
            'SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ' . $pdo->quote($t) . ' AND COLUMN_NAME = ' . $pdo->quote($c)
        )->fetchColumn();

        if (!$col('chat_messages', 'session_id')) {
            $pdo->exec("ALTER TABLE chat_messages ADD COLUMN session_id VARCHAR(64) NULL AFTER user_id");
            try {
                $pdo->exec("ALTER TABLE chat_messages ADD INDEX idx_chat_session (user_id, session_id)");
            } catch (Throwable $e) {}
            $pdo->exec("UPDATE chat_messages SET session_id = CONCAT('sess_', DATE_FORMAT(created_at, '%Y%m%d')) WHERE session_id IS NULL");
            $say("Added session_id to chat_messages.");
        }

        $pdo->exec('CREATE TABLE IF NOT EXISTS course_lecturers (
            course_id INT UNSIGNED NOT NULL, lecturer_id BIGINT UNSIGNED NOT NULL, added_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (course_id), INDEX idx_cl_lecturer (lecturer_id),
            CONSTRAINT fk_cl_course FOREIGN KEY (course_id) REFERENCES courses (id) ON DELETE CASCADE,
            CONSTRAINT fk_cl_lecturer FOREIGN KEY (lecturer_id) REFERENCES users (id) ON DELETE CASCADE) ENGINE=InnoDB');

        if ($col('courses', 'lecturer_id')) {
            $n = $pdo->exec('INSERT IGNORE INTO course_lecturers (course_id, lecturer_id) SELECT id, lecturer_id FROM courses WHERE lecturer_id IS NOT NULL');
            $say("Moved $n course/lecturer link(s) to course_lecturers.");
            $fk = $pdo->query("SELECT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'courses'
                               AND COLUMN_NAME = 'lecturer_id' AND REFERENCED_TABLE_NAME IS NOT NULL")->fetchColumn();
            if ($fk) {
                $pdo->exec("ALTER TABLE courses DROP FOREIGN KEY `$fk`");
            }
            $pdo->exec('ALTER TABLE courses DROP COLUMN lecturer_id');
            $say("Dropped courses.lecturer_id.");
        } else {
            $say("courses already upgraded.");
        }

        // Course code identifies a subject, not a lecturer-specific class. Multiple class rows may share it.
        $uniqueCode = $pdo->query("SELECT INDEX_NAME FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'courses' AND INDEX_NAME = 'uq_courses_code' LIMIT 1")->fetchColumn();
        if ($uniqueCode) {
            $pdo->exec('ALTER TABLE courses DROP INDEX uq_courses_code');
            $say("Removed unique constraint on courses.code.");
        }

        // Split old shared subject rows so every lecturer receives a separate class row.
        $pdo->beginTransaction();
        try {
            $courseRows = $pdo->query('SELECT id, code, name FROM courses ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
            $findLecturers = $pdo->prepare('SELECT lecturer_id FROM course_lecturers WHERE course_id = ? ORDER BY lecturer_id');
            $addCourse = $pdo->prepare('INSERT INTO courses (code, name) VALUES (?, ?)');
            $addLink = $pdo->prepare('INSERT INTO course_lecturers (course_id, lecturer_id) VALUES (?, ?)');
            foreach ($courseRows as $course) {
                $findLecturers->execute([(int) $course['id']]);
                $lecturers = array_map('intval', $findLecturers->fetchAll(PDO::FETCH_COLUMN));
                if (count($lecturers) <= 1) {
                    continue;
                }
                // Keep the existing course row with the first lecturer. Legacy enrolments remain on this row.
                foreach (array_slice($lecturers, 1) as $lecturerId) {
                    $addCourse->execute([$course['code'], $course['name']]);
                    $newCourseId = (int) $pdo->lastInsertId();
                    $addLink->execute([$newCourseId, $lecturerId]);
                    $say("Created separate {$course['code']} class for lecturer ID $lecturerId (new course ID $newCourseId).");
                }
                $pdo->prepare('DELETE FROM course_lecturers WHERE course_id = ? AND lecturer_id <> ?')
                    ->execute([(int) $course['id'], $lecturers[0]]);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }

        // Enforce one lecturer per class row. Existing composite primary key is retained on upgraded databases.
        $singleLink = $pdo->query("SELECT INDEX_NAME FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'course_lecturers' AND INDEX_NAME = 'uq_cl_single_lecturer' LIMIT 1")->fetchColumn();
        if (!$singleLink) {
            $pdo->exec('ALTER TABLE course_lecturers ADD UNIQUE KEY uq_cl_single_lecturer (course_id)');
            $say("Enforced one lecturer per course row.");
        }

        // Keep a non-unique lookup index on subject code.
        $codeIndex = $pdo->query("SELECT INDEX_NAME FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'courses' AND INDEX_NAME = 'idx_courses_code' LIMIT 1")->fetchColumn();
        if (!$codeIndex) {
            $pdo->exec('ALTER TABLE courses ADD INDEX idx_courses_code (code)');
        }

        if ($col('enrollments', 'lecturer_id')) {
            $fks = $pdo->query("SELECT DISTINCT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE()
                AND TABLE_NAME = 'enrollments' AND COLUMN_NAME = 'lecturer_id' AND REFERENCED_TABLE_NAME IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN);
            foreach ($fks as $fk) {
                $pdo->exec("ALTER TABLE enrollments DROP FOREIGN KEY `$fk`");
            }
            $idx = $pdo->query("SELECT DISTINCT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE()
                AND TABLE_NAME = 'enrollments' AND COLUMN_NAME = 'lecturer_id'")->fetchAll(PDO::FETCH_COLUMN);
            foreach ($idx as $i) {
                if ($i !== 'PRIMARY') {
                    $pdo->exec("ALTER TABLE enrollments DROP INDEX `$i`");
                }
            }
            $pdo->exec('ALTER TABLE enrollments DROP COLUMN lecturer_id');
            $say("Dropped enrollments.lecturer_id (the lecturer is the class's lecturer in course_lecturers).");
        }

        foreach (['midterm_score', 'assignments_avg', 'quizzes_avg', 'participation_score', 'projects_score'] as $c) {
            $pdo->exec("ALTER TABLE enrollments MODIFY $c DECIMAL(5,2) NULL");
        }
        $say("enrollments: mark columns now allow 'awaiting marks'.\nDone.");

    } finally {
        $pdo->query("SELECT RELEASE_LOCK('spp_upgrade')")->fetchColumn();
    }
}
