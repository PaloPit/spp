<?php
require __DIR__ . '/includes/bootstrap.php';
$user = require_role('advisor');
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <link rel="icon" type="image/svg+xml" href="assets/favicon.svg" />
  <title>Advisor Dashboard · Student Performance Prediction 🎓</title>
  <link rel="preconnect" href="https://fonts.googleapis.com" />
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet" />
  <script src="assets/vendor/chart.umd.min.js?v=<?= (int) @filemtime(__DIR__ . '/assets/vendor/chart.umd.min.js') ?>"></script>
  <link rel="stylesheet" href="assets/styles.css?v=<?= (int) @filemtime(__DIR__ . '/assets/styles.css') ?>" />
</head>
<body>
<div id="app-page" class="page">
  <nav class="sidebar" id="sidebar"></nav>
  <main class="main-content">

    <!-- VIEW: Advisee Overview -->
    <div class="view" id="view-overview">
      <div class="page-header">
        <h1>🧑‍💼 Advisee Overview</h1>
        <p>Track the students assigned to you, spot who needs a conversation first, and see which subjects are behind it.</p>
      </div>

      <div class="kpi-grid" id="kpi-grid"></div>

      <div class="grid-2">
        <div class="card">
          <div class="card-title">🍩 Advisee Risk Distribution</div>
          <div class="chart-wrap"><canvas id="advPieChart"></canvas></div>
        </div>
        <div class="card">
          <div class="card-title">🚨 Needs Attention First</div>
          <div class="card-subtitle" style="margin-bottom:0.75rem">Ranked by risk level, then number of problematic subjects</div>
          <div id="attention-list"></div>
        </div>
      </div>

      <div class="card">
        <div class="card-title" style="justify-content:space-between">📋 My Advisees <a class="btn btn-ghost btn-sm" href="api/export_csv.php" download>📥 Export CSV</a></div>
        <div class="roster-toolbar">
          <div class="search-box">
            <span class="search-icon">🔍</span>
            <input type="text" id="roster-search" placeholder="Search by name, matric no, department, course, lecturer..." oninput="renderAdviseeTable()" />
            <button id="clear-search" class="clear-btn hidden" onclick="clearRosterSearch()" title="Clear search">✕</button>
          </div>
          <div class="filter-row" style="margin-bottom:0">
            <span style="font-size:0.8rem;color:var(--text3);align-self:center">Risk:</span>
            <span class="filter-chip chip-high on" id="chip-high" onclick="toggleChip('high')">🔴 High</span>
            <span class="filter-chip chip-med on"  id="chip-med"  onclick="toggleChip('med')">🟡 Medium</span>
            <span class="filter-chip chip-low on"  id="chip-low"  onclick="toggleChip('low')">🟢 Low</span>
          </div>
        </div>
        <div class="table-wrap records-table-wrap">
          <table id="roster-table">
            <thead><tr><th>Matric No</th><th>Student Name</th><th>Attendance</th><th>Predicted Final</th><th>Problem Courses</th><th>Overall Risk</th><th>Action</th></tr></thead>
            <tbody id="roster-tbody"></tbody>
          </table>
        </div>
      </div>
    </div>

    <!-- VIEW: Advisee Detail -->
    <div class="view" id="view-detail">
      <div class="page-header">
        <h1>🔍 Advisee Detail &amp; Support Plan</h1>
        <p>Review one advisee's indicators and subject-by-subject diagnosis, then record your advising notes.</p>
      </div>

      <div class="card mb-4">
        <label>Select Advisee</label>
        <select id="detail-select" onchange="renderDetail()" style="margin-bottom:0"></select>
      </div>

      <div id="detail-empty" class="hidden">
        <div class="alert alert-warning">⚠️ No students are assigned to you yet. Ask the lecturer to assign you as Academic Advisor when adding student data.</div>
      </div>

      <div id="detail-content">
        <div id="detail-banner" class="risk-banner low">🟢 Current outlook: On track</div>
        <div class="card mb-4">
          <label>Course</label>
          <select id="detail-course" onchange="renderDetailCourse()" style="margin-bottom:0"></select>
        </div>
        <div class="grid-2">
          <div class="card">
            <div class="card-title">📊 Academic Profile</div>
            <div class="metric-grid" id="detail-metrics"></div>
          </div>
          <div class="card">
            <div class="card-title">📡 Performance Radar</div>
            <div class="chart-wrap"><canvas id="radarChartAdv"></canvas></div>
          </div>
        </div>

        <div class="card">
          <div class="card-title">📚 Subject-by-Subject Diagnosis</div>
          <div class="card-subtitle" style="margin-bottom:0.75rem">What is behind this student's risk level, and which lecturer to contact</div>
          <div id="detail-subjects" style="overflow-x:auto"></div>
        </div>

        <div class="grid-2">
          <div class="card">
            <div class="card-title">🤖 Likely Grade Outcome</div>
            <div id="detail-conf"></div>
            <div id="detail-pred" style="margin-top:0.75rem"></div>
          </div>
          <div class="card">
            <div class="card-title">🧭 Suggested Advisor Actions</div>
            <div id="detail-actions"></div>
          </div>
        </div>

        <div class="card">
          <div class="card-title">🔎 Why this prediction?</div>
          <div class="card-subtitle" style="margin-bottom:0.75rem">The assessments that push this student's risk up or down compared with the cohort the model was trained on</div>
          <div id="detail-drivers"></div>
        </div>

        <div class="card">
          <div class="card-title">📝 Advising Notes</div>
          <div class="card-subtitle" style="margin-bottom:0.75rem">Saved with the student's record as a history. Only advisors and lecturers can see these notes.</div>
          <textarea id="advisor-note" rows="4" placeholder="e.g. Met on 21 Oct. Agreed on a weekly study timetable and a follow-up in two weeks."></textarea>
          <div style="display:flex;align-items:center;gap:0.75rem;margin-top:0.75rem;flex-wrap:wrap">
            <button class="btn btn-primary btn-sm" onclick="saveAdvisorNote()">💾 Save Note</button>
            <span id="note-status" style="font-size:0.8rem;color:var(--text3)"></span>
          </div>
          <div id="note-history" style="margin-top:1rem"></div>
        </div>
      </div>
    </div>

    <!-- VIEW: Add New Course -->
    <div class="view" id="view-add-course">
      <div class="page-header">
        <h1>📚 Add New Course</h1>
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
          <button type="submit" class="btn btn-primary btn-w100" id="adv-course-create-btn">➕ Add New Course</button>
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
          <input type="password" id="staff-invite-password" autocomplete="current-password" placeholder="Your advisor account password" required />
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
        <div class="card-title">📋 My Invitations <button type="button" class="btn btn-ghost btn-sm" style="margin-left:auto" onclick="loadStaffInvitations()">Refresh</button></div>
        <div class="card-subtitle" style="margin-bottom:0.75rem">View your latest 100 invitations, their status and expiry. Revoke any active invitation you no longer need.</div>
        <div id="staff-invite-history" class="table-wrap" aria-live="polite"></div>
      </div>
    </div>

  </main>
</div>
<?= dashboard_boot_script($user) ?>
<script src="assets/common.js?v=<?= (int) @filemtime(__DIR__ . '/assets/common.js') ?>"></script>
<script src="assets/advisor.js?v=<?= (int) @filemtime(__DIR__ . '/assets/advisor.js') ?>"></script>
</body>
</html>
