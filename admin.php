<?php
declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
no_cache_headers();
$user = current_user();
if ($user && $user['role'] !== 'admin') { http_response_code(403); exit('Sign out before using administrator login.'); }
$error = '';
$notice = $_SESSION['admin_notice'] ?? '';
unset($_SESSION['admin_notice']);
if (is_post()) {
    if (!csrf_valid()) { http_response_code(403); exit('Session expired. Reload the page.'); }
    if (!$user) {
        $attempt = $_SESSION['admin_attempt'] ?? ['count'=>0,'since'=>time()];
        if (time() - $attempt['since'] >= 900) $attempt = ['count'=>0,'since'=>time()];
        if ($attempt['count'] >= 5) { http_response_code(429); $error = 'Too many attempts. Try again later.'; }
        else {
            $st = db()->prepare("SELECT id, password_hash FROM users WHERE role = 'admin' AND user_id = ? LIMIT 1");
            $st->execute([post('user_id')]);
            $row = $st->fetch();
            $pw = post_raw('password');
            $valid = password_verify($pw, $row['password_hash'] ?? SPP_DUMMY_HASH);
            if ($row && $valid) {
                unset($_SESSION['admin_attempt']);
                login_user((int)$row['id']);
                redirect('admin.php');
            }
            $attempt['count']++;
            $_SESSION['admin_attempt'] = $attempt;
            $error = 'Invalid administrator ID or password.';
        }
    } else {
        // All management operations require a fresh admin role and a valid CSRF token.
        $pdo = db();
        $action = post('action');
        try {
            if ($action === 'change_password') {
                $st = $pdo->prepare("SELECT password_hash FROM users WHERE id = ? AND role = 'admin'");
                $st->execute([$user['id']]);
                $hash = $st->fetchColumn();
                $pw = post_raw('new_password');
                if (!$hash || !password_verify(post_raw('current_password'), $hash)) throw new DomainException('Current password is incorrect.');
                if (strlen($pw) < 16 || strlen($pw) > 72 || $pw !== post_raw('confirm_password')) throw new DomainException('Use matching passwords of 16–72 bytes.');
                $pdo->prepare("UPDATE users SET password_hash = ? WHERE id = ? AND role = 'admin'")->execute([password_hash($pw, PASSWORD_DEFAULT), $user['id']]);
                login_user((int)$user['id']);
                $_SESSION['admin_notice'] = 'Administrator password changed.';
            } elseif ($action === 'create_user') {
                $role = post('role');
                if (!in_array($role, ['student','lecturer','advisor'], true)) throw new DomainException('Invalid account role.');
                $id = normalise_user_id($role, post('user_id'));
                $pw = post_raw('password');
                if ($role === 'student' ? student_id_problem($id) !== null : !preg_match('/^[A-Za-z0-9._-]{3,50}$/', $id)) throw new DomainException('Invalid account ID.');
                // Never recreate one of the legacy IDs that the original login treats as demo accounts.
                if (in_array(strtoupper($id), ['ST0001','ST0002','ST0003','ST0004','AD0001','B152510042','B152510334','B032410054','B152600001','B122210001','B082310002'], true)) throw new DomainException('Reserved legacy demo ID. Choose another ID.');
                if (strlen($pw) < 12 || strlen($pw) > 72) throw new DomainException('Use a password of 12–72 bytes.');
                [$clean,$errors] = validate_profile(['full_name'=>post('full_name'),'email'=>post('email'),'phone'=>post('phone')]);
                if ($errors) throw new DomainException(implode(' ', $errors));
                $pdo->prepare('INSERT INTO users (full_name,user_id,email,phone,password_hash,role) VALUES (?,?,?,?,?,?)')->execute([$clean['full_name'],$id,$clean['email'],$clean['phone'],password_hash($pw,PASSWORD_DEFAULT),$role]);
                $_SESSION['admin_notice'] = 'Account created.';
            } elseif ($action === 'create_catalog_course') {
                require_once __DIR__ . '/includes/records.php';
                $code = strtoupper(post('code'));
                $name = preg_replace('/\s+/u', ' ', post('name')) ?? '';
                if (!rec_course_code_ok($code) || mb_strlen($name)<2 || mb_strlen($name)>150) throw new DomainException('Enter a valid course code and name.');
                $pdo->beginTransaction();
                $st = $pdo->prepare('SELECT id FROM courses WHERE code = ? FOR UPDATE');
                $st->execute([$code]);
                if ($st->fetchColumn() !== false) throw new DomainException('This course code is already in the catalogue. Use Manage courses to assign a lecturer.');
                $pdo->prepare('INSERT INTO courses(code,name) VALUES (?,?)')->execute([$code,mb_strtoupper($name)]);
                $pdo->commit();
                $_SESSION['admin_notice'] = 'Course added to the catalogue. Assign a lecturer before students can enroll.';
            } elseif ($action === 'create_course') {
                $code = strtoupper(post('code')); $name = post('name');
                if (!preg_match('/^[A-Z0-9][A-Z0-9 ._-]{1,19}$/',$code) || mb_strlen($name)<2 || mb_strlen($name)>150) throw new DomainException('Enter a valid subject code and name.');
                $lecturer = (int)post('lecturer_id');
                $pdo->beginTransaction();
                $st = $pdo->prepare("SELECT id FROM users WHERE id = ? AND role = 'lecturer' FOR UPDATE");
                $st->execute([$lecturer]);
                if (!$st->fetchColumn()) throw new DomainException('Select a valid lecturer.');
                $st = $pdo->prepare('SELECT name FROM courses WHERE code = ? ORDER BY id LIMIT 1'); $st->execute([$code]); $existing = $st->fetchColumn();
                if ($existing !== false && mb_strtolower($existing)!==mb_strtolower($name)) throw new DomainException('This code already has a different subject name.');
                $st = $pdo->prepare('SELECT c.id FROM courses c JOIN course_lecturers cl ON cl.course_id=c.id WHERE c.code=? AND cl.lecturer_id=? LIMIT 1'); $st->execute([$code,$lecturer]);
                if ($st->fetchColumn()) throw new DomainException('This lecturer already teaches that subject.');
                // Claim an unused catalogue entry instead of duplicating it on first assignment.
                $st = $pdo->prepare('SELECT c.id FROM courses c WHERE c.code=? AND NOT EXISTS (SELECT 1 FROM course_lecturers cl WHERE cl.course_id=c.id) AND NOT EXISTS (SELECT 1 FROM enrollments e WHERE e.course_id=c.id) ORDER BY c.id LIMIT 1 FOR UPDATE');
                $st->execute([$code]);
                $class = $st->fetchColumn();
                if ($class === false) {
                    $pdo->prepare('INSERT INTO courses(code,name) VALUES (?,?)')->execute([$code,$existing!==false?$existing:mb_strtoupper($name)]);
                    $class = (int)$pdo->lastInsertId();
                }
                $pdo->prepare('INSERT INTO course_lecturers(course_id,lecturer_id) VALUES (?,?)')->execute([(int)$class,$lecturer]);
                $pdo->commit();
                $_SESSION['admin_notice'] = 'Class created and assigned.';
            } elseif ($action === 'enroll') {
                $student = (int)post('student_id'); $course = (int)post('course_id');
                $semester = (string)($SPP_CONFIG['default_semester'] ?? 'Current');
                $pdo->beginTransaction();
                $st = $pdo->prepare("SELECT user_id,full_name FROM users WHERE id=? AND role='student' FOR UPDATE"); $st->execute([$student]); $s = $st->fetch();
                if (!$s) throw new DomainException('Select a valid student.');
                $st = $pdo->prepare("SELECT c.code FROM courses c JOIN course_lecturers cl ON cl.course_id=c.id JOIN users u ON u.id=cl.lecturer_id AND u.role='lecturer' WHERE c.id=?"); $st->execute([$course]); $code=$st->fetchColumn();
                if (!$code) throw new DomainException('Select a class with an assigned lecturer.');
                $st=$pdo->prepare('SELECT e.id FROM enrollments e JOIN student_records sr ON sr.id=e.student_record_id JOIN courses c ON c.id=e.course_id WHERE sr.matric_no=? AND e.semester=? AND c.code=? LIMIT 1'); $st->execute([$s['user_id'],$semester,$code]);
                if ($st->fetchColumn()) throw new DomainException('Student is already enrolled in that subject this semester.');
                require_once __DIR__ . '/includes/records.php';
                [, $already] = rec_enroll($s['user_id'],$s['full_name'],$course,$semester);
                if ($already) throw new DomainException('Student is already enrolled.');
                $pdo->commit();
                $_SESSION['admin_notice'] = 'Enrollment created. Existing marks were not changed.';
            } else throw new DomainException('Unknown action.');
            redirect('admin.php');
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $error = $ex instanceof DomainException ? $ex->getMessage() : 'Unable to save. Check duplicate IDs or database configuration.';
        }
    }
}
if ($user) {
    $pdo=db();
    $users=$pdo->query('SELECT id,user_id,full_name,role FROM users ORDER BY role,full_name')->fetchAll();
    $lecturers=array_filter($users,fn($u)=>$u['role']==='lecturer');
    $students=array_filter($users,fn($u)=>$u['role']==='student');
    $courses=$pdo->query("SELECT c.id,c.code,c.name,u.full_name lecturer FROM courses c LEFT JOIN course_lecturers cl ON cl.course_id=c.id LEFT JOIN users u ON u.id=cl.lecturer_id AND u.role='lecturer' ORDER BY c.code,c.id")->fetchAll();
    $st=$pdo->prepare('SELECT sr.matric_no,sr.full_name,c.code,c.name,u.full_name lecturer FROM enrollments e JOIN student_records sr ON sr.id=e.student_record_id JOIN courses c ON c.id=e.course_id LEFT JOIN course_lecturers cl ON cl.course_id=c.id LEFT JOIN users u ON u.id=cl.lecturer_id WHERE e.semester=? ORDER BY sr.matric_no,c.code');
    $st->execute([(string)($SPP_CONFIG['default_semester']??'Current')]); $enrollments=$st->fetchAll();
}
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>SPP Administrator</title><link rel="stylesheet" href="assets/styles.css"><style>body{min-height:100vh}.admin-wrap{max-width:1180px;margin:2rem auto;padding:0 1rem}.admin-wrap .card{margin-bottom:1rem}.admin-wrap table{width:100%;border-collapse:collapse}.admin-wrap td,.admin-wrap th{padding:.6rem;text-align:left;border-bottom:1px solid #a1a1aa45}.admin-scroll{overflow:auto;max-height:420px}.admin-form{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:.8rem;align-items:end}.admin-form label{display:block}.admin-form input,.admin-form select{width:100%}.admin-top{display:flex;justify-content:space-between;align-items:center;gap:1rem;flex-wrap:wrap}.admin-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:1rem}.admin-num{font-size:1.7rem;font-weight:700}</style></head><body>
<main class="admin-wrap"<?= !$user?' style="max-width:480px"':'' ?>>
<div class="admin-top"><div><h1>🛡️ SPP Administrator</h1><p><?= $user?'Welcome, '.e($user['full_name']):'Restricted administrator access' ?></p></div><?php if($user): ?><form method="post" action="logout.php"><?= csrf_field() ?><button class="btn btn-primary">Sign out</button></form><?php endif ?></div>
<?php if($error): ?><div class="alert alert-error"><?= e($error) ?></div><?php endif ?>
<?php if($notice): ?><div class="card"><?= e($notice) ?></div><?php endif ?>
<?php if(!$user): ?>
<div class="card"><form method="post"><?= csrf_field() ?><label for="admin-id">Admin ID</label><input id="admin-id" name="user_id" autocomplete="username" required maxlength="50"><label for="admin-pw">Password</label><input id="admin-pw" name="password" type="password" autocomplete="current-password" required><button class="btn btn-primary btn-w100">Sign in</button></form><p><a href="index.php">Back to normal login</a></p></div>
<?php else: ?>
<div class="admin-grid"><?php foreach(['Students'=>count($students),'Lecturers'=>count($lecturers),'Advisors'=>count(array_filter($users,fn($u)=>$u['role']==='advisor')),'Class offerings'=>count($courses),'Current enrollments'=>count($enrollments)] as $label=>$n): ?><div class="card"><div><?= e($label) ?></div><div class="admin-num"><?= $n ?></div></div><?php endforeach ?></div>
<section class="card"><h2>Manage accounts</h2><form method="post" class="admin-form"><?= csrf_field() ?><input type="hidden" name="action" value="create_user"><label>Role<select name="role"><option value="student">Student</option><option value="lecturer">Lecturer</option><option value="advisor">Advisor</option></select></label><label>Full name<input name="full_name" required maxlength="100"></label><label>Account ID<input name="user_id" required maxlength="50"></label><label>Email<input name="email" type="email" required maxlength="254"></label><label>Phone<input name="phone" required maxlength="20"></label><label>Initial password<input name="password" type="password" required minlength="12" maxlength="72" autocomplete="new-password"></label><button class="btn btn-primary">Create account</button></form><div class="admin-scroll"><table><thead><tr><th>ID</th><th>Name</th><th>Role</th></tr></thead><tbody><?php foreach($users as $u): ?><tr><td><?= e($u['user_id']) ?></td><td><?= e($u['full_name']) ?></td><td><?= e(ucfirst($u['role'])) ?></td></tr><?php endforeach ?></tbody></table></div></section>
<section class="card">
  <h2>🆕 Course Not Listed?</h2>
  <p>Create a course and add it to the shared catalogue. Students can enroll after a lecturer is assigned.</p>
  <form method="post" class="admin-form">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="create_catalog_course">
    <label>Course Code<input name="code" required maxlength="20" placeholder="e.g. BAXI2223"></label>
    <label>Course Name<input name="name" required maxlength="150" placeholder="e.g. MACHINE LEARNING"></label>
    <button class="btn btn-primary" style="grid-column:1/-1">＋ Create &amp; Add to Course Catalogue</button>
  </form>
</section>
<section class="card"><h2>Manage courses</h2><form method="post" class="admin-form"><?= csrf_field() ?><input type="hidden" name="action" value="create_course"><label>Subject code<input name="code" required maxlength="20"></label><label>Subject name<input name="name" required maxlength="150"></label><label>Lecturer<select name="lecturer_id" required><option value="">Select lecturer</option><?php foreach($lecturers as $l): ?><option value="<?= (int)$l['id'] ?>"><?= e($l['full_name'].' ('.$l['user_id'].')') ?></option><?php endforeach ?></select></label><button class="btn btn-primary">Add class</button></form><div class="admin-scroll"><table><thead><tr><th>Code</th><th>Subject</th><th>Lecturer</th></tr></thead><tbody><?php foreach($courses as $c): ?><tr><td><?= e($c['code']) ?></td><td><?= e($c['name']) ?></td><td><?= e($c['lecturer']??'Unassigned') ?></td></tr><?php endforeach ?></tbody></table></div></section>
<section class="card"><h2>Manage enrollments — <?= e($SPP_CONFIG['default_semester']??'Current') ?></h2><form method="post" class="admin-form"><?= csrf_field() ?><input type="hidden" name="action" value="enroll"><label>Student<select name="student_id" required><option value="">Select student</option><?php foreach($students as $s): ?><option value="<?= (int)$s['id'] ?>"><?= e($s['user_id'].' — '.$s['full_name']) ?></option><?php endforeach ?></select></label><label>Class<select name="course_id" required><option value="">Select class</option><?php foreach($courses as $c): if(!$c['lecturer'])continue; ?><option value="<?= (int)$c['id'] ?>"><?= e($c['code'].' — '.$c['lecturer']) ?></option><?php endforeach ?></select></label><button class="btn btn-primary">Enroll student</button></form><div class="admin-scroll"><table><thead><tr><th>Matric number</th><th>Student</th><th>Course</th><th>Lecturer</th></tr></thead><tbody><?php foreach($enrollments as $r): ?><tr><td><?= e($r['matric_no']) ?></td><td><?= e($r['full_name']) ?></td><td><?= e($r['code'].' — '.$r['name']) ?></td><td><?= e($r['lecturer']??'Unassigned') ?></td></tr><?php endforeach ?></tbody></table></div></section>
<section class="card"><h2>Change administrator password</h2><form method="post" class="admin-form"><?= csrf_field() ?><input type="hidden" name="action" value="change_password"><label>Current password<input name="current_password" type="password" autocomplete="current-password" required></label><label>New password<input name="new_password" type="password" autocomplete="new-password" minlength="16" maxlength="72" required></label><label>Confirm password<input name="confirm_password" type="password" autocomplete="new-password" minlength="16" maxlength="72" required></label><button class="btn btn-primary">Change password</button></form></section>
<?php endif ?></main></body></html>
