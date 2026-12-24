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

    <!-- VIEW: System Overview -->
    <div class="view" id="view-overview">
      <div class="page-header">
        <h1>🛡️ Admin Dashboard</h1>
        <p>Manage system access, staff registrations and the shared subject catalogue.</p>
      </div>
      <div class="card">
        <div class="card-title">System Overview <button type="button" class="btn btn-ghost btn-sm" style="margin-left:auto" onclick="loadAdminOverview()">Refresh</button></div>
        <div class="metric-grid" id="admin-overview-metrics" style="grid-template-columns:repeat(auto-fit,minmax(150px,1fr))" aria-live="polite"></div>
        <div class="form-hint">Account totals include active and suspended accounts. Subjects are counted once per course code.</div>
      </div>
      <div class="card">
        <div class="card-title">Quick Actions</div>
        <div style="display:flex;gap:0.6rem;flex-wrap:wrap">
          <button class="btn btn-primary" onclick="showView('users')">👥 Manage Users</button>
          <button class="btn btn-ghost" onclick="showView('add-course')">📚 Manage Subjects</button>
          <button class="btn btn-ghost" onclick="showView('staff-invitations')">🔑 Invite Staff</button>
        </div>
      </div>
    </div>

    <!-- VIEW: User Management -->
    <div class="view" id="view-users">
      <div class="page-header">
        <h1>👥 User Management</h1>
        <p>Search registered accounts and control access to the system.</p>
      </div>
      <div id="admin-user-alert" role="status" aria-live="polite"></div>
      <div class="card hidden" id="admin-account-action">
        <div class="card-title" id="admin-account-action-title"></div>
        <p class="card-subtitle" id="admin-account-action-description"></p>
        <form id="admin-account-action-form" autocomplete="off" onsubmit="event.preventDefault(); submitAdminAccountAction();">
          <label for="admin-account-reason">Reason</label>
          <input id="admin-account-reason" maxlength="200" placeholder="Reason for this account access change" required />
          <label for="admin-account-password">Confirm Your Admin Password</label>
          <input type="password" id="admin-account-password" autocomplete="current-password" required />
          <div style="display:flex;gap:0.6rem;flex-wrap:wrap">
            <button type="submit" class="btn btn-primary" id="admin-account-submit">Confirm</button>
            <button type="button" class="btn btn-ghost" id="admin-account-cancel" onclick="clearAdminAccountAction()">Cancel</button>
          </div>
        </form>
      </div>
      <div class="card">
        <div class="card-title">Registered Accounts</div>
        <form onsubmit="event.preventDefault(); loadAdminUsers(1);">
          <div class="form-row" style="align-items:flex-end">
            <div><label for="admin-user-search">Search</label><input id="admin-user-search" maxlength="100" placeholder="Name, ID or email" /></div>
            <div><label for="admin-user-role">Role</label><select id="admin-user-role" onchange="loadAdminUsers(1)"><option value="">All roles</option><option value="student">Student</option><option value="lecturer">Lecturer</option><option value="advisor">Academic Advisor</option><option value="admin">Admin</option></select></div>
            <div><label for="admin-user-status">Status</label><select id="admin-user-status" onchange="loadAdminUsers(1)"><option value="">All statuses</option><option value="active">Active</option><option value="suspended">Suspended</option></select></div>
          </div>
          <button type="submit" class="btn btn-ghost btn-sm">Search / Refresh</button>
        </form>
        <div id="admin-users-table" class="table-wrap" style="margin-top:1rem" aria-live="polite"></div>
        <div style="display:flex;gap:0.5rem;align-items:center;flex-wrap:wrap;margin-top:1rem">
          <span id="admin-users-page" class="form-hint" style="margin-right:auto"></span>
          <button class="btn btn-ghost btn-sm hidden" id="admin-users-prev" onclick="loadAdminUsers(adminUsersPage-1)" disabled>← Previous</button>
          <button class="btn btn-ghost btn-sm hidden" id="admin-users-next" onclick="loadAdminUsers(adminUsersPage+1)" disabled>Next →</button>
        </div>
        <p class="form-hint">Suspension blocks sign-in and existing sessions; marks and enrollments are preserved. Administrator accounts are protected.</p>
      </div>
    </div>

    <!-- VIEW: Account Activity -->
    <div class="view" id="view-account-activity">
      <div class="page-header">
        <h1>📋 Account Activity</h1>
        <p>Review the latest 100 suspension and reactivation actions, including who authorized them and why.</p>
      </div>
      <div class="card">
        <div class="card-title">Account Access History <button type="button" class="btn btn-ghost btn-sm" style="margin-left:auto" onclick="loadAdminActivity()">Refresh</button></div>
        <div class="table-wrap" id="admin-activity-table" aria-live="polite"></div>
      </div>
    </div>

    <!-- VIEW: Subject Management -->
    <div class="view" id="view-add-course">
      <div class="page-header">
        <h1>📚 Subject Management</h1>
        <p>View, add and delete unused subjects in the shared catalogue.</p>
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
      <div class="card">
        <div class="card-title">Subject Catalogue</div>
        <div class="card-subtitle" style="margin-bottom:0.75rem">Only subjects without student enrollments or lecturer assignments can be deleted.</div>
        <div id="admin-subject-delete-alert" role="status" aria-live="polite"></div>
        <form onsubmit="event.preventDefault(); loadAdminSubjects(1);" style="display:flex;flex-wrap:wrap;gap:0.5rem;align-items:center">
          <label for="admin-subject-search" style="margin:0">Search subjects</label>
          <input id="admin-subject-search" maxlength="100" placeholder="Course code or name" oninput="scheduleAdminSubjectSearch()" style="max-width:320px;margin:0" />
          <button type="submit" class="btn btn-ghost btn-sm">Search / Refresh</button>
        </form>
        <div id="admin-subjects-table" class="table-wrap" style="margin-top:1rem" aria-live="polite"></div>
        <div style="display:flex;gap:0.5rem;align-items:center;flex-wrap:wrap;margin-top:1rem">
          <span id="admin-subjects-page" class="form-hint" style="margin-right:auto"></span>
          <button class="btn btn-ghost btn-sm hidden" id="admin-subjects-prev" onclick="loadAdminSubjects(adminSubjectsPage-1)" disabled>← Previous</button>
          <button class="btn btn-ghost btn-sm hidden" id="admin-subjects-next" onclick="loadAdminSubjects(adminSubjectsPage+1)" disabled>Next →</button>
        </div>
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
