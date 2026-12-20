<?php
require __DIR__ . '/includes/bootstrap.php';
$user = require_role('lecturer');
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <link rel="icon" type="image/svg+xml" href="assets/favicon.svg" />
  <title>Lecturer Dashboard · Student Performance Prediction 🎓</title>
  <link rel="preconnect" href="https://fonts.googleapis.com" />
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet" />
  <script src="assets/vendor/chart.umd.min.js?v=<?= (int) @filemtime(__DIR__ . '/assets/vendor/chart.umd.min.js') ?>"></script>
  <link rel="stylesheet" href="assets/styles.css?v=<?= (int) @filemtime(__DIR__ . '/assets/styles.css') ?>" />
</head>
<body>
<div id="app-page" class="page">
  <nav class="sidebar" id="sidebar"></nav>
  <main class="main-content">

    <!-- VIEW: Class Overview -->
    <div class="view" id="view-overview">
      <div class="page-header">
        <h1>📊 Class Risk Overview &amp; Cohort Analytics</h1>
        <p>Monitor the students enrolled in your courses and identify high-risk individuals early.</p>
      </div>

      <div id="ov-alert"></div>
      <div class="card mb-4" style="padding:0.9rem 1.25rem;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:0.75rem">
        <div style="display:flex;align-items:center;gap:0.7rem">
          <span style="font-size:1.4rem">🗄️</span>
          <div>
            <div style="font-size:0.88rem;font-weight:700;color:var(--text)">My Students</div>
            <div style="font-size:0.75rem;color:var(--text3)" id="db-status-text">Loading…</div>
          </div>
        </div>
        <div style="display:flex;gap:0.5rem;flex-wrap:wrap">
          <button class="btn btn-primary btn-sm" onclick="showView('add')">➕ Add Marks</button>
          <button class="btn btn-ghost btn-sm" onclick="showView('import')">📤 Import CSV</button>
          <button class="btn btn-ghost btn-sm" onclick="toggleExportPanel()" title="Choose which students to export">📥 Export CSV</button>
          <button class="btn btn-ghost btn-sm" onclick="rescoreAll()" title="Re-run the model on records scored by an older model">🔄 Re-score</button>
        </div>
      </div>

      <div class="card hidden" id="export-panel" style="padding:1rem 1.25rem">
        <div class="card-title">📥 Export student records</div>
        <div class="card-subtitle" style="margin-bottom:0.8rem">Export all students in your classes or limit the CSV to one course and/or semester.</div>
        <div class="form-row" style="align-items:flex-end">
          <div>
            <label for="export-course">Course</label>
            <select id="export-course" style="margin-bottom:0"></select>
          </div>
          <div>
            <label for="export-semester">Semester</label>
            <select id="export-semester" style="margin-bottom:0">
              <option value="">All semesters</option>
              <option value="Current">Current</option>
            </select>
          </div>
          <div style="display:flex;gap:0.5rem">
            <button class="btn btn-primary" onclick="downloadLecturerExport()">📥 Download CSV</button>
            <button class="btn btn-ghost" onclick="toggleExportPanel(false)">Cancel</button>
          </div>
        </div>
      </div>

      <div class="kpi-grid" id="kpi-grid"></div>
      <div class="grid-2">
        <div class="card">
          <div class="card-title">🍩 Risk Distribution</div>
          <div class="chart-wrap"><canvas id="pieChart"></canvas></div>
        </div>
        <div class="card">
          <div class="card-title">🤖 What Drives the Prediction</div>
          <div class="card-subtitle" style="margin-bottom:0.5rem;font-size:0.78rem;color:var(--text3)">Permutation importance measured on unseen students (higher = the model relies on it more)</div>
          <div class="chart-wrap" style="height:240px"><canvas id="importanceChart"></canvas></div>
        </div>
      </div>

      <div class="card" id="student-support-centre">
        <div class="card-title">🎯 Student Support Centre <span id="support-semester" class="badge" style="margin-left:auto"></span></div>
        <div class="card-subtitle" style="margin-bottom:0.8rem">Identify coursework that needs attention and record academic follow-ups for your own students.</div>
        <div id="support-alert" role="status" aria-live="polite"></div>
        <div class="metric-grid" id="support-metrics" aria-live="polite"></div>
        <p class="form-hint" style="margin:0.5rem 0 1rem">Use predicted risk to guide a conversation, not as a final verdict. Predicted improvement compares saved estimates from the same model, not confirmed final grades.</p>
        <div class="roster-toolbar" style="align-items:flex-end">
          <div class="search-box">
            <span class="search-icon">🔍</span>
            <input type="search" id="support-search" aria-label="Search support records" placeholder="Search student, matric no or subject..." oninput="searchSupportCentre()" />
          </div>
          <div>
            <label for="support-filter">Show</label>
            <select id="support-filter" onchange="loadSupportCentre(0)" style="margin-bottom:0">
              <option value="attention">Needs attention</option>
              <option value="high">High risk</option>
              <option value="missing">Pending marks</option>
              <option value="improving">Predicted improvement</option>
              <option value="followups">Follow-up history</option>
              <option value="all">All students</option>
            </select>
          </div>
          <button type="button" class="btn btn-ghost btn-sm" onclick="loadSupportCentre(0)">Refresh</button>
        </div>
        <div id="support-table" class="table-wrap" aria-live="polite"><p class="card-subtitle">Loading student support records…</p></div>
        <div id="support-pager" style="display:flex;justify-content:space-between;gap:0.5rem;align-items:center;margin:0.75rem 0;font-size:0.8rem;color:var(--text3)"></div>
        <section id="support-editor" class="hidden" style="border-top:1px solid var(--border);padding-top:1rem;margin-top:1rem">
          <div class="card-title">📝 Record academic follow-up <button type="button" class="btn btn-ghost btn-sm" style="margin-left:auto" onclick="closeSupportEditor()">Close</button></div>
          <p id="support-selected" style="font-weight:600;margin-bottom:0.75rem"></p>
          <div id="support-editor-alert" role="status"></div>
          <form id="support-form" onsubmit="event.preventDefault();saveSupportFollowup()">
            <div class="form-row">
              <div><label for="support-action">Support action</label>
                <select id="support-action" required>
                  <option value="consultation">Consultation</option>
                  <option value="exercises">Additional exercises</option>
                  <option value="revision">Revision materials</option>
                  <option value="advisor">Refer to academic advisor</option>
                  <option value="other">Other academic support</option>
                </select></div>
              <div><label for="support-status">Status</label>
                <select id="support-status" required>
                  <option value="pending">Pending</option>
                  <option value="in_progress">In progress</option>
                  <option value="followed_up">Followed up</option>
                </select></div>
            </div>
            <label for="support-note">Academic note (optional)</label>
            <textarea id="support-note" rows="3" maxlength="500" placeholder="Record the support provided or next steps."></textarea>
            <p class="form-hint">Academic notes stay in your follow-up history. Selecting a referral does not automatically send a message.</p>
            <button type="submit" id="support-save" class="btn btn-primary">💾 Save Follow-up</button>
          </form>
          <div class="card-title" style="margin-top:1.25rem">Follow-up History</div>
          <div id="support-history" aria-live="polite"></div>
        </section>
      </div>

      <div class="card">
        <div class="card-title">📋 Student Roster</div>
        <div class="roster-toolbar">
          <div class="search-box">
            <span class="search-icon">🔍</span>
            <input type="text" id="roster-search" placeholder="Search by name, matric no, department, course, advisor..." oninput="onRosterSearch()" />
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
            <thead><tr><th>Matric No</th><th>Student Name</th><th>Department</th><th>Advisor</th><th>Courses</th><th>Attendance</th><th>Predicted Final</th><th>Risk</th><th>Action</th></tr></thead>
            <tbody id="roster-tbody"></tbody>
          </table>
        </div>
        <div id="roster-pager" style="display:flex;justify-content:space-between;align-items:center;gap:0.75rem;margin-top:0.9rem;font-size:0.8rem;color:var(--text3)"></div>
      </div>
    </div>

    <!-- VIEW: My Courses -->
    <div class="view" id="view-courses">
      <div class="page-header">
        <h1>📚 My Courses</h1>
        <p>Choose the subjects you teach. Each lecturer has a separate class roster, even when another lecturer teaches the same subject.</p>
      </div>
      <div id="crs-alert"></div>
      <div class="card">
        <div class="card-title">🎓 Courses I Teach <span class="badge" style="margin-left:auto">Maximum 5 subjects</span></div>
        <div id="crs-mine" style="overflow-x:auto"></div>
      </div>
      <div class="card">
        <div class="card-title">➕ Add From the Catalogue</div>
        <div class="card-subtitle" style="margin-bottom:0.75rem">Add existing courses to your teaching list. If a course is missing, ask your academic advisor to create it.</div>
        <div class="search-box" style="margin-bottom:0.75rem">
          <span class="search-icon">🔍</span>
          <input type="text" id="crs-search" placeholder="Search by code, name or lecturer..." oninput="renderCatalog()" />
        </div>
        <div id="crs-catalog" style="max-height:340px;overflow:auto"></div>
      </div>
    </div>

    <!-- VIEW: Add Student Marks -->
    <div class="view" id="view-add">
      <div class="page-header">
        <h1>➕ Add Student Marks</h1>
        <p>Choose one of your courses, then a student who is enrolled in it, and enter their marks. The AI model predicts their risk automatically.</p>
      </div>
      <div class="grid-2">
        <div class="card">
          <div class="card-title">📝 Course &amp; Student</div>
          <div id="add-alert"></div>
          <div class="form-section-title">1. Course</div>
          <label for="add-course">Course you teach</label>
          <select id="add-course" onchange="pickAddCourse()"></select>
          <div class="form-section-title">2. Student (enrolled in this course)</div>
          <label for="add-student">Student</label>
          <input type="text" id="add-student-filter" placeholder="🔍 Type a name or ID to narrow the list…" oninput="filterAddStudents()" autocomplete="off" style="margin-bottom:0.5rem" />
          <select id="add-student" onchange="pickAddStudent()"></select>
          <p class="form-hint" id="add-student-hint"></p>
          <div id="add-form-body">
            <div class="form-row">
              <div><label for="add-advisor">Academic Advisor</label><select id="add-advisor"></select></div>
              <div></div>
            </div>
            <div class="form-section-title">3. Assessment Marks (used by the AI model)</div>
            <div class="form-row" id="add-sliders"></div>
            <div class="form-section-title">Optional</div>
            <div class="form-row">
              <div><label for="add-attendance">Attendance (%)</label><input type="number" id="add-attendance" min="0" max="100" step="0.1" placeholder="e.g. 88" /></div>
              <div><label for="add-final">Final Exam Mark <span style="font-weight:400;color:var(--text3)">(after the exam)</span></label><input type="number" id="add-final" min="0" max="100" step="0.1" placeholder="leave empty until known" /></div>
            </div>
            <div class="form-row">
              <div><label for="add-studyHours">Study Hours / Week</label><input type="number" id="add-studyHours" min="0" max="168" step="0.1" /></div>
              <div><label for="add-stress">Stress Level (1-10)</label><input type="number" id="add-stress" min="1" max="10" step="1" /></div>
            </div>
            <label for="add-sleep">Sleep Hours / Night</label><input type="number" id="add-sleep" min="0" max="24" step="0.1" />
            <p class="form-hint">Attendance, study hours, stress and sleep are stored for reference. In the training data they added no predictive value, so the model does not use them.</p>
            <div style="display:flex;gap:0.5rem;flex-wrap:wrap">
              <button class="btn btn-primary" style="flex:1" id="add-submit" onclick="addStudent()">📥 Save Marks &amp; Predict</button>
              <button class="btn btn-danger" id="add-clear" onclick="clearMarks()" title="Take these marks back out (the student stays enrolled)">🗑️ Clear marks</button>
            </div>
          </div>
        </div>
        <div>
          <div class="card">
            <div class="card-title">🔮 Live Prediction</div>
            <div id="add-banner" class="risk-banner low">🟢 Current outlook: On track</div>
            <div id="add-conf"></div>
            <div id="add-pred" class="mt-4"></div>
          </div>
          <div class="card">
            <div class="card-title">📋 Students in this course <span id="add-roster-count" class="badge" style="margin-left:auto"></span></div>
            <div class="table-wrap records-table-wrap" style="max-height:300px">
              <table><thead><tr><th>Matric</th><th>Name</th><th>Marks</th><th>Risk</th></tr></thead>
              <tbody id="add-roster-tbody"></tbody></table>
            </div>
          </div>
        </div>
      </div>
    </div>

    <!-- VIEW: Import CSV -->
    <div class="view" id="view-import">
      <div class="page-header">
        <h1>📤 Import Marks from CSV</h1>
        <p>Enter the marks of many enrolled students at once. Each student is scored by the AI model as they are imported.</p>
      </div>
      <div class="grid-2">
        <div class="card">
          <div class="card-title">📁 Upload</div>
          <div id="imp-alert"></div>
          <label for="imp-course">Course you teach</label>
          <select id="imp-course"></select>
          <label for="imp-file">CSV file</label>
          <input type="file" id="imp-file" accept=".csv,text/csv" style="margin-bottom:1rem" />
          <label for="imp-semester">Semester</label><input type="text" id="imp-semester" maxlength="20" />
          <label style="display:flex;align-items:center;gap:0.5rem;font-weight:500;margin-bottom:1rem"><input type="checkbox" id="imp-final" style="width:auto;margin:0" /> Also store the Final_Score column (actual exam marks)</label>
          <button class="btn btn-primary btn-w100" id="imp-submit" onclick="importCsv()">📤 Import &amp; Predict</button>
          <div id="imp-result" class="mt-4"></div>
        </div>
        <div class="card">
          <div class="card-title">ℹ️ Expected columns</div>
          <div class="rec-card"><span class="rec-icon">✅</span><div><strong>Required:</strong> Student_ID (the student's ID, e.g. B152510001), Midterm_Score, Assignments_Avg, Quizzes_Avg, Participation_Score, Projects_Score (all 0-100).</div></div>
          <div class="rec-card"><span class="rec-icon">➕</span><div><strong>Optional:</strong> Attendance (%), Final_Score.</div></div>
          <div class="rec-card"><span class="rec-icon">🎓</span><div>Only students who have <strong>enrolled</strong> in the chosen course for that semester are updated. Other rows are skipped and listed after the import.</div></div>
          <div class="rec-card"><span class="rec-icon">🔁</span><div>Importing a student again <strong>updates</strong> their marks and refreshes the prediction.</div></div>
        </div>
      </div>
    </div>

    <!-- VIEW: Diagnostic -->
    <div class="view" id="view-diagnostic">
      <div class="page-header">
        <h1>🔍 Individual Student Diagnostic</h1>
        <p>Select a student and course, move the sliders, and see the model's risk prediction update (what-if only, nothing is saved).</p>
      </div>
      <div class="card mb-4">
        <div class="form-row" style="align-items:flex-end">
          <div>
            <label for="diag-search">🔍 Quick Search Student</label>
            <input type="text" id="diag-search" placeholder="Type name or matric to filter..." oninput="onDiagSearch()" style="margin-bottom:0" autocomplete="off" />
          </div>
          <div>
            <label for="diag-select">Select Student</label>
            <select id="diag-select" onchange="pickDiagStudent()" style="margin-bottom:0"></select>
          </div>
        </div>
        <div style="margin-top:0.9rem">
          <label for="diag-course">Course</label>
          <select id="diag-course" onchange="pickDiagCourse()" style="margin-bottom:0"></select>
        </div>
      </div>
      <div id="diag-empty" class="hidden"><div class="alert alert-warning">⚠️ No student records yet. Add your courses under "My Courses", then enter marks for the students who enrolled.</div></div>
      <div id="diag-content">
        <div class="grid-2">
          <div class="card">
            <div class="card-title">🎚️ Assessment Marks (editable simulator)</div>
            <div id="diag-sliders"></div>
            <div style="display:flex;gap:0.5rem;align-items:center;flex-wrap:wrap">
              <button class="btn btn-ghost btn-sm" onclick="resetDiag()">↩️ Reset to recorded marks</button>
              <span id="diag-recorded" style="font-size:0.78rem;color:var(--text3)"></span>
            </div>
          </div>
          <div>
            <div id="diag-banner" class="risk-banner low">🟢 Current outlook: On track</div>
            <div class="card">
              <div class="card-title">🤖 Likely Grade Outcome</div>
              <div id="diag-conf"></div>
              <div id="diag-pred" class="mt-4"></div>
            </div>
            <div class="card">
              <div class="card-title">📡 Performance Radar</div>
              <div class="chart-wrap"><canvas id="radarChartLec"></canvas></div>
            </div>
          </div>
        </div>
        <div class="card">
          <div class="card-title">🧭 Why This Prediction?</div>
          <div id="diag-drivers"></div>
        </div>
        <div class="grid-2 mt-4">
          <div class="card">
            <div class="card-title">🛠️ Lecturer Interventions</div>
            <div id="lec-interventions"></div>
          </div>
          <div class="card">
            <div class="card-title">💡 Student Improvement Suggestions</div>
            <div id="stu-suggestions"></div>
          </div>
        </div>
      </div>
    </div>
  </main>
</div>
<?= dashboard_boot_script($user) ?>
<script src="assets/common.js?v=<?= (int) @filemtime(__DIR__ . '/assets/common.js') ?>"></script>
<script src="assets/lecturer.js?v=<?= (int) @filemtime(__DIR__ . '/assets/lecturer.js') ?>"></script>
</body>
</html>
