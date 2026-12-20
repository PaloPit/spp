// ============================================================
// LECTURER DASHBOARD  (lecturer.php)
// Views: Class Overview · My Courses · Add Student Marks (course first, then an enrolled student) · Import CSV · Individual Diagnostic
// All data lives in MySQL (api/*.php). Risk predictions come from the trained model on the server.
// ============================================================
const AUTH_OK = requireRole('lecturer');

let SUMMARY = null;

let exportCoursesLoaded = false;
async function toggleExportPanel(show = null) {
  const panel = $('export-panel');
  const shouldShow = show === null ? panel.classList.contains('hidden') : show;
  panel.classList.toggle('hidden', !shouldShow);
  if (!shouldShow || exportCoursesLoaded) return;
  try {
    await loadMyCourses();
    $('export-course').innerHTML = '<option value="">All courses I teach</option>' +
      LC.mine.map(c => `<option value="${c.id}">${esc(c.code)} - ${esc(c.name)}</option>`).join('');
    exportCoursesLoaded = true;
  } catch (e) {
    $('export-course').innerHTML = '<option value="">Unable to load courses</option>';
  }
}
function downloadLecturerExport() {
  const params = new URLSearchParams();
  const course = $('export-course').value;
  const semester = $('export-semester').value;
  if (course) params.set('courseId', course);
  if (semester) params.set('semester', semester);
  window.location.href = 'api/export_csv.php' + (params.toString() ? '?' + params : '');
}

// ---------------- shared bits ----------------
function fillAdvisorSelect(id, noneLabel) {
  const sel = $(id);
  if (!sel) return;
  const cur = sel.value;
  sel.innerHTML = `<option value="">${noneLabel}</option>` + (SPP.advisors || []).map(a =>
    `<option value="${esc(a.id)}">${esc(a.name)} (${esc(a.id)})</option>`).join('');
  sel.value = cur;
}
function setDefaultSemester(id) {
  const el = $(id);
  if (el && !el.value) el.value = SPP.defaultSemester || 'Current';
}
async function refreshSummary() {
  const d = await loadSummary();
  SUMMARY = d.summary;
  setSbCount(SUMMARY ? SUMMARY.total : 0);
  return d;
}
function fieldErrorsHtml(err) {
  const f = err.fields || {};
  const items = Object.values(f).map(m => `<li>${esc(m)}</li>`).join('');
  return `⚠️ ${esc(err.message)}${items ? `<ul style="margin:0.3rem 0 0 1.1rem;font-weight:400">${items}</ul>` : ''}`;
}

// ============================================================
// OVERVIEW
// ============================================================
async function renderOverview() {
  try { await refreshSummary(); } catch (e) { showAlert('ov-alert', 'error', '⚠️ ' + esc(e.message)); }
  const s = SUMMARY || { total: 0, high: 0, medium: 0, low: 0, noData: 0 };
  const total = s.total;
  $('db-status-text').textContent = `${total} student(s) enrolled in your courses` + (s.noData ? ` · ${s.noData} awaiting marks` : '') +
    (MODEL ? ` · model ${MODEL.version}` : '');
  $('kpi-grid').innerHTML = `
    <div class="kpi-card"><div class="kpi-label">Total Students</div><div class="kpi-value">${total}</div></div>
    <div class="kpi-card kpi-high"><div class="kpi-label">🔴 High Risk</div><div class="kpi-value">${s.high}</div><div class="kpi-sub" style="color:var(--red)">${pct(s.high, total)}% of class</div></div>
    <div class="kpi-card kpi-med"><div class="kpi-label">🟡 Medium Risk</div><div class="kpi-value">${s.medium}</div><div class="kpi-sub" style="color:var(--yellow)">${pct(s.medium, total)}% of class</div></div>
    <div class="kpi-card kpi-low"><div class="kpi-label">🟢 Low Risk</div><div class="kpi-value">${s.low}</div><div class="kpi-sub" style="color:var(--green)">${pct(s.low, total)}% of class</div></div>`;
  donut('pieChart', s.high, s.medium, s.low, '60%', 12);
  renderImportance();
  loadSupportCentre(0);
}

function renderImportance() {
  destroyChart('importanceChart');
  if (typeof Chart === 'undefined' || !MODEL || !MODEL.metrics.permutation_importance) return;
  const imp = Object.entries(MODEL.metrics.permutation_importance).map(([k, v]) => ({ label: SCORE_LABELS[k] || k, v })).sort((a, b) => a.v - b.v);
  chartInstances['importanceChart'] = new Chart($('importanceChart'), {
    type: 'bar',
    data: { labels: imp.map(x => x.label), datasets: [{ data: imp.map(x => x.v), backgroundColor: imp.map((_, i) => `hsla(220,65%,${62 - i * 4}%,0.9)`), borderWidth: 0 }] },
    options: {
      indexAxis: 'y', responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } },
      scales: { x: { ticks: { color: '#8890b8', font: { family: 'Inter' } }, grid: { color: 'rgba(90,111,214,0.08)' } },
                y: { ticks: { color: '#4a5080', font: { family: 'Inter' } }, grid: { display: false } } }
    }
  });
}

