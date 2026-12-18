<?php
/** Read-only account overview for the authenticated student, lecturer advisor or admin. */
require __DIR__ . '/includes/bootstrap.php';
$user = require_login();

$role = (string) $user['role'];
$home = SPP_HOME[$role];
$idLabel = SPP_ID_LABEL[$role];
$roleLabel = ['student' => 'Student', 'lecturer' => 'Lecturer', 'advisor' => 'Academic Advisor', 'admin' => 'Admin'][$role];
$semester = (string) ($SPP_CONFIG['default_semester'] ?? date('Y') . '/1');
$created = strtotime((string) $user['created_at']);
$joined = $created !== false ? date('d M Y', $created) : 'Not recorded';
$parts = preg_split('/\s+/u', trim((string) $user['full_name']), -1, PREG_SPLIT_NO_EMPTY) ?: [];
$initials = $parts ? mb_strtoupper(mb_substr($parts[0], 0, 1)
    . (count($parts) > 1 ? mb_substr($parts[count($parts) - 1], 0, 1) : '')) : '?';

$academic = null;
$courses = [];
$studentCount = 0;
$adviseeCount = 0;
$enrolledAdvisees = 0;
$roleDataError = false;

try {
    $pdo = db();
    if ($role === 'student') {
        // Matric number comes only from the authenticated account, not the request.
        $st = $pdo->prepare(
            "SELECT sr.id, sr.department, sr.study_hours_per_week, sr.sleep_hours, sr.stress_level,
                    a.full_name AS advisor_name
             FROM student_records sr
             LEFT JOIN users a ON a.id = sr.advisor_id AND a.role = 'advisor'
             WHERE sr.matric_no = ? LIMIT 1"
        );
        $st->execute([$user['user_id']]);
        $academic = $st->fetch() ?: null;
        if ($academic) {
            $st = $pdo->prepare(
                "SELECT c.code, c.name, e.midterm_score IS NOT NULL AS has_marks,
                        GROUP_CONCAT(DISTINCT lu.full_name) AS lecturers
                 FROM enrollments e
                 JOIN courses c ON c.id = e.course_id
                 LEFT JOIN course_lecturers cl ON cl.course_id = c.id
                 LEFT JOIN users lu ON lu.id = cl.lecturer_id AND lu.role = 'lecturer'
                 WHERE e.student_record_id = ? AND e.semester = ?
                 GROUP BY e.id, c.code, c.name, e.midterm_score
                 ORDER BY c.code, c.name"
            );
            $st->execute([(int) $academic['id'], $semester]);
            $courses = $st->fetchAll();
        }
    } elseif ($role === 'lecturer') {
        $st = $pdo->prepare(
            'SELECT c.code, c.name, COUNT(DISTINCT e.student_record_id) AS student_count
             FROM course_lecturers cl
             JOIN courses c ON c.id = cl.course_id
             LEFT JOIN enrollments e ON e.course_id = c.id AND e.semester = ?
             WHERE cl.lecturer_id = ?
             GROUP BY c.id, c.code, c.name ORDER BY c.code, c.name'
        );
        $st->execute([$semester, (int) $user['id']]);
        $courses = $st->fetchAll();

        // A student taking two of the lecturer's subjects counts only once here.
        $st = $pdo->prepare(
            'SELECT COUNT(DISTINCT e.student_record_id)
             FROM enrollments e
             JOIN course_lecturers cl ON cl.course_id = e.course_id
             WHERE cl.lecturer_id = ? AND e.semester = ?'
        );
        $st->execute([(int) $user['id'], $semester]);
        $studentCount = (int) $st->fetchColumn();
    } elseif ($role === 'advisor') {
        $st = $pdo->prepare(
            'SELECT COUNT(DISTINCT sr.id) AS assigned_count,
                    COUNT(DISTINCT e.student_record_id) AS enrolled_count
             FROM student_records sr
             LEFT JOIN enrollments e ON e.student_record_id = sr.id AND e.semester = ?
             WHERE sr.advisor_id = ?'
        );
        $st->execute([$semester, (int) $user['id']]);
        $counts = $st->fetch();
        $adviseeCount = (int) ($counts['assigned_count'] ?? 0);
        $enrolledAdvisees = (int) ($counts['enrolled_count'] ?? 0);
    }
} catch (PDOException $ex) {
    // Keep account details and edit link available if academic data cannot load.
    error_log('[SPP] Profile role details failed: ' . $ex->getMessage());
    $roleDataError = true;
}

/** Return an explicit placeholder for missing data; zero is a valid value. */
function profile_value($value, string $missing = 'Not recorded'): string
{
    return $value !== null && trim((string) $value) !== '' ? (string) $value : $missing;
}

