<?php
/** Academic Centre — server-rendered; all actions use the existing session and CSRF guard. */
require __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/academic_tools.php';
$user = require_login();
$admin = $user['role'] === 'admin';
$views = ['notifications' => '🔔 Notifications'] + ($admin
    ? ['semesters' => '📅 Semester Management', 'announcements' => '📢 Announcements']
    : ['history' => '📈 Performance History', 'reports' => '📄 Academic Reports']);
$view = is_string($_GET['view'] ?? null) && isset($views[$_GET['view']]) ? $_GET['view'] : 'notifications';
$heading = $views[$view];
$home = SPP_HOME[$user['role']];
$pdo = db();
$active = academic_active();
$flash = $_SESSION['academic_flash'] ?? null;
unset($_SESSION['academic_flash']);
$error = '';
$noticeList = $semesters = $history = $report = $announcements = [];
$reportSemester = $active;
$risk = $q = '';
$reportTooLarge = false;
$requestedPage = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]) ?: 1;
$reportInfo = academic_page_info(0);
$printReport = false;
$publishedAudience = ['all' => 'All users', 'student' => 'Students', 'lecturer' => 'Lecturers', 'advisor' => 'Academic Advisors', 'admin' => 'Administrators'];

try {
    academic_schema($pdo);
    if (is_post()) {
        if (!csrf_valid()) throw new InvalidArgumentException('Your session expired. Refresh the page and try again.');
        $action = post('action');
        $resultView = 'notifications';
        $message = '';
        if ($action === 'mark_read') {
            $key = post('key');
            if (!preg_match('/^[a-f0-9]{64}$/D', $key)) throw new InvalidArgumentException('Invalid notification.');
            academic_mark_read($pdo, $user, $key);
            $message = 'Notification marked as read.';
        } elseif ($action === 'mark_all') {
            academic_mark_read($pdo, $user, null);
            $message = 'All recent notifications marked as read.';
        } elseif ($admin && $action === 'create_semester') {
            $resultView = 'semesters';
            academic_create_semester($pdo, $user, post('code'));
            $message = 'Semester created. Select Set active when you are ready to open it.';
        } elseif ($admin && $action === 'activate_semester') {
            $resultView = 'semesters';
            academic_activate_semester($pdo, $user, post('code'));
            $message = 'Active semester changed. Existing academic records have not been moved or deleted.';
        } elseif ($admin && $action === 'publish') {
            $resultView = 'announcements';
            academic_publish($pdo, $user, post('title'), post('message'), post('audience'));
            $message = 'Announcement published to the selected audience.';
        } elseif ($admin && $action === 'archive') {
            $resultView = 'announcements';
            $id = filter_var(post('id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!$id) throw new InvalidArgumentException('Invalid announcement.');
            academic_archive($pdo, $user, (int) $id);
            $message = 'Announcement archived and removed from user notifications.';
        } else {
            http_response_code(403);
            throw new InvalidArgumentException('You are not authorized to perform this action.');
        }
        $_SESSION['academic_flash'] = ['type' => 'success', 'message' => $message];
        redirect('academic.php?view=' . $resultView);
    }
    if ($view === 'notifications') $noticeList = academic_notices($pdo, $user);
    if ($view === 'semesters' || $view === 'reports') $semesters = academic_semesters($pdo, $user);
    if ($view === 'history') $history = academic_history($pdo, $user);
    if ($view === 'announcements') {
        $announcements = $pdo->query('SELECT a.id, a.title, a.message, a.audience, a.created_at, a.archived_at, u.user_id AS author
            FROM spp_academic_announcements a LEFT JOIN users u ON u.id = a.created_by ORDER BY a.id DESC LIMIT 100')->fetchAll();
    }
    if ($view === 'reports') {
        $requested = is_string($_GET['semester'] ?? null) ? $_GET['semester'] : $active;
        if (in_array($requested, $semesters, true)) $reportSemester = $requested;
        $risk = is_string($_GET['risk'] ?? null) && in_array($_GET['risk'], ['High Risk','Medium Risk','Low Risk','No prediction'], true) ? $_GET['risk'] : '';
        $q = is_string($_GET['q'] ?? null) ? mb_substr(trim($_GET['q']), 0, 100, 'UTF-8') : '';
        $reportInfo = academic_report($pdo, $user, $reportSemester, $risk, $q, $requestedPage, ($_GET['print'] ?? '') === '1');
        $report = $reportInfo['rows'];
        $reportTooLarge = $reportInfo['total'] > 500;
        $printReport = $reportInfo['print'];
    }
} catch (InvalidArgumentException $ex) {
    if (is_post()) {
        $_SESSION['academic_flash'] = ['type' => 'error', 'message' => $ex->getMessage()];
        redirect('academic.php?view=' . $view);
    }
    $error = $ex->getMessage();
} catch (Throwable $ex) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('[SPP] Academic Centre: ' . $ex->getMessage());
    $error = 'The Academic Centre is temporarily unavailable. Please try again or contact the system administrator.';
}
$unread = count(array_filter($noticeList, fn($n) => !$n['read']));
// Other Academic Centre lists use the same 20-record display limit.
$listRows = match($view) {
    'notifications' => $noticeList, 'semesters' => $semesters, 'history' => $history,
    'announcements' => $announcements, default => [],
};
$listInfo = academic_page_info(count($listRows), $requestedPage);
$listPage = array_slice($listRows, $listInfo['offset'], ACADEMIC_PAGE_SIZE);

/** Server links also work with JavaScript disabled. */
function ac_url(array $params): string
{
    return 'academic.php?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
}
function ac_page_controls(array $info, array $params, string $noun = 'records'): string
{
    if (!$info['total']) return '';
    $html = '<div class="record-pager ac-no-print"><span>Showing ' . $info['start'] . '–' . $info['end'] . ' of ' . $info['total'] . ' ' . e($noun) . '</span>';
    if ($info['pages'] > 1) {
        $html .= '<nav class="record-pager-buttons" aria-label="Pagination">';
        foreach ([['← Previous', $info['page'] - 1], ['Next →', $info['page'] + 1]] as [$label, $page]) {
            if ($page < 1 || $page > $info['pages']) {
                $html .= '<button class="btn btn-ghost btn-sm" type="button" disabled>' . e($label) . '</button>';
            } else {
                $html .= '<a class="btn btn-ghost btn-sm" data-page-link href="' . e(ac_url(array_merge($params, ['page' => $page]))) . '">' . e($label) . '</a>';
            }
        }
        $html .= '</nav>';
    }
    return $html . '</div>';
}
$reportParams = ['view' => 'reports', 'semester' => $reportSemester, 'risk' => $risk, 'q' => $q];

$formatMark = fn($mark) => $mark === null ? '—' : number_format((float) $mark, 1);
$roleName = match($user['role']) {
    'student' => 'Student', 'lecturer' => 'Lecturer', 'advisor' => 'Academic Advisor', default => 'Admin',
};
$reportTitle = match($user['role']) {
    'student' => 'Student Performance Report', 'lecturer' => 'Class Performance Report',
    'advisor' => 'Advisee Performance Report', default => 'Academic Report',
};
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= e($heading) ?> · Student Performance Prediction</title>
<link rel="icon" href="assets/favicon.svg">
<link rel="stylesheet" href="assets/styles.css?v=<?= (int) @filemtime(__DIR__ . '/assets/styles.css') ?>">
<style>
.ac-tools {display:flex; align-items:center; justify-content:space-between; gap:.7rem; flex-wrap:wrap}
.ac-tools form, .ac-inline {margin:0}
.ac-mobile {display:none}
.ac-notice {border:1px solid var(--border); border-radius:var(--radius-sm); padding:1.1rem; margin-top:.75rem; overflow-wrap:anywhere}
.ac-notice.unread {border-left:4px solid var(--primary); background:var(--bg3)}
.ac-note-body {white-space:pre-wrap; line-height:1.55; margin:.5rem 0; overflow-wrap:anywhere}
.ac-subtle {font-size:.82rem; color:var(--text3)}
.ac-status {font-size:.8rem; font-weight:700; border-radius:99px; padding:.25rem .65rem; white-space:nowrap}
.ac-danger {background:rgba(229,57,53,.12);color:var(--red)}
.ac-good {background:rgba(0,175,130,.12);color:var(--green)}
.ac-missing {background:var(--bg3);color:var(--text3)}
.ac-warning {background:rgba(255,170,0,.14);color:var(--yellow)}
.ac-bar {height:9px;min-width:75px;background:var(--bg3);border-radius:99px;overflow:hidden;margin-top:.4rem}
.ac-bar span {display:block;height:100%;background:linear-gradient(90deg,var(--primary),var(--primary2));border-radius:99px}
.ac-form {display:grid;gap:.6rem}
.ac-form textarea {width:100%;min-height:110px;resize:vertical;font:inherit;padding:.75rem;border-radius:var(--radius-sm);border:1px solid var(--border);background:var(--bg3);color:var(--text)}
.ac-report-title {font-size:1.25rem;font-weight:750;margin-bottom:.5rem}
.ac-report-meta {display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:.75rem;margin:1rem 0}
.ac-report-meta>div {background:var(--bg3);border-radius:var(--radius-sm);padding:.8rem}
.ac-report-meta strong {display:block;font-size:1.2rem}
.ac-page a.btn {text-decoration:none;display:inline-flex;align-items:center}
.ac-page #report-filter-form .search-box {width:100%;max-width:none;min-width:0}
#report-search-status:empty {display:none}
@media(max-width:900px) {
 .ac-mobile {display:flex;gap:.5rem;flex-wrap:wrap;background:var(--bg2);padding:.75rem 1rem;border-bottom:1px solid var(--border)}
 .ac-mobile a {text-decoration:none}
 .ac-tools {align-items:flex-start}
}
@media print {
 @page {size:A4 landscape;margin:12mm}
 body, #app-page, .main-content {display:block!important;background:white!important;color:black!important;min-height:0!important;margin:0!important;padding:0!important}
 body::before,body::after,.sidebar,.ac-mobile,.ac-no-print {display:none!important}
 .card {box-shadow:none!important; border:none!important;background:white!important;padding:0!important;margin:0!important}
 .table-wrap {overflow:visible!important}
 table {font-size:10pt;width:100%;border-collapse:collapse}
 th,td {color:black!important;background:white!important;border:1px solid #ccc!important;padding:5px!important}
 thead {display:table-header-group}
 tr {break-inside:avoid}
 .ac-subtle,.ac-status {color:black!important}
 .ac-report-meta>div {border:1px solid #ddd;background:white!important}
}
</style>
</head>
<body class="ac-page">
<nav class="ac-mobile ac-no-print" aria-label="Academic Centre mobile navigation">
  <a class="btn btn-ghost btn-sm" href="<?= e($home) ?>">← Dashboard</a>
  <?php foreach ($views as $id => $label): ?>
    <a class="btn <?= $view === $id ? 'btn-primary' : 'btn-ghost' ?> btn-sm" href="academic.php?view=<?= e($id) ?>"><?= e($label) ?></a>
  <?php endforeach; ?>
</nav>
<div id="app-page">
<nav class="sidebar ac-no-print" aria-label="Academic Centre navigation">
  <div class="sidebar-logo"><span style="font-size:1.7rem">🎓</span><span class="logo-text">Student Performance Prediction</span></div>
  <div class="sidebar-user"><div class="user-name"><?= e($user['full_name']) ?></div><div class="user-role"><?= e($user['user_id']) ?></div><span class="user-badge"><?= e($roleName) ?></span></div>
  <div class="nav-label">Academic Centre</div>
  <a href="<?= e($home) ?>" class="nav-item">← Back to Dashboard</a>
  <?php foreach ($views as $id => $label): ?>
    <a href="academic.php?view=<?= e($id) ?>" class="nav-item<?= $view === $id ? ' active' : '' ?>" <?= $view === $id ? 'aria-current="page"' : '' ?>><?= e($label) ?><?= $id === 'notifications' && $unread ? ' (' . $unread . ')' : '' ?></a>
  <?php endforeach; ?>
  <div class="sidebar-stats">
    <div class="stat-pill"><span>Active semester</span><strong><?= e($active) ?></strong></div>
    <form action="logout.php" method="post"><?= csrf_field() ?><button class="btn btn-danger btn-w100 btn-sm" type="submit" style="margin-top:.7rem">🚪 Logout</button></form>
  </div>
</nav>
<main class="main-content">
  <header class="page-header ac-no-print">
    <h1><?= e($heading) ?></h1>
    <p>Academic Centre · Current semester <strong><?= e($active) ?></strong></p>
  </header>
  <?php if ($flash): ?><div class="alert alert-<?= e($flash['type'] ?? 'error') ?> ac-no-print" role="status"><?= e($flash['message'] ?? '') ?></div><?php endif; ?>
  <?php if ($error !== ''): ?>
    <div class="alert alert-error" role="alert"><?= e($error) ?></div>
  <?php elseif ($view === 'notifications'): ?>
    <section class="card">
      <div class="ac-tools">
        <div><div class="card-title" style="margin:0">Latest Notifications <span class="ac-status <?= $unread ? 'ac-danger' : 'ac-good' ?>"><?= $unread ?> unread</span></div>
        <p class="ac-subtle">Up to 100 current-semester assessment and risk notices, plus active announcements.</p></div>
        <?php if ($unread): ?>
        <form method="post" action="academic.php?view=notifications"><?= csrf_field() ?><input type="hidden" name="action" value="mark_all"><button type="submit" class="btn btn-ghost btn-sm">Mark all as read</button></form>
        <?php endif; ?>
      </div>
      <?php if (!$noticeList): ?><p style="margin-top:1rem" class="ac-subtle">No notifications yet. Announcements and your academic updates will appear here.</p><?php endif; ?>
      <?php foreach ($listPage as $n): ?>
        <article class="ac-notice<?= !$n['read'] ? ' unread' : '' ?>">
          <div class="ac-tools"><strong><?= e($n['title']) ?></strong><span class="ac-status <?= $n['type'] === 'High Risk' ? 'ac-danger' : 'ac-missing' ?>"><?= e($n['type']) ?></span></div>
          <p class="ac-note-body"><?= e($n['body']) ?></p>
          <div class="ac-tools">
            <span class="ac-subtle"><?= e($n['date']) ?> · <?= $n['read'] ? 'Read' : 'New' ?></span>
            <?php if (!$n['read']): ?><form method="post" action="academic.php?view=notifications"><?= csrf_field() ?><input type="hidden" name="action" value="mark_read"><input type="hidden" name="key" value="<?= e($n['key']) ?>"><button class="btn btn-ghost btn-sm">Mark as read</button></form><?php endif; ?>
          </div>
        </article>
      <?php endforeach; ?>
      <?= ac_page_controls($listInfo, ['view'=>'notifications'], 'notifications') ?>
    </section>
    <p class="ac-subtle">Notices are generated from the latest saved records when you open this page. They are not email or push notifications. A new prediction or revised marks may create a new notice.</p>
  <?php elseif ($view === 'semesters'): ?>
    <section class="card">
      <div class="metric-grid" style="grid-template-columns:repeat(auto-fit,minmax(150px,1fr))">
        <div class="metric-card"><div class="m-label">Active semester</div><div class="m-value"><?= e($active) ?></div></div>
        <div class="metric-card"><div class="m-label">Academic periods</div><div class="m-value"><?= count($semesters) ?></div></div>
      </div>
      <p class="ac-subtle">The active semester applies to new enrollments and the system's default academic period. Previous marks and enrollments stay in their original semester.</p>
    </section>
    <section class="card">
      <div class="card-title">Create Semester</div>
      <form method="post" action="academic.php?view=semesters"><?= csrf_field() ?><input type="hidden" name="action" value="create_semester">
        <label for="code">Academic period (YYYY/1, YYYY/2 or YYYY/3)</label>
        <div class="ac-tools" style="justify-content:flex-start">
          <input name="code" id="code" required maxlength="6" pattern="20[0-9]{2}/[1-3]" placeholder="e.g. 2026/2" style="max-width:240px;margin:0">
          <button class="btn btn-primary" type="submit">Create Semester</button>
        </div>
      </form>
    </section>
    <section class="card">
      <div class="card-title">Academic Periods</div>
      <div class="table-wrap"><table><thead><tr><th>Semester</th><th>Status</th><th>Action</th></tr></thead><tbody>
        <?php foreach ($listPage as $code): ?><tr><td><strong><?= e($code) ?></strong></td>
          <td><span class="ac-status <?= $code === $active ? 'ac-good' : 'ac-missing' ?>"><?= $code === $active ? 'Active' : 'Inactive' ?></span></td>
          <td><?php if ($code !== $active && academic_valid_semester($code)): ?>
            <form method="post" action="academic.php?view=semesters" onsubmit="return confirm('Change the active semester for new subject enrollment? Existing records will stay in their original semester.');"><?= csrf_field() ?><input type="hidden" name="action" value="activate_semester"><input type="hidden" name="code" value="<?= e($code) ?>"><button class="btn btn-ghost btn-sm" type="submit">Set active</button></form>
          <?php elseif ($code !== $active): ?>Legacy (read-only)<?php else: ?>Current period<?php endif; ?></td>
        </tr><?php endforeach; ?>
      </tbody></table></div>
      <?= ac_page_controls($listInfo, ['view'=>'semesters'], 'semesters') ?>
    </section>
  <?php elseif ($view === 'history'): ?>
    <section class="card">
      <div class="card-title">Semester Performance History</div>
      <p class="ac-subtle" style="margin-bottom:1rem"><?= $user['role']==='student' ? 'Your subjects across all semesters.' : ($user['role']==='lecturer' ? 'Enrollments in classes you currently teach.' : 'Enrollments of your currently assigned advisees.') ?> Each average uses the latest saved predictions in that semester, not the actual final grades or CGPA.</p>
      <?php if (!$history): ?><p class="ac-subtle">No enrolled subjects are available yet.</p><?php else: ?>
      <div class="table-wrap"><table><thead><tr><th>Semester</th><th>Enrollments</th><th>With prediction</th><th>Average Mark Prediction</th><th>High</th><th>Medium</th><th>Low</th><th>Report</th></tr></thead><tbody>
      <?php foreach ($listPage as $row): $pct = $row['average_mark'] !== null ? max(0, min(100, (float) $row['average_mark'])) : null; ?>
        <tr><td><strong><?= e($row['semester']) ?></strong><?= $row['semester'] === $active ? ' · Active' : '' ?></td>
          <td><?= (int) $row['enrollments'] ?></td><td><?= (int) $row['scored'] ?></td>
          <td><?= e($formatMark($row['average_mark'])) ?><?= $pct !== null ? ' / 100' : '' ?><?php if ($pct !== null): ?><div class="ac-bar"><span style="width:<?= e((string) $pct) ?>%"></span></div><?php endif; ?></td>
          <td><span class="ac-status ac-danger"><?= (int) $row['high'] ?></span></td><td><span class="ac-status ac-warning"><?= (int) $row['medium'] ?></span></td><td><span class="ac-status ac-good"><?= (int) $row['low'] ?></span></td>
          <td><a class="btn btn-ghost btn-sm" href="academic.php?view=reports&amp;semester=<?= e(rawurlencode($row['semester'])) ?>">View report</a></td>
        </tr>
      <?php endforeach; ?></tbody></table></div>
      <?= ac_page_controls($listInfo, ['view'=>'history'], 'semesters') ?>
      <?php endif; ?>
    </section>
    <section class="card"><div class="card-title">Understanding the history</div><p class="ac-subtle">Different semesters can contain different subjects, students and model versions. Compare the saved estimates for academic planning, not as evidence of confirmed grade improvement. Rows without stored predictions are excluded from the average.</p></section>
  <?php elseif ($view === 'reports'): ?>
    <?php if (!$printReport): ?>
    <section class="card ac-no-print">
      <div class="card-title">Report Filters</div>
      <form action="academic.php" method="get" id="report-filter-form"><input type="hidden" name="view" value="reports">
        <div class="form-row">
          <div><label for="report-semester">Semester</label><select name="semester" id="report-semester"><?php foreach ($semesters as $code): ?><option value="<?= e($code) ?>"<?= $code === $reportSemester ? ' selected' : '' ?>><?= e($code) ?></option><?php endforeach; ?></select></div>
          <div><label for="report-risk">Prediction risk</label><select name="risk" id="report-risk"><option value="">All results</option><?php foreach (['High Risk','Medium Risk','Low Risk','No prediction'] as $r): ?><option<?= $r === $risk ? ' selected' : '' ?>><?= e($r) ?></option><?php endforeach; ?></select></div>
          <div><label for="report-search">Search</label><div class="search-box"><span class="search-icon" aria-hidden="true">🔍</span><input type="search" id="report-search" name="q" value="<?= e($q) ?>" maxlength="100" autocomplete="off" placeholder="<?= $user['role'] === 'student' ? 'Subject code or name' : 'Student or subject' ?>"></div></div>
        </div>
        <noscript><button class="btn btn-primary" type="submit">Generate report</button></noscript>
      </form>
      <p id="report-search-status" class="ac-subtle" role="status" aria-live="polite"></p>
    </section>
    <?php endif; ?>
    <div id="academic-report-results">
    <?php if ($reportTooLarge): ?><div class="alert alert-warning ac-no-print">More than 500 records match. Browse all matching pages below, or narrow the report before printing.</div><?php endif; ?>
    <?php if ($reportInfo['total'] && !$reportTooLarge): ?>
      <div class="ac-tools ac-no-print" style="margin-bottom:.75rem">
        <?php if ($printReport): ?><div class="ac-tools"><a class="btn btn-ghost" href="<?= e(ac_url($reportParams)) ?>">← Back to report</a><button class="btn btn-ghost" type="button" onclick="window.print()">📄 Print / Save as PDF</button></div>
        <?php else: ?><a class="btn btn-ghost" data-print-report target="_blank" rel="noopener" href="<?= e(ac_url(array_merge($reportParams, ['print'=>'1']))) ?>">📄 Print / Save as PDF</a><?php endif; ?>
        <span class="ac-subtle">Print includes all matching records.</span>
      </div>
    <?php endif; ?>
    <section class="card" id="academic-report">
      <div class="ac-report-title">Student Performance Prediction System</div>
      <h2 style="font-size:1.1rem"><?= e($reportTitle) ?></h2>
      <p class="ac-subtle">Prepared for <?= e($user['full_name']) ?> · <?= e($user['user_id']) ?> · <?= e($roleName) ?></p>
      <div class="ac-report-meta">
        <div><span class="ac-subtle">Semester</span><strong><?= e($reportSemester) ?></strong></div>
        <div><span class="ac-subtle">Enrollment rows</span><strong><?= $reportInfo['total'] ?></strong></div>
        <div><span class="ac-subtle">Risk filter</span><strong><?= e($risk ?: 'All') ?></strong></div>
        <div><span class="ac-subtle">Search</span><strong style="overflow-wrap:anywhere"><?= e($q ?: 'All') ?></strong></div>
      </div>
      <?php if (!$report): ?><p class="ac-subtle">No records match this report.</p><?php else: ?>
      <div class="table-wrap"><table><thead><tr><?php if ($user['role'] !== 'student'): ?><th>Matric no.</th><th>Student</th><?php endif; ?><th>Subject</th><th>Predicted mark</th><th>Predicted grade</th><th>Risk</th><th>Actual final exam mark</th></tr></thead><tbody>
        <?php foreach ($report as $r): ?>
        <tr><?php if ($user['role'] !== 'student'): ?><td><?= e($r['matric_no']) ?></td><td><?= e($r['full_name']) ?></td><?php endif; ?>
          <td><strong><?= e($r['code']) ?></strong><br><span class="ac-subtle"><?= e($r['course_name']) ?></span></td>
          <td><?= e($formatMark($r['predicted_total'])) ?></td><td><?= e($r['predicted_grade'] ?? '—') ?></td>
          <td><span class="ac-status <?= match($r['risk_level']){'High Risk'=>'ac-danger','Medium Risk'=>'ac-warning','Low Risk'=>'ac-good',default=>'ac-missing'} ?>"><?= e($r['risk_level'] ?? 'No prediction') ?></span></td>
          <td><?= e($formatMark($r['final_score'])) ?></td>
        </tr><?php endforeach; ?>
      </tbody></table></div>
      <?php endif; ?>
      <?php if (!$printReport): ?><?= ac_page_controls($reportInfo, $reportParams) ?><?php endif; ?>
      <p class="ac-subtle" style="margin-top:1rem">Predicted marks, grades and risk levels are estimates, not official final results. The actual final exam mark is the recorded exam component, not the overall course grade. Unavailable values are shown as —. Generated from records visible to this account.</p>
      <?php if (!$printReport && !$reportTooLarge && $reportInfo['pages'] > 1): ?><p class="ac-subtle ac-no-print">Use the print option above for the complete filtered report when it has no more than 500 records.</p><?php endif; ?>
    </section>
    </div>
  <?php elseif ($view === 'announcements'): ?>
    <section class="card">
      <div class="card-title">Publish Announcement</div>
      <form class="ac-form" action="academic.php?view=announcements" method="post"><?= csrf_field() ?><input type="hidden" name="action" value="publish">
        <div><label for="announcement-title">Title</label><input id="announcement-title" name="title" required maxlength="120" placeholder="e.g. Subject enrollment is open"></div>
        <div><label for="announcement-audience">Send to</label><select id="announcement-audience" name="audience"><?php foreach ($publishedAudience as $key => $label): ?><option value="<?= e($key) ?>"><?= e($label) ?></option><?php endforeach; ?></select></div>
        <div><label for="announcement-message">Message</label><textarea name="message" id="announcement-message" required maxlength="2000" placeholder="Enter the announcement"></textarea></div>
        <p class="ac-subtle">Recipients will see this message in their Notification Centre. Do not include confidential student information.</p>
        <button class="btn btn-primary" type="submit">Publish announcement</button>
      </form>
    </section>
    <section class="card"><div class="card-title">Announcement History</div>
      <?php if (!$announcements): ?><p class="ac-subtle">No announcements published yet.</p><?php endif; ?>
      <?php foreach ($listPage as $a): ?><article class="ac-notice">
        <div class="ac-tools"><strong><?= e($a['title']) ?></strong><span class="ac-status <?= $a['archived_at'] ? 'ac-missing' : 'ac-good' ?>"><?= $a['archived_at'] ? 'Archived' : 'Published' ?></span></div>
        <p class="ac-note-body"><?= e($a['message']) ?></p>
        <div class="ac-tools"><span class="ac-subtle">To: <?= e($publishedAudience[$a['audience']] ?? $a['audience']) ?> · By: <?= e($a['author'] ?? 'Former admin') ?> · <?= e($a['created_at']) ?></span>
          <?php if (!$a['archived_at']): ?><form action="academic.php?view=announcements" method="post" onsubmit="return confirm('Archive and remove this announcement from users’ notification lists?');"><?= csrf_field() ?><input type="hidden" name="action" value="archive"><input type="hidden" name="id" value="<?= e($a['id']) ?>"><button class="btn btn-ghost btn-sm">Archive</button></form><?php endif; ?>
        </div>
      </article><?php endforeach; ?>
      <?= ac_page_controls($listInfo, ['view'=>'announcements'], 'announcements') ?>
    </section>
  <?php endif; ?>
</main>
</div>
<?= function_exists('dashboard_notification_assets') ? dashboard_notification_assets() : '' ?>
<?php if ($view === 'reports' && !$error && !$printReport): ?>
<script>
(() => {
  const form = document.getElementById('report-filter-form');
  const search = document.getElementById('report-search');
  const status = document.getElementById('report-search-status');
  if (!form || !search || !status) return;
  let timer = null, controller = null, sequence = 0, busy = false;
  function filterUrl() {
    const url = new URL(form.action, location.href);
    url.search = new URLSearchParams(new FormData(form)).toString();
    return url;
  }
  async function load(url, request) {
    controller = new AbortController();
    try {
      const response = await fetch(url, { credentials: 'same-origin', cache: 'no-store', signal: controller.signal });
      if (request !== sequence) return;
      if (!response.ok) throw new Error('Could not load report.');
      const doc = new DOMParser().parseFromString(await response.text(), 'text/html');
      if (request !== sequence) return;
      const next = doc.getElementById('academic-report-results');
      const current = document.getElementById('academic-report-results');
      if (!next || !current) throw new Error('Could not load report. Your session may have expired.');
      current.replaceWith(next);
      history.replaceState(null, '', url);
      status.textContent = '';
    } catch (error) {
      if (error.name === 'AbortError' || request !== sequence) return;
      status.textContent = 'Could not update the report. Previous results are still shown. Try again or refresh the page.';
    } finally {
      if (request === sequence) {
        busy = false;
        document.getElementById('academic-report-results')?.removeAttribute('aria-busy');
      }
    }
  }
  function schedule(url, wait = 250) {
    const request = ++sequence;
    clearTimeout(timer);
    controller?.abort();
    busy = true;
    status.textContent = 'Updating report…';
    document.getElementById('academic-report-results')?.setAttribute('aria-busy', 'true');
    timer = setTimeout(() => load(url, request), wait);
  }
  search.addEventListener('input', () => schedule(filterUrl()));
  form.querySelectorAll('select').forEach(select => select.addEventListener('change', () => schedule(filterUrl(), 0)));
  form.addEventListener('submit', event => { event.preventDefault(); schedule(filterUrl(), 0); });
  document.addEventListener('click', event => {
    const link = event.target.closest('#academic-report-results a[data-page-link], #academic-report-results a[data-print-report]');
    if (!link) return;
    if (busy) { event.preventDefault(); return; }
    if (link.hasAttribute('data-page-link') && !event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey && event.button === 0) {
      event.preventDefault();
      schedule(new URL(link.href), 0);
    }
  });
})();
</script>
<?php elseif ($printReport): ?>
<script>window.addEventListener('load', () => window.print());</script>
<?php endif; ?>
</body>
</html>