// ============================================================
// STUDENT SUPPORT CENTRE (api/lecturer_support.php)
// ============================================================
const SUPPORT = { rows: [], offset: 0, total: 0, limit: 15, seq: 0, selected: null, historySeq: 0 };
const SUPPORT_ACTION_LABELS = {
  consultation: 'Consultation', exercises: 'Additional exercises', revision: 'Revision materials',
  advisor: 'Refer to academic advisor', other: 'Other academic support'
};
const SUPPORT_STATUS_LABELS = {
  not_started: 'Not started', pending: 'Pending', in_progress: 'In progress', followed_up: 'Followed up'
};
const SUPPORT_STATUS_COLORS = { not_started: 'var(--text3)', pending: 'var(--yellow)', in_progress: 'var(--primary)', followed_up: 'var(--green)' };

function supportStatusBadge(status) {
  const label = SUPPORT_STATUS_LABELS[status] || 'Not started';
  const color = SUPPORT_STATUS_COLORS[status] || 'var(--text3)';
  return `<span class="badge" style="color:${color}">${esc(label)}</span>`;
}

const searchSupportCentre = debounce(() => loadSupportCentre(0), 250);
function changeSupportSemester() {
  closeSupportEditor();
  SUPPORT.rows = [];
  $('support-pager').innerHTML = '';
  $('support-table').textContent = 'Loading student support records…';
  loadSupportCentre(0);
}
async function loadSupportCentre(offset = 0) {
  const seq = ++SUPPORT.seq;
  const params = new URLSearchParams({
    filter: $('support-filter').value,
    semester: $('support-semester-select').value,
    q: $('support-search').value.trim(), offset: Math.max(0, offset)
  });
  try {
    const d = await api('lecturer_support.php?' + params);
    if (seq !== SUPPORT.seq) return;
    SUPPORT.rows = Array.isArray(d.rows) ? d.rows : [];
    SUPPORT.offset = Number(d.offset) || 0;
    SUPPORT.total = Number(d.total) || 0;
    SUPPORT.limit = Number(d.limit) || 15;
    $('support-semester').textContent = d.semester;
    const semesterSelect = $('support-semester-select');
    const semesters = Array.isArray(d.semesters) ? d.semesters : [d.semester];
    semesterSelect.innerHTML = semesters.map(term => `<option value="${esc(term)}">${esc(term)}${term === d.currentSemester ? ' (Current)' : ''}</option>`).join('');
    semesterSelect.value = d.semester;
    const count = d.summary || {};
    const card = (icon, label, value, sub) => `<div class="metric-card">
      <div class="m-icon">${icon}</div><div class="m-label">${label}</div>
      <div class="m-value">${value}</div><div class="m-status" style="color:var(--text3)">${sub}</div></div>`;
    const n = x => Number.isSafeInteger(Number(x)) && Number(x) >= 0 ? Number(x) : 0;
    $('support-metrics').innerHTML = [
      card('🚨', 'High-risk students', n(count.highRiskStudents), 'Unique students in your classes'),
      card('📝', 'Pending marks', n(count.pendingMarks), 'Subject enrollments missing coursework'),
      card('📈', 'Predicted improvement', n(count.comparableStudents) ? n(count.improvingStudents) : '—',
        n(count.comparableStudents) ? 'Students with a higher saved prediction' : 'No comparable predictions yet')
    ].join('');
    renderSupportTable();
  } catch (e) {
    if (seq !== SUPPORT.seq) return;
    SUPPORT.rows = [];
    $('support-metrics').innerHTML = '';
    $('support-pager').innerHTML = '';
    $('support-table').innerHTML = `<div class="alert alert-error">⚠️ ${esc(e.message)} Please try Refresh.</div>`;
  }
}