function profile_detail(string $label, $value, string $missing = 'Not recorded'): void
{
    echo '<div class="profile-detail"><dt>' . e($label) . '</dt><dd>'
        . e(profile_value($value, $missing)) . '</dd></div>';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <link rel="icon" type="image/svg+xml" href="assets/favicon.svg" />
  <title>My Profile · Student Performance Prediction 🎓</title>
  <link rel="preconnect" href="https://fonts.googleapis.com" />
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet" />
  <link rel="stylesheet" href="assets/styles.css?v=<?= (int) @filemtime(__DIR__ . '/assets/styles.css') ?>" />
  <link rel="stylesheet" href="assets/profile.css?v=<?= (int) @filemtime(__DIR__ . '/assets/profile.css') ?>" />
</head>
<body>
<div class="mobile-bar">
  <span class="mb-title">My Profile</span>
  <span class="mb-nav">
    <a class="mb-btn" href="<?= e($home) ?>" title="Back to dashboard" aria-label="Back to dashboard">🏠</a>
    <a class="mb-btn" href="profile.php" title="Edit profile" aria-label="Edit profile">✏️</a>
  </span>
  <form method="post" action="logout.php" style="display:contents"><?= csrf_field() ?><button type="submit" class="mb-btn mb-out" title="Logout" aria-label="Logout">🚪</button></form>
</div>

<div id="app-page" class="page">
  <nav class="sidebar" id="sidebar" aria-label="Account navigation">
    <div class="sidebar-logo"><span style="font-size:1.6rem">🎓</span><span class="logo-text">Student Performance Prediction</span></div>
    <div class="sidebar-user">
      <div class="user-name"><?= e($user['full_name']) ?></div>
      <div class="user-role"><?= e($idLabel) ?>: <?= e($user['user_id']) ?></div>
      <span class="user-badge"><?= e(SPP_ROLE_BADGE[$role]) ?></span>
    </div>
    <div class="nav-label">Navigation</div>
    <div id="nav-menu">
      <a class="nav-item" href="<?= e($home) ?>"><span class="nav-icon">🏠</span>Back to Dashboard</a>
    </div>
    <div class="nav-label" style="margin-top:1rem">Account</div>
    <a class="nav-item active" href="my_profile.php" aria-current="page"><span class="nav-icon">👤</span>My Profile</a>
    <a class="nav-item" href="profile.php"><span class="nav-icon">✏️</span>Edit Profile</a>
    <div class="sidebar-stats">
      <form method="post" action="logout.php"><?= csrf_field() ?>
        <button type="submit" class="btn btn-danger btn-w100 btn-sm">🚪 Logout</button>
      </form>
    </div>
  </nav>

  <main class="main-content profile-main">
    <div class="view active">
      <header class="page-header">
        <h1>👤 My Profile</h1>
        <p>View your account and <?= $role === 'student' ? 'academic' : ($role === 'lecturer' ? 'teaching' : ($role === 'advisor' ? 'advising' : 'administrative')) ?> details.</p>
      </header>
      <section class="card profile-hero" aria-label="Account summary">
        <div class="profile-avatar" aria-hidden="true"><?= e($initials) ?></div>
        <div class="profile-identity">
          <span class="badge"><?= e(SPP_ROLE_BADGE[$role]) ?></span>
          <h2><?= e($user['full_name']) ?></h2>
          <p><?= e($idLabel) ?>: <strong><?= e($user['user_id']) ?></strong></p>
          <p>Member since <?= e($joined) ?></p>
        </div>
        <a class="btn btn-primary profile-edit-btn" href="profile.php">✏️ Edit Profile</a>
      </section>

      <div class="profile-grid">
        <section class="card">
          <h2 class="card-title">📇 Personal Information</h2>
          <dl class="profile-details">
            <?php profile_detail('Full Name', $user['full_name']); ?>
            <?php profile_detail($idLabel, $user['user_id']); ?>
            <?php profile_detail('Role', $roleLabel); ?>
            <?php profile_detail('Email Address', $user['email']); ?>
            <?php profile_detail('Phone Number', $user['phone']); ?>
            <?php profile_detail('Account Created', $joined); ?>
          </dl>
        </section>
        <section class="card">
          <h2 class="card-title">
            <?php if ($role === 'student'): ?>🎓 Academic Information
            <?php elseif ($role === 'lecturer'): ?>👨‍🏫 Teaching Information
            <?php elseif ($role === 'advisor'): ?>🧑‍💼 Advising Information
            <?php else: ?>🛡️ Administration<?php endif; ?>
          </h2>
          <?php if ($roleDataError): ?>
            <p role="alert" class="alert alert-warning">Your role details could not be loaded. Please try again later.</p>
          <?php elseif ($role === 'student'): ?>
            <dl class="profile-details">
              <?php profile_detail('Department / Programme', $academic['department'] ?? null); ?>
              <?php profile_detail('Academic Advisor', $academic['advisor_name'] ?? null, 'Not assigned'); ?>
              <?php profile_detail('Current Semester', $semester); ?>
              <?php profile_detail('Enrolled Subjects', count($courses)); ?>
              <?php if ($academic && $academic['study_hours_per_week'] !== null): ?>
                <?php profile_detail('Study Hours per Week', $academic['study_hours_per_week']); ?>
              <?php endif; ?>
              <?php if ($academic && $academic['sleep_hours'] !== null): ?>
                <?php profile_detail('Recorded Sleep Hours', $academic['sleep_hours']); ?>
              <?php endif; ?>
              <?php if ($academic && $academic['stress_level'] !== null): ?>
                <?php profile_detail('Recorded Stress Level', $academic['stress_level']); ?>
              <?php endif; ?>
            </dl>
            <?php if (!$academic): ?><p class="profile-muted">Your academic record has not been created yet.</p><?php endif; ?>
          <?php elseif ($role === 'lecturer'): ?>
            <dl class="profile-details">
              <?php profile_detail('Current Semester', $semester); ?>
              <?php profile_detail('Assigned Courses', count($courses)); ?>
              <?php profile_detail('Unique Students This Semester', $studentCount); ?>
            </dl>
            <a class="btn btn-ghost btn-sm profile-dashboard-link" href="<?= e($home) ?>">Open Lecturer Dashboard</a>
          <?php elseif ($role === 'advisor'): ?>
            <dl class="profile-details">
              <?php profile_detail('Current Semester', $semester); ?>
              <?php profile_detail('Assigned Advisees', $adviseeCount); ?>
              <?php profile_detail('Advisees Enrolled This Semester', $enrolledAdvisees); ?>
            </dl>
            <a class="btn btn-ghost btn-sm profile-dashboard-link" href="<?= e($home) ?>">Open Advisor Dashboard</a>
          <?php else: ?>
            <dl class="profile-details">
              <?php profile_detail('Responsibilities', 'Staff invitations and shared subject catalogue'); ?>
            </dl>
            <a class="btn btn-ghost btn-sm profile-dashboard-link" href="<?= e($home) ?>">Open Admin Dashboard</a>
          <?php endif; ?>
        </section>
      </div>

      <?php if (!$roleDataError && ($role === 'student' || $role === 'lecturer')): ?>
        <section class="card">
          <div class="profile-section-heading">
            <h2 class="card-title"><?= $role === 'student' ? '📚 My Enrolled Subjects' : '📚 My Teaching Courses' ?></h2>
            <span class="badge"><?= e($semester) ?></span>
          </div>
          <?php if (!$courses): ?>
            <p class="profile-muted"><?= $role === 'student' ? 'You have no enrolled subjects this semester.' : 'You have not added any teaching courses yet.' ?></p>
            <a class="btn btn-ghost btn-sm profile-dashboard-link" href="<?= e($home) ?>">Back to Dashboard</a>
          <?php else: ?>
            <div class="profile-course-list">
              <?php foreach ($courses as $course): ?>
                <div class="profile-course">
                  <div class="profile-course-name">
                    <span class="profile-course-code"><?= e($course['code']) ?></span>
                    <strong><?= e($course['name']) ?></strong>
                  </div>
                  <?php if ($role === 'student'): ?>
                    <div class="profile-course-meta">
                      <span class="profile-muted">Lecturer</span>
                      <span><?= e(profile_value($course['lecturers'], 'Not assigned')) ?></span>
                    </div>
                    <span class="profile-status <?= (int) $course['has_marks'] ? 'status-ready' : 'status-pending' ?>">
                      <?= (int) $course['has_marks'] ? 'Marks recorded' : 'Awaiting marks' ?>
                    </span>
                  <?php else: ?>
                    <div class="profile-course-meta">
                      <span class="profile-muted">Students this semester</span>
                      <strong><?= (int) $course['student_count'] ?></strong>
                    </div>
                  <?php endif; ?>
                </div>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>
        </section>
      <?php endif; ?>

      <section class="card profile-security">
        <div>
          <h2 class="card-title">🔒 Account Security</h2>
          <p class="profile-muted">Update your password in account settings.</p>
        </div>
        <div style="display:flex;gap:.5rem;flex-wrap:wrap"><a href="profile.php#change-password" class="btn btn-ghost">Change Password</a><a href="profile.php#recovery-code" class="btn btn-ghost">Recovery Code</a></div>
      </section>
    </div>
  </main>
</div>
</body>
</html>
