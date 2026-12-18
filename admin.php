<?php
require __DIR__ . '/includes/bootstrap.php';
$user = require_role('admin');
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <link rel="icon" type="image/svg+xml" href="assets/favicon.svg" />
  <title>Admin Dashboard · Student Performance Prediction 🎓</title>
  <link rel="preconnect" href="https://fonts.googleapis.com" />
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet" />
  <link rel="stylesheet" href="assets/styles.css?v=<?= (int) @filemtime(__DIR__ . '/assets/styles.css') ?>" />
</head>
<body>
<div id="app-page" class="page">
  <nav class="sidebar" id="sidebar"></nav>
  <main class="main-content">

    <!-- VIEW: Add New Course -->
    <div class="view" id="view-add-course">
      <div class="page-header">
        <h1>📚 Add New Subject</h1>
        <p>Add a missing subject to the shared course catalogue for lecturers to teach and students to enroll in.</p>
      </div>
      <div class="card">
        <div class="card-title">🆕 Course Information</div>
        <div class="card-subtitle" style="margin-bottom:0.75rem">Enter the official course code and name. Students can enroll after a lecturer adds the course to their teaching list.</div>
        <div id="adv-course-alert" role="status" aria-live="polite"></div>
        <form id="adv-course-form" onsubmit="event.preventDefault(); createAdvisorCourse();">
          <div class="form-row">
            <div><label for="adv-course-code">Course Code</label><input type="text" id="adv-course-code" placeholder="e.g. BAXI2223" maxlength="20" required autocomplete="off" style="text-transform:uppercase" /></div>
            <div><label for="adv-course-name">Course Name</label><input type="text" id="adv-course-name" placeholder="e.g. MACHINE LEARNING" maxlength="150" required autocomplete="off" /></div>
          </div>
          <button type="submit" class="btn btn-primary btn-w100" id="adv-course-create-btn">➕ Add New Subject</button>
        </form>
      </div>
    </div>


    <!-- VIEW: Staff Invitations -->
    <div class="view" id="view-staff-invitations">
      <div class="page-header">
        <h1>🔑 Staff Invitations</h1>
        <p>Invite approved lecturers and academic advisors to register securely.</p>
      </div>
      <div class="card">
        <div class="card-title">➕ Create Invitation Code</div>
        <div class="card-subtitle" style="margin-bottom:0.75rem">Confirm the staff member's identity before creating a private, single-use code. It expires in 7 days.</div>
        <div id="staff-invite-alert" role="status" aria-live="polite"></div>
        <form id="staff-invite-form" onsubmit="event.preventDefault(); createStaffInvitation();">
          <div class="form-row">
            <div>
              <label for="staff-invite-role">Account Type</label>
              <select id="staff-invite-role" required>
                <option value="lecturer">Lecturer</option>
                <option value="advisor">Academic Advisor</option>
              </select>
            </div>
            <div>
              <label for="staff-invite-id">Staff ID</label>
              <input id="staff-invite-id" maxlength="50" placeholder="e.g. ST0006" autocomplete="off" required />
            </div>
          </div>
          <label for="staff-invite-email">Staff Email</label>
          <input type="email" id="staff-invite-email" maxlength="254" placeholder="Verified staff email address" autocomplete="off" required />
          <label for="staff-invite-password">Confirm Your Password</label>
          <input type="password" id="staff-invite-password" autocomplete="current-password" placeholder="Your admin account password" required />
          <button type="submit" class="btn btn-primary btn-w100" id="staff-invite-create-btn">🔑 Generate Invitation Code</button>
        </form>
        <div id="staff-invite-result" class="hidden" style="border-top:1px solid var(--border);margin-top:1rem;padding-top:1rem">
          <div class="card-title">✅ Invitation Created</div>
          <p id="staff-invite-recipient" class="card-subtitle"></p>
          <label for="staff-invite-code">Private Invitation Code</label>
          <input id="staff-invite-code" readonly autocomplete="off" spellcheck="false" style="font-family:monospace" />
          <div class="form-hint">Send this code privately to the verified staff member. It is displayed only here and cannot be recovered from invitation history.</div>
          <div style="display:flex;gap:0.5rem;flex-wrap:wrap;margin-top:0.75rem">
            <button type="button" class="btn btn-primary btn-sm" onclick="copyStaffInvitation()">📋 Copy Code</button>
            <button type="button" class="btn btn-ghost btn-sm" onclick="clearStaffInvitation()">Hide Code</button>
          </div>
          <div id="staff-invite-copy-status" class="form-hint" role="status"></div>
        </div>
      </div>
      <div class="card">
        <div class="card-title">📋 Invitation History <button type="button" class="btn btn-ghost btn-sm" style="margin-left:auto" onclick="loadStaffInvitations()">Refresh</button></div>
        <div class="card-subtitle" style="margin-bottom:0.75rem">View the latest 100 invitations, their status and expiry. Revoke any active invitation you no longer need.</div>
        <div id="staff-invite-history" class="table-wrap" aria-live="polite"></div>
      </div>
    </div>

  </main>
</div>
<?= dashboard_boot_script($user) ?>
<script src="assets/common.js?v=<?= (int) @filemtime(__DIR__ . '/assets/common.js') ?>"></script>
<script src="assets/admin.js?v=<?= (int) @filemtime(__DIR__ . '/assets/admin.js') ?>"></script>
</body>
</html>