function renderSupportTable() {
  const rows = SUPPORT.rows;
  $('support-table').innerHTML = rows.length ? `
    <table style="width:100%;min-width:1000px;border-collapse:collapse">
      <thead><tr><th>Student</th><th>Subject</th><th>Advisor</th><th>Attendance</th><th>Predicted Final</th><th>Risk &amp; Issue</th><th>Follow-up</th><th>Actions</th></tr></thead>
      <tbody>${rows.map(r => {
        const risk = r.risk ? riskBadge(r.risk) : r.pendingMarks ? '<span class="badge">Awaiting marks</span>' : '—';
        const id = Number(r.enrollmentId);
        const detail = r.department ? `<div style="font-size:0.75rem;color:var(--text3)">${esc(r.department)}</div>` : '';
        const prediction = r.predictedTotal != null ? `<strong>${fmt(r.predictedTotal)}/100</strong><div>${gradeBadge(r.predictedGrade)}</div>` : '—';
        const diagnosis = !r.pendingMarks ? `<button type="button" class="btn btn-ghost btn-sm" onclick="openSupportDiagnostic(${id})">🔍 Diagnose</button>` : '';
        const followup = r.canEdit ? `<button type="button" class="btn btn-primary btn-sm" onclick="openSupportEditor(${id})">Follow up</button>` : `<button type="button" class="btn btn-ghost btn-sm" onclick="openSupportEditor(${id})">History</button>`;
        const marks = r.canEdit && r.pendingMarks ? `<button type="button" class="btn btn-ghost btn-sm" onclick="openSupportMarks(${id})">Add marks</button>` : '';
        return `<tr>
          <td><strong>${esc(r.name)}</strong><div style="font-size:0.77rem;color:var(--text3)">${esc(r.matric)}</div>${detail}</td>
          <td><strong>${esc(r.code)}</strong><div style="font-size:0.77rem;color:var(--text3)">${esc(r.courseName)}</div></td>
          <td>${esc(r.advisorName) || '—'}</td>
          <td>${r.attendance != null ? fmt(r.attendance) + '%' : '—'}</td>
          <td>${prediction}</td>
          <td>${risk}<div style="font-size:0.78rem;margin-top:0.3rem">${esc(r.issue)}</div></td>
          <td>${supportStatusBadge(r.status)}${r.actionType ? `<div style="font-size:0.75rem;color:var(--text3)">${esc(SUPPORT_ACTION_LABELS[r.actionType] || 'Support')}</div>` : ''}</td>
          <td><div style="display:flex;gap:0.35rem;flex-wrap:wrap;min-width:115px">${diagnosis}${followup}${marks}</div></td></tr>`;
      }).join('')}</tbody>
    </table>` : emptyNote('No records match this filter. Try All students or a different search.');
  const from = SUPPORT.total ? SUPPORT.offset + 1 : 0;
  const to = Math.min(SUPPORT.total, SUPPORT.offset + SUPPORT.limit);
  $('support-pager').innerHTML = `<span>Showing ${from}–${to} of ${SUPPORT.total} subject records</span>
    <span style="display:flex;gap:0.5rem">
      <button type="button" class="btn btn-ghost btn-sm" ${SUPPORT.offset <= 0 ? 'disabled' : ''} onclick="loadSupportCentre(${Math.max(0, SUPPORT.offset - SUPPORT.limit)})">← Previous</button>
      <button type="button" class="btn btn-ghost btn-sm" ${to >= SUPPORT.total ? 'disabled' : ''} onclick="loadSupportCentre(${SUPPORT.offset + SUPPORT.limit})">Next →</button>
    </span>`;
}

function closeSupportEditor() {
  SUPPORT.selected = null;
  SUPPORT.historySeq++;
  $('support-editor').classList.add('hidden');
  $('support-form').reset();
  $('support-history').innerHTML = '';
  $('support-editor-alert').innerHTML = '';
}

function openSupportEditor(id) {
  const row = SUPPORT.rows.find(r => Number(r.enrollmentId) === Number(id));
  if (!row) return;
  SUPPORT.selected = row;
  $('support-form').reset();
  $('support-form').classList.toggle('hidden', !row.canEdit);
  $('support-editor-title').textContent = row.canEdit ? '📝 Record academic follow-up' : '📝 Previous semester follow-up history';
  $('support-selected').textContent = row.name + ' (' + row.matric + ') · ' + row.code + ' – ' + row.courseName;
  $('support-action').value = SUPPORT_ACTION_LABELS[row.actionType] ? row.actionType : 'consultation';
  $('support-status').value = row.status !== 'not_started' && SUPPORT_STATUS_LABELS[row.status] ? row.status : 'pending';
  $('support-editor-alert').innerHTML = '';
  $('support-editor').classList.remove('hidden');
  loadSupportHistory(id);
  $('support-editor').scrollIntoView({behavior:'smooth', block:'start'});
  if (row.canEdit) $('support-action').focus({preventScroll:true});
}

async function loadSupportHistory(id) {
  const seq = ++SUPPORT.historySeq;
  const el = $('support-history');
  el.textContent = 'Loading follow-up history…';
  try {
    const d = await api('lecturer_support.php?history=' + encodeURIComponent(id));
    if (seq !== SUPPORT.historySeq || !SUPPORT.selected || Number(SUPPORT.selected.enrollmentId) !== Number(id)) return;
    const history = Array.isArray(d.history) ? d.history : [];
    el.innerHTML = history.length ? history.map(h => `<div class="rec-card">
      <span class="rec-icon">📝</span><div>
        <strong>${esc(SUPPORT_ACTION_LABELS[h.action_type] || 'Academic support')}</strong> ${supportStatusBadge(h.status)}
        <div style="font-size:0.75rem;color:var(--text3)">${esc(h.created_at)}</div>
        ${h.note ? `<div style="white-space:pre-wrap;margin-top:0.25rem">${esc(h.note)}</div>` : ''}
      </div></div>`).join('') : emptyNote('No follow-up has been recorded for this subject.');
  } catch (e) {
    if (seq === SUPPORT.historySeq) el.innerHTML = `<div class="alert alert-error">${esc(e.message)}</div>`;
  }
}

async function saveSupportFollowup() {
  const row = SUPPORT.selected;
  const btn = $('support-save');
  if (!row || !row.canEdit || btn.disabled) return;
  const id = row.enrollmentId;
  btn.disabled = true;
  try {
    const d = await api('lecturer_support.php', {body:{
      action:'save', enrollmentId:id, actionType:$('support-action').value,
      status:$('support-status').value, note:$('support-note').value.trim()
    }});
    if (SUPPORT.selected && Number(SUPPORT.selected.enrollmentId) === Number(id)) {
      $('support-note').value = '';
      showAlert('support-editor-alert','success','✅ ' + esc(d.message));
      await loadSupportHistory(id);
    }
    await loadSupportCentre(SUPPORT.offset);
  } catch (e) {
    if (SUPPORT.selected && Number(SUPPORT.selected.enrollmentId) === Number(id)) {
      showAlert('support-editor-alert','error',fieldErrorsHtml(e));
    } else showAlert('support-alert','error','⚠️ ' + esc(e.message));
  } finally { btn.disabled = false; }
}

function openSupportMarks(id) {
  const row = SUPPORT.rows.find(r => Number(r.enrollmentId) === Number(id));
  if (!row || !row.canEdit) return;
  ADD.wantCourse = Number(row.courseId);
  ADD.wantEnrollment = Number(row.enrollmentId);
  showView('add');
}

function openSupportDiagnostic(id) {
  const row = SUPPORT.rows.find(r => Number(r.enrollmentId) === Number(id));
  if (!row || row.pendingMarks) return;
  goToDiagnostic(row.matric, row.enrollmentId);
}

async function rescoreAll() {
  try {
    const d = await api('rescore.php', { body: {} });
    showAlert('ov-alert', 'success', `✅ Re-scored ${d.rescored} course record(s) with model ${esc(d.modelVersion)}.`);
    renderOverview();
  } catch (e) { showAlert('ov-alert', 'error', '⚠️ ' + esc(e.message)); }
}

function goToDiagnostic(matric, enrollmentId = null) {
  DIAG.pending = matric;
  DIAG.pendingEnrollment = enrollmentId;
  showView('diagnostic');
}

// ============================================================
// SLIDERS shared by the Add form and the Diagnostic simulator
// ============================================================
function slidersHtml(prefix, onInput, twoCols) {
  const html = SCORE_KEYS.map(k => `<div>
      <label for="${prefix}-${k}">${SCORE_ICONS[k]} ${SCORE_LABELS[k]} <span style="font-weight:400;color:var(--text3)">(${SCORE_WEIGHTS[k]}% of grade)</span></label>
      <input type="range" id="${prefix}-${k}" min="0" max="100" step="0.5" value="70" oninput="updateRangeVal('${prefix}-${k}','${prefix}-${k}-v');${onInput}" />
      <div class="range-row"><span>0</span><span class="range-val" id="${prefix}-${k}-v">70</span><span>100</span></div>
    </div>`).join('');
  return html;
}
function readSliders(prefix) {
  const s = {};
  SCORE_KEYS.forEach(k => { s[k] = +$(`${prefix}-${k}`).value; });
  return s;
}
function setSliders(prefix, scores) {
  SCORE_KEYS.forEach(k => { $(`${prefix}-${k}`).value = scores[k]; updateRangeVal(`${prefix}-${k}`, `${prefix}-${k}-v`); });
}

// ============================================================
// MY COURSES  (api/lecturer_courses.php)
// ============================================================
let LC = { mine: [], catalog: [] };
async function loadMyCourses() {
  LC = await api('lecturer_courses.php');
  return LC;
}
function lecNames(c) { return c.lecturers.length ? esc(c.lecturers.join(', ')) : '<span style="color:var(--text3)">—</span>'; }

async function renderCourses() {
  try { await loadMyCourses(); } catch (e) { showAlert('crs-alert', 'error', '⚠️ ' + esc(e.message)); return; }
  renderMyCourses();
  renderCatalog();
}
function renderMyCourses() {
  const th = 'padding:0.6rem 0.75rem', td = 'padding:0.7rem 0.75rem';
  $('crs-mine').innerHTML = LC.mine.length ? `<div style="font-size:0.8rem;color:var(--text3);margin-bottom:0.6rem">${LC.mine.length} of 5 subjects assigned</div><table style="width:100%;border-collapse:collapse;font-size:0.875rem">
    <thead><tr style="border-bottom:2px solid var(--border);text-align:left;color:var(--text2)"><th style="${th}">Course</th><th style="${th}">Lecturers</th><th style="${th}">Enrolled</th><th style="${th}">Awaiting marks</th><th style="${th}"></th></tr></thead>
    <tbody>${LC.mine.map(c => `<tr style="border-bottom:1px solid var(--border)">
      <td style="${td}"><strong>${esc(c.code)}</strong> - ${esc(c.name)}</td><td style="${td}">${lecNames(c)}</td>
      <td style="${td}">${c.enrolled}</td><td style="${td}">${c.pending ? `<span class="badge" style="background:rgba(255,170,0,0.14);color:var(--yellow)">${c.pending}</span>` : '0'}</td>
      <td style="${td};text-align:right;white-space:nowrap">
        <button class="btn btn-primary btn-sm" onclick="goAddMarks(${c.id})">➕ Enter marks</button>
        <button class="btn btn-ghost btn-sm" onclick="removeCourse(${c.id})" title="Stop teaching this course">Remove</button></td></tr>`).join('')}</tbody></table>`
    : emptyNote('You have not added any course yet. Pick the courses you teach from the catalogue. Ask an academic advisor if a course is missing.');
}
function renderCatalog() {
  if (LC.mine.length >= 5) {
    $('crs-catalog').innerHTML = emptyNote('You have reached the maximum of 5 subjects. Remove a subject before adding another.');
    return;
  }
  const q = ($('crs-search').value || '').trim().toLowerCase();
  const list = LC.catalog.filter(c => !c.mine && (!q || (c.code + ' ' + c.name + ' ' + c.lecturers.join(' ')).toLowerCase().includes(q)));
  $('crs-catalog').innerHTML = list.length ? list.map(c => `<div class="rec-card" style="align-items:center"><div style="flex:1"><strong>${esc(c.code)}</strong> - ${esc(c.name)}
      <div style="font-size:0.75rem;color:var(--text3)">${c.lecturers.length ? 'Also taught by ' + esc(c.lecturers.join(', ')) : 'No lecturer yet'}</div></div>
      <button class="btn btn-primary btn-sm" onclick="addCourse(${c.id})">➕ Add to my course</button></div>`).join('')
    : emptyNote(LC.catalog.some(c => !c.mine) ? 'No course matches your search.' : 'Every course in the catalogue is already in your list.');
}
async function courseAction(body, okAlertId) {
  try {
    const d = await api('lecturer_courses.php', { body });
    showAlert('crs-alert', 'success', '✅ ' + esc(d.message));
    await renderCourses();
    refreshSummary().catch(() => {});
    return true;
  } catch (e) { showAlert('crs-alert', 'error', fieldErrorsHtml(e)); return false; }
}
const addCourse = id => courseAction({ action: 'add', courseId: id });
function removeCourse(id) {
  if (!confirm('Stop teaching this course? Students keep their enrollment and marks; other lecturers are not affected.')) return;
  courseAction({ action: 'remove', courseId: id });
}
function goAddMarks(courseId) { ADD.wantCourse = courseId; showView('add'); }

// ============================================================
// ADD STUDENT MARKS  (course first, then a student who enrolled in it)
// ============================================================
const ADD = { students: [], cur: null, wantCourse: null, wantEnrollment: null, seq: 0 };
let addSeq = 0;
const previewAdd = debounce(async () => {
  const seq = ++addSeq;
  try {
    const d = await api('predict.php', { body: { scores: readSliders('add-s') } });
    if (seq !== addSeq) return;
    const p = d.prediction;
    riskBanner($('add-banner'), 'Current outlook: ' + ({'High Risk':'Needs urgent support','Medium Risk':'Watch closely','Low Risk':'On track'}[p.risk] || p.risk), p.risk);
    $('add-conf').innerHTML = renderConfBars(p.probs);
    $('add-pred').innerHTML = predictionSummary({ predictedTotal: p.predictedTotal, predictedGrade: p.predictedGrade, final: null });
  } catch (e) { $('add-conf').innerHTML = `<div class="alert alert-error">⚠️ ${esc(e.message)}</div>`; }
}, 150);

async function renderAdd() {
  if (!$('add-s-midterm')) $('add-sliders').innerHTML = slidersHtml('add-s', 'previewAdd()');
  fillAdvisorSelect('add-advisor', '— Not assigned —');
  try { await loadMyCourses(); } catch (e) { return showAlert('add-alert', 'error', '⚠️ ' + esc(e.message)); }
  const sel = $('add-course');
  const keep = ADD.wantCourse || +sel.value;
  const keepEnrollment = ADD.wantEnrollment;
  ADD.wantCourse = null;
  ADD.wantEnrollment = null;
  const none = !LC.mine.length;
  $('add-form-body').classList.toggle('hidden', none);
  $('add-student').disabled = none;
  if (none) {
    sel.innerHTML = '<option value="">You have no courses yet</option>';
    $('add-student').innerHTML = '';
    $('add-student-hint').innerHTML = '📚 Add the courses you teach under <a href="#" onclick="showView(\'courses\');return false">My Courses</a> first.';
    $('add-roster-tbody').innerHTML = '';
    return;
  }
  sel.innerHTML = LC.mine.map(c => `<option value="${c.id}">${esc(c.code)} - ${esc(c.name)} (${c.pending} awaiting marks)</option>`).join('');
  sel.value = LC.mine.some(c => c.id === keep) ? keep : LC.mine[0].id;
  await pickAddCourse(keepEnrollment);
}
async function pickAddCourse(keepEnrollment) {
  const courseId = +$('add-course').value;
  if (!courseId) return;
  try { ADD.students = (await api('course_students.php?courseId=' + courseId)).students; }
  catch (e) { return showAlert('add-alert', 'error', '⚠️ ' + esc(e.message)); }
  $('add-roster-count').textContent = ADD.students.length;
  $('add-student-filter').value = '';
  fillStudentOptions();
  $('add-form-body').classList.toggle('hidden', !ADD.students.length);
  if (ADD.students.length) {
    const first = ADD.students.find(s => !s.hasMarks) || ADD.students[0];
    $('add-student').value = String(keepEnrollment && ADD.students.some(s => s.enrollmentId === keepEnrollment) ? keepEnrollment : first.enrollmentId);
    pickAddStudent();
  } else {
    ADD.cur = null;
    $('add-student-hint').textContent = 'Students appear here after they enroll in this course (Student > Enroll Course).';
  }
  renderAddRoster();
}
function fillStudentOptions() {
  const q = ($('add-student-filter').value || '').trim().toLowerCase();
  const sel = $('add-student');
  const keep = sel.value;
  const list = ADD.students.filter(s => !q || (s.matric + ' ' + s.name).toLowerCase().includes(q));
  const opt = s => `<option value="${s.enrollmentId}">${esc(s.matric)} - ${esc(s.name)}${s.semester !== (SPP.defaultSemester || '') ? ' (' + esc(s.semester) + ')' : ''}</option>`;
  const pending = list.filter(s => !s.hasMarks), done = list.filter(s => s.hasMarks);
  sel.innerHTML = !ADD.students.length ? '<option value="">No student has enrolled yet</option>'
    : !list.length ? '<option value="">No student matches</option>'
    : (pending.length ? `<optgroup label="⏳ Awaiting marks (${pending.length})">${pending.map(opt).join('')}</optgroup>` : '') +
      (done.length ? `<optgroup label="✓ Marks entered (${done.length})">${done.map(opt).join('')}</optgroup>` : '');
  if (list.some(s => String(s.enrollmentId) === keep)) sel.value = keep;
}
const filterAddStudents = debounce(() => { fillStudentOptions(); if ($('add-student').value) pickAddStudent(); }, 200);
function renderAddRoster() {
  $('add-roster-tbody').innerHTML = ADD.students.length ? ADD.students.slice(0, 300).map(s => `<tr style="cursor:pointer" onclick="selectAddStudent(${s.enrollmentId})">
      <td><span class="badge">${esc(s.matric)}</span></td><td>${esc(s.name)}</td>
      <td>${s.hasMarks ? '✓' : '<span style="color:var(--yellow)">⏳</span>'}</td><td>${s.risk ? riskBadge(s.risk) : '—'}</td></tr>`).join('')
    + (ADD.students.length > 300 ? `<tr><td colspan="4" style="color:var(--text3)">Showing 300 of ${ADD.students.length}. Use the dropdown to find the rest.</td></tr>` : '')
    : `<tr><td colspan="4" style="color:var(--text3);padding:1rem">No student has enrolled in this course yet.</td></tr>`;
}
function selectAddStudent(enrollmentId) { $('add-student').value = String(enrollmentId); pickAddStudent(); }
function pickAddStudent() {
  const s = ADD.students.find(x => String(x.enrollmentId) === $('add-student').value);
  ADD.cur = s || null;
  if (!s) return;
  $('add-student-hint').innerHTML = s.hasMarks ? `✓ Marks already entered for ${esc(s.name)}. Saving will <strong>update</strong> them.`
    : `⏳ ${esc(s.name)} is waiting for marks in this course.`;
  setSliders('add-s', s.scores || { midterm: 70, assignments: 70, quizzes: 70, participation: 70, projects: 70 });
  $('add-attendance').value = s.attendance ?? ''; $('add-final').value = s.final ?? '';
  $('add-studyHours').value = s.studyHours ?? ''; $('add-stress').value = s.stress ?? ''; $('add-sleep').value = s.sleep ?? '';
  $('add-advisor').value = s.advisorId || '';
  $('add-clear').classList.toggle('hidden', !s.hasMarks);
  document.querySelectorAll('.invalid').forEach(el => el.classList.remove('invalid'));
  previewAdd();
}

const ADD_FIELD_IDS = { enrollmentId: 'add-student', advisorId: 'add-advisor', attendance: 'add-attendance', final: 'add-final', studyHours: 'add-studyHours', stress: 'add-stress', sleep: 'add-sleep' };
function markInvalid(map, fields) {
  document.querySelectorAll('.invalid').forEach(el => el.classList.remove('invalid'));
  Object.keys(fields || {}).forEach(k => {
    const id = k.startsWith('scores.') ? 'add-s-' + k.slice(7) : map[k];
    if (id && $(id)) $(id).classList.add('invalid');
  });
}
async function addStudent() {
  if (!ADD.cur) return showAlert('add-alert', 'error', '⚠️ Choose a course and a student first.');
  const v = id => $(id).value.trim();
  const was = ADD.cur;
  const body = {
    enrollmentId: was.enrollmentId, advisorId: v('add-advisor'), scores: readSliders('add-s'), attendance: v('add-attendance'), final: v('add-final'),
    studyHours: v('add-studyHours'), stress: v('add-stress'), sleep: v('add-sleep')
  };
  const btn = $('add-submit');
  btn.disabled = true;
  try {
    const d = await api('save_record.php', { body });
    markInvalid(ADD_FIELD_IDS, {});
    const co = d.record && d.record.courses.find(c => c.enrollmentId === was.enrollmentId);
    showAlert('add-alert', 'success', `✅ Saved marks for ${esc(was.name)} (${esc(was.matric)}). ${co ? `Predicted: ${esc(co.risk)}, about ${fmt(co.predictedTotal)}/100 (grade ${esc(co.predictedGrade)}).` : ''}`);
    refreshSummary().catch(() => {});
    const cid = +$('add-course').value;
    await loadMyCourses().catch(() => {});
    const opts = LC.mine.map(c => `<option value="${c.id}">${esc(c.code)} - ${esc(c.name)} (${c.pending} awaiting marks)</option>`).join('');
    $('add-course').innerHTML = opts; $('add-course').value = cid;
    // move on to the next student who is still waiting, so a whole class can be entered quickly
    await pickAddCourse(was.hasMarks ? was.enrollmentId : null);
  } catch (e) {
    markInvalid(ADD_FIELD_IDS, e.fields);
    showAlert('add-alert', 'error', fieldErrorsHtml(e));
  } finally { btn.disabled = false; }
}
async function clearMarks() {
  if (!ADD.cur) return;
  if (!confirm(`Take ${ADD.cur.name}'s marks out of this course? They stay enrolled and go back to "awaiting marks".`)) return;
  try {
    await api('delete_record.php', { body: { enrollmentId: ADD.cur.enrollmentId } });
    showAlert('add-alert', 'success', `🗑️ Marks cleared for ${esc(ADD.cur.name)}.`);
    const id = ADD.cur.enrollmentId;
    await renderAdd();
    $('add-student').value = String(id); pickAddStudent();
    refreshSummary().catch(() => {});
  } catch (e) { showAlert('add-alert', 'error', '⚠️ ' + esc(e.message)); }
}

// ============================================================
// IMPORT CSV
// ============================================================
async function renderImport() {
  setDefaultSemester('imp-semester');
  try { await loadMyCourses(); } catch (e) { return showAlert('imp-alert', 'error', '⚠️ ' + esc(e.message)); }
  const keep = $('imp-course').value;
  $('imp-course').innerHTML = LC.mine.length ? LC.mine.map(c => `<option value="${c.id}">${esc(c.code)} - ${esc(c.name)}</option>`).join('')
    : '<option value="">Add a course under My Courses first</option>';
  if (keep) $('imp-course').value = keep;
}
async function importCsv() {
  const file = $('imp-file').files[0];
  if (!$('imp-course').value) return showAlert('imp-alert', 'error', '⚠️ Choose one of your courses first.');
  if (!file) return showAlert('imp-alert', 'error', '⚠️ Please choose a CSV file first.');
  const fd = new FormData();
  fd.append('file', file);
  fd.append('courseId', $('imp-course').value);
  fd.append('semester', $('imp-semester').value.trim());
  fd.append('withFinal', $('imp-final').checked ? '1' : '0');
  const btn = $('imp-submit');
  btn.disabled = true; btn.textContent = '⏳ Importing and predicting…';
  $('imp-result').innerHTML = '';
  try {
    const d = await api('import_csv.php', { form: fd });
    $('imp-result').innerHTML = `<div class="alert alert-${d.imported ? 'success' : 'warning'}">${d.imported ? '✅' : '⚠️'} Updated marks for ${d.imported} student(s)${d.skipped ? `, skipped ${d.skipped}` : ''}.</div>` +
      (d.errors && d.errors.length ? `<div class="alert alert-warning" style="display:block"><strong>Notes</strong><ul style="margin:0.3rem 0 0 1.1rem;font-weight:400">${d.errors.map(x => `<li>${esc(x)}</li>`).join('')}</ul></div>` : '') +
      `<button class="btn btn-primary btn-sm" onclick="showView('overview')">📊 View class overview</button>`;
    $('imp-file').value = '';
    refreshSummary().catch(() => {});
  } catch (e) {
    $('imp-result').innerHTML = `<div class="alert alert-error">⚠️ ${esc(e.message)}</div>`;
  } finally { btn.disabled = false; btn.textContent = '📤 Import & Predict'; }
}

// ============================================================
// DIAGNOSTIC (what-if simulator)
// ============================================================
const DIAG = { recs: [], rec: null, co: null, pending: null, pendingEnrollment: null, loadSeq: 0, seq: 0 };
const onDiagSearch = debounce(() => loadDiagStudents(), 300);

async function renderDiagnostic() {
  if (!$('diag-s-midterm')) $('diag-sliders').innerHTML = slidersHtml('diag-s', 'runDiagnostic()');
  $('diag-search').value = '';
  await loadDiagStudents();
}
async function loadDiagStudents() {
  const loadSeq = ++DIAG.loadSeq;
  const q = $('diag-search').value.trim();
  const sel = $('diag-select');
  const targetMatric = DIAG.pending ? DIAG.pending.toUpperCase() : '';
  const targetEnrollment = DIAG.pendingEnrollment;
  $('diag-alert').innerHTML = '';
  let recs = [];
  try {
    recs = (await api('records.php?limit=50' + (q ? '&q=' + encodeURIComponent(q) : ''))).records;
    if (targetMatric && !recs.some(r => r.matric === targetMatric)) {
      const one = (await api('records.php?matric=' + encodeURIComponent(targetMatric))).records;
      recs = one.concat(recs);
    }
  } catch (e) {
    if (loadSeq !== DIAG.loadSeq) return;
    showAlert('diag-alert', 'error', '⚠️ ' + esc(e.message));
  }
  if (loadSeq !== DIAG.loadSeq) return;
  DIAG.recs = recs.filter(r => r.courses.length);
  const target = targetMatric ? DIAG.recs.find(r => r.matric === targetMatric) : null;
  const targetUnavailable = targetMatric && (!target || (targetEnrollment != null && !target.courses.some(c => String(c.enrollmentId) === String(targetEnrollment))));
  if (targetUnavailable) showAlert('diag-alert', 'warning', 'The selected subject is not available for diagnosis. Choose a student and subject with recorded marks.');
  const empty = !DIAG.recs.length;
  $('diag-empty').classList.toggle('hidden', !(empty && !q));
  $('diag-content').classList.toggle('hidden', empty || targetUnavailable);
  const keep = targetMatric || (DIAG.rec ? DIAG.rec.matric : '');
  DIAG.pending = null;
  DIAG.pendingEnrollment = null;
  if (empty || targetUnavailable) {
    DIAG.rec = null;
    DIAG.co = null;
    DIAG.seq++;
    $('diag-course').innerHTML = '';
    destroyChart('radarChartLec');
    sel.innerHTML = '<option value="">' + (empty ? 'No matching student' : 'Choose a student') + '</option>';
    if (targetUnavailable && !empty) sel.innerHTML += DIAG.recs.map(r => `<option value="${esc(r.matric)}">${esc(r.matric)} – ${esc(r.name)} (${esc(r.risk || 'No data')})</option>`).join('');
    return;
  }
  sel.innerHTML = DIAG.recs.map(r => `<option value="${esc(r.matric)}">${esc(r.matric)} – ${esc(r.name)} (${esc(r.risk || 'No data')})</option>`).join('');
  sel.value = DIAG.recs.some(r => r.matric === keep) ? keep : DIAG.recs[0].matric;
  pickDiagStudent(targetEnrollment);
}
function pickDiagStudent(preferredEnrollment = null) {
  DIAG.rec = DIAG.recs.find(r => r.matric === $('diag-select').value) || null;
  if (!DIAG.rec) {
    DIAG.co = null;
    DIAG.seq++;
    $('diag-course').innerHTML = '';
    $('diag-content').classList.add('hidden');
    return;
  }
  $('diag-alert').innerHTML = '';
  $('diag-content').classList.remove('hidden');
  const cs = $('diag-course');
  cs.innerHTML = DIAG.rec.courses.map(c => `<option value="${c.enrollmentId}">${esc(c.code)} – ${esc(c.name)} (${esc(c.semester)}) · ${esc(c.risk)}</option>`).join('');
  const preferred = DIAG.rec.courses.find(c => String(c.enrollmentId) === String(preferredEnrollment));
  cs.value = (preferred || worstCourse(DIAG.rec) || DIAG.rec.courses[0]).enrollmentId;
  pickDiagCourse();
}
function pickDiagCourse() {
  if (!DIAG.rec) return;
  DIAG.co = DIAG.rec.courses.find(c => String(c.enrollmentId) === $('diag-course').value) || DIAG.rec.courses[0];
  resetDiag();
}
function resetDiag() {
  if (!DIAG.co) return;
  setSliders('diag-s', DIAG.co.scores);
  $('diag-recorded').textContent = `Recorded prediction: ${DIAG.co.risk}, about ${fmt(DIAG.co.predictedTotal)}/100`;
  runDiagnostic();
}
async function runDiagnostic() {
  if (!DIAG.rec || !DIAG.co) return;
  const seq = ++DIAG.seq;
  const scores = readSliders('diag-s');
  let p;
  try { p = (await api('predict.php', { body: { scores } })).prediction; } catch (e) {
    if (seq === DIAG.seq) $('diag-conf').innerHTML = `<div class="alert alert-error">⚠️ ${esc(e.message)}</div>`;
    return;
  }
  if (seq !== DIAG.seq) return;
  const base = DIAG.co;
  // what the card helpers expect: the course, but with the simulated marks and prediction
  const sim = { ...base, scores, risk: p.risk, probs: p.probs, predictedTotal: p.predictedTotal, predictedGrade: p.predictedGrade, drivers: p.drivers };
  riskBanner($('diag-banner'), `${DIAG.rec.name}: ${({'High Risk':'Needs urgent support','Medium Risk':'Watch closely','Low Risk':'On track'}[p.risk] || p.risk)}`, p.risk);
  $('diag-conf').innerHTML = renderConfBars(p.probs);
  $('diag-pred').innerHTML = predictionSummary(sim);
  $('diag-drivers').innerHTML = driversHtml(sim);
  renderRadar('radarChartLec', scores);
  $('lec-interventions').innerHTML = recCards(lecturerActions(sim, DIAG.rec));
  $('stu-suggestions').innerHTML = recCards(studentRecs(sim, DIAG.rec));
}

if (AUTH_OK) {
// ============================================================
// PAGE WIRING
// ============================================================
window.VIEWS = { overview: renderOverview, courses: renderCourses, add: renderAdd, import: renderImport, diagnostic: renderDiagnostic };
buildSidebar([
  { view: 'overview',   icon: '📊', label: 'Class Overview &amp; Analytics' },
  { view: 'courses',    icon: '📚', label: 'My Courses' },
  { view: 'add',        icon: '➕', label: 'Add Student Marks' },
  { view: 'import',     icon: '📤', label: 'Import CSV' },
  { view: 'diagnostic', icon: '🔍', label: 'Individual Diagnostic' }
], 'Students');
let startView = 'overview';
try { const v = sessionStorage.getItem('SPP_VIEW_lecturer'); if (v && $('view-' + v)) startView = v; } catch (e) {}
showView(startView);
}
