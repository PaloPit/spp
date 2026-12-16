// ============================================================
// ACADEMIC ADVISOR DASHBOARD  (advisor.php)
// Sees only the students assigned to this advisor. Data from api/records.php (MySQL), predictions by the trained model.
// ============================================================
const AUTH_OK = requireRole('advisor');

let ADVISEES = [];     // records, worst risk first
let SUMMARY = null;
let loadError = '';

const worstProb = r => (r.probs ? r.probs['High Risk'] : 0);
function problemCount(r) { return problemCourses(r).length; }
function findRec(m) { return ADVISEES.find(r => r.matric === m); }
function whenText(s) { const d = new Date(String(s).replace(' ', 'T')); return isNaN(d) ? esc(s) : d.toLocaleString(); }

async function loadData() {
  try {
    const [recs, sum] = await Promise.all([api('records.php'), loadSummary()]);
    ADVISEES = recs.records;
    SUMMARY = sum.summary;
    loadError = '';
  } catch (e) { loadError = e.message; }
  setSbCount(ADVISEES.length);
}

// ---------------- Overview ----------------
function renderOverview() {
  const s = SUMMARY || { total: 0, high: 0, medium: 0, low: 0 }, total = s.total;
  $('kpi-grid').innerHTML = `
    <div class="kpi-card"><div class="kpi-label">My Advisees</div><div class="kpi-value">${total}</div></div>
    <div class="kpi-card kpi-high"><div class="kpi-label">🔴 High Risk</div><div class="kpi-value">${s.high}</div><div class="kpi-sub" style="color:var(--red)">${pct(s.high, total)}% of advisees</div></div>
    <div class="kpi-card kpi-med"><div class="kpi-label">🟡 Medium Risk</div><div class="kpi-value">${s.medium}</div><div class="kpi-sub" style="color:var(--yellow)">${pct(s.medium, total)}% of advisees</div></div>
    <div class="kpi-card kpi-low"><div class="kpi-label">🟢 Low Risk</div><div class="kpi-value">${s.low}</div><div class="kpi-sub" style="color:var(--green)">${pct(s.low, total)}% of advisees</div></div>`;
  donut('advPieChart', s.high, s.medium, s.low, '60%', 12);

  const urgent = ADVISEES.filter(r => r.risk && r.risk !== 'Low Risk')
    .sort((a, b) => RISK_ORDER[a.risk] - RISK_ORDER[b.risk] || problemCount(b) - problemCount(a) || worstProb(b) - worstProb(a))
    .slice(0, 5);
  $('attention-list').innerHTML = loadError ? `<div class="alert alert-error">⚠️ ${esc(loadError)}</div>`
    : !total ? emptyNote('No students are assigned to you yet.')
    : !urgent.length ? emptyNote('🎉 All of your advisees are on track.')
    : urgent.map(r => {
        const n = problemCount(r), t = r.courses.length;
        return `<div class="attn-row">
          <div class="attn-main"><strong>${esc(r.name)}</strong>
            <span class="attn-sub">${esc(r.matric)} · ${n} of ${t} course${t === 1 ? '' : 's'} flagged</span></div>
          ${riskBadge(r.risk)}
          <button class="btn btn-ghost btn-sm" data-m="${esc(r.matric)}" onclick="openDetail(this.dataset.m)">Review</button>
        </div>`;
      }).join('');
  renderAdviseeTable();
}

let activeChips = { high: true, med: true, low: true };
function toggleChip(type) {
  activeChips[type] = !activeChips[type];
  $('chip-' + type).classList.toggle('on', activeChips[type]);
  renderAdviseeTable();
}
function clearRosterSearch() { $('roster-search').value = ''; renderAdviseeTable(); }

function renderAdviseeTable() {
  const tbody = $('roster-tbody');
  const q = $('roster-search').value.trim().toLowerCase();
  $('clear-search').classList.toggle('hidden', !q);
  if (!ADVISEES.length) {
    tbody.innerHTML = `<tr><td colspan="7" style="text-align:center;padding:2.5rem 1rem;color:var(--text3)">
      <div style="font-size:2.2rem;margin-bottom:0.5rem">📂</div>
      <div style="font-weight:700;color:var(--text)">No advisees assigned yet</div></td></tr>`;
    return;
  }
  const rows = ADVISEES.filter(r => {
    if (r.risk === 'High Risk'   && !activeChips.high) return false;
    if (r.risk === 'Medium Risk' && !activeChips.med)  return false;
    if (r.risk === 'Low Risk'    && !activeChips.low)  return false;
    if (!q) return true;
    return [r.matric, r.name, r.department].some(v => (v || '').toLowerCase().includes(q)) ||
           r.courses.some(c => (c.code + ' ' + c.name + ' ' + (c.lecturer || '')).toLowerCase().includes(q));
  });
  if (!rows.length) {
    tbody.innerHTML = `<tr><td colspan="7" style="text-align:center;padding:2.5rem 1rem;color:var(--text3)">
      <div style="font-size:1.8rem;margin-bottom:0.5rem">🔍</div>
      <div style="font-weight:600;color:var(--text2)">No advisees found</div>
      <div style="font-size:0.8rem">Try another keyword or switch the risk filters back on.</div></td></tr>`;
    return;
  }
  tbody.innerHTML = rows.map(r => `<tr>
      <td><span class="badge">${esc(r.matric)}</span></td>
      <td><strong>${esc(r.name)}</strong></td>
      <td>${r.attendance != null ? fmt(r.attendance) + '%' : '—'}</td>
      <td>${r.predictedTotal != null ? fmt(r.predictedTotal) + ' ' + gradeBadge(r.predictedGrade) : '—'}</td>
      <td>${problemCount(r)} / ${r.courses.length}</td>
      <td>${riskBadge(r.risk)}</td>
      <td><button class="btn btn-ghost btn-sm" data-m="${esc(r.matric)}" onclick="openDetail(this.dataset.m)">🔍 View</button></td>
    </tr>`).join('');
}

// ---------------- Detail ----------------
function openDetail(matric) {
  showView('detail');
  $('detail-select').value = matric;
  renderDetail();
}
function renderDetail() {
  const sel = $('detail-select');
  const cur = sel.value;
  const rs = ADVISEES.slice().sort((a, b) => a.name.localeCompare(b.name));
  sel.innerHTML = rs.map(r => `<option value="${esc(r.matric)}">${esc(r.matric)} – ${esc(r.name)} (${r.risk || 'No data'})</option>`).join('');
  $('detail-empty').classList.toggle('hidden', rs.length > 0);
  $('detail-content').classList.toggle('hidden', rs.length === 0);
  if (!rs.length) { sel.innerHTML = '<option value="">No advisees</option>'; destroyChart('radarChartAdv'); return; }
  sel.value = rs.some(r => r.matric === cur) ? cur : rs[0].matric;

  const r = findRec(sel.value);
  riskBanner($('detail-banner'), `${r.name}: ${({'High Risk':'Needs urgent support','Medium Risk':'Watch closely','Low Risk':'On track'}[r.risk] || r.risk || 'No data')}`, r.risk);
  const cs = $('detail-course');
  const w = worstCourse(r);
  cs.innerHTML = r.courses.map(c => `<option value="${c.enrollmentId}">${esc(c.code)} – ${esc(c.name)} (${c.risk})</option>`).join('') || '<option value="">No courses</option>';
  if (w) cs.value = w.enrollmentId;
  $('detail-subjects').innerHTML = courseTable(r);
  $('detail-actions').innerHTML = recCards(advisorActions(r));
  renderNotes(r.notes);
  $('note-status').textContent = '';
  renderDetailCourse();
}
function renderDetailCourse() {
  const r = findRec($('detail-select').value);
  const co = r && r.courses.find(c => String(c.enrollmentId) === $('detail-course').value);
  if (!co) {
    $('detail-metrics').innerHTML = emptyNote('No course marks have been entered yet.');
    $('detail-conf').innerHTML = ''; $('detail-pred').innerHTML = ''; $('detail-drivers').innerHTML = '';
    destroyChart('radarChartAdv');
    return;
  }
  $('detail-metrics').innerHTML = metricCards(co);
  renderRadar('radarChartAdv', co.scores);
  $('detail-conf').innerHTML = renderConfBars(co.probs);
  $('detail-pred').innerHTML = predictionSummary(co);
  $('detail-drivers').innerHTML = driversHtml(co);
}
function renderNotes(notes) {
  $('note-history').innerHTML = !notes || !notes.length ? emptyNote('No advising notes yet.')
    : notes.map(n => `<div class="rec-card"><span class="rec-icon">📝</span><div>
        <div style="font-size:0.75rem;color:var(--text3);margin-bottom:0.2rem">${esc(n.by || 'Advisor')} · ${whenText(n.when)}</div>
        <div style="white-space:pre-wrap">${esc(n.text)}</div></div></div>`).join('');
}
// Advisor-level actions: different from lecturer interventions (those are per-course teaching help)
function advisorActions(r) {
  const a = [];
  const probs = problemCourses(r);
  if (r.risk === 'High Risk') a.push(['🚨', 'Meet this week', 'Book a one-to-one meeting within 7 days and agree on a written recovery plan with the student.']);
  else if (r.risk === 'Medium Risk') a.push(['📅', 'Schedule a check-in', 'Meet within two weeks to review progress before the final exam.']);
  if (probs.length) {
    const lecs = [...new Set(probs.map(c => c.lecturer).filter(Boolean))];
    a.push(['👨‍🏫', 'Coordinate with lecturers', `${probs.length} course(s) flagged. Contact ${lecs.map(esc).join(' &amp; ') || 'the course lecturers'} to agree on one shared support plan.`]);
  }
  const w = worstCourse(r);
  if (w) {
    const weakest = SCORE_KEYS.slice().sort((x, y) => w.scores[x] - w.scores[y])[0];
    if (w.scores[weakest] < PASS_BAR) a.push([SCORE_ICONS[weakest], `Focus on ${SCORE_LABELS[weakest]}`, `The weakest assessment in ${esc(w.code)} is ${SCORE_LABELS[weakest].toLowerCase()} at ${fmt(w.scores[weakest])}% (worth ${SCORE_WEIGHTS[weakest]}% of the grade). Help the student plan how to lift it.`]);
  }
  if (r.courses.some(c => c.attendance != null && c.attendance < ATT_BAR)) a.push(['🚑', 'Ask about circumstances', `Attendance is under ${ATT_BAR}% in some courses. Find out whether health, transport or personal reasons are involved and refer to student support if needed.`]);
  wellbeingNotes(r).forEach(n => a.push(['💬', 'Wellbeing conversation', n + '. Ask how the student is coping and refer to student services if needed.']));
  a.push(['ℹ️', 'About the prediction', 'Risk levels are model estimates from the assessments so far (the final exam is not yet known), not certainties. Use them to prioritise conversations.']);
  return a;
}
async function saveAdvisorNote() {
  const m = $('detail-select').value;
  const text = $('advisor-note').value.trim();
  if (!m || !findRec(m)) return;
  if (!text) { $('note-status').textContent = '⚠️ Please write a note first.'; return; }
  try {
    const d = await api('advisor_note.php', { body: { matric: m, note: text } });
    findRec(m).notes = d.notes;
    renderNotes(d.notes);
    $('advisor-note').value = '';
    $('note-status').textContent = '✅ Saved just now';
  } catch (e) { $('note-status').textContent = '⚠️ ' + e.message; }
}

// ---------------- Add New Course ----------------
async function createAdvisorCourse() {
  const btn = $('adv-course-create-btn');
  if (btn.disabled) return;
  btn.disabled = true;
  try {
    const d = await api('advisor_courses.php', { body: {
      action: 'create',
      code: $('adv-course-code').value.trim(),
      name: $('adv-course-name').value.trim()
    } });
    $('adv-course-form').reset();
    showAlert('adv-course-alert', 'success', '✅ ' + esc(d.message));
  } catch (e) {
    showAlert('adv-course-alert', 'error', '⚠️ ' + esc(e.message));
  } finally {
    btn.disabled = false;
  }
}


// ---------------- Staff Invitations ----------------
function clearStaffInvitation() {
  $('staff-invite-code').value = '';
  $('staff-invite-recipient').textContent = '';
  $('staff-invite-copy-status').textContent = '';
  $('staff-invite-result').classList.add('hidden');
}
function renderStaffInvitations() {
  clearStaffInvitation();
  $('staff-invite-password').value = '';
  $('staff-invite-alert').innerHTML = '';
  loadStaffInvitations();
}
function invitationDate(epoch) {
  return new Date(Number(epoch) * 1000).toLocaleString();
}
function staffInviteRole(role) {
  return role === 'advisor' ? 'Academic Advisor' : 'Lecturer';
}
let staffInviteListRequest = 0;
async function loadStaffInvitations() {
  const req = ++staffInviteListRequest;
  const wrap = $('staff-invite-history');
  wrap.textContent = 'Loading invitations…';
  try {
    const d = await api('staff_invitations.php');
    if (req !== staffInviteListRequest) return;
    const rows = Array.isArray(d.invitations) ? d.invitations : [];
    if (!rows.length) { wrap.innerHTML = emptyNote('No invitations created yet.'); return; }
    const body = rows.map(r => {
      const active = r.status === 'Active';
      const id = Number(r.id);
      const color = active ? 'var(--green)' : 'var(--text3)';
      const action = active && Number.isSafeInteger(id) && id > 0
        ? `<button type="button" class="btn btn-danger btn-sm" onclick="revokeStaffInvitation(${id},this)">Revoke</button>`
        : '—';
      return `<tr><td>${esc(r.staff_id)}</td><td>${esc(r.email)}</td><td>${esc(staffInviteRole(r.role))}</td>
        <td>${esc(invitationDate(r.created_at))}</td><td>${esc(invitationDate(r.expires_at))}</td>
        <td><span class="badge" style="color:${color}">${esc(r.status)}</span></td><td>${action}</td></tr>`;
    }).join('');
    wrap.innerHTML = '<table><thead><tr><th>Staff ID</th><th>Email</th><th>Role</th><th>Created</th><th>Expires</th><th>Status</th><th>Action</th></tr></thead><tbody>' + body + '</tbody></table>';
  } catch (e) {
    if (req === staffInviteListRequest) wrap.textContent = e.message;
  }
}
async function createStaffInvitation() {
  const btn = $('staff-invite-create-btn');
  if (btn.disabled) return;
  btn.disabled = true;
  clearStaffInvitation();
  const password = $('staff-invite-password').value;
  $('staff-invite-password').value = '';
  try {
    const d = await api('staff_invitations.php', { body: {
      action: 'create', role: $('staff-invite-role').value,
      staff_id: $('staff-invite-id').value.trim(),
      email: $('staff-invite-email').value.trim(), password
    } });
    $('staff-invite-form').reset();
    $('staff-invite-code').value = d.code;
    $('staff-invite-recipient').textContent = d.staffId + ' · ' + d.email + ' · ' + staffInviteRole(d.role);
    $('staff-invite-result').classList.remove('hidden');
    $('staff-invite-alert').innerHTML = '';
    loadStaffInvitations();
  } catch (e) {
    showAlert('staff-invite-alert', 'error', '⚠️ ' + esc(e.message));
  } finally { btn.disabled = false; }
}
async function copyStaffInvitation() {
  const input = $('staff-invite-code');
  if (!input.value) return;
  try {
    await navigator.clipboard.writeText(input.value);
    $('staff-invite-copy-status').textContent = 'Copied. Share privately with the intended staff member.';
  } catch (e) {
    input.focus();
    input.select();
    $('staff-invite-copy-status').textContent = 'Select and copy the code manually.';
  }
}
async function revokeStaffInvitation(id, btn) {
  if (!confirm('Revoke this invitation? It cannot be used to register afterwards.')) return;
  btn.disabled = true;
  try {
    await api('staff_invitations.php', { body: { action: 'revoke', id } });
    clearStaffInvitation();
    showAlert('staff-invite-alert', 'success', '✅ Invitation revoked.');
    await loadStaffInvitations();
  } catch (e) {
    btn.disabled = false;
    showAlert('staff-invite-alert', 'error', '⚠️ ' + esc(e.message));
  }
}

if (AUTH_OK) {
// ---------------- Page wiring ----------------
window.VIEWS = { overview: () => { clearStaffInvitation(); renderOverview(); }, detail: () => { clearStaffInvitation(); renderDetail(); },
  'add-course': clearStaffInvitation, 'staff-invitations': renderStaffInvitations };
buildSidebar([
  { view: 'overview', icon: '📊', label: 'Advisee Overview' },
  { view: 'detail',   icon: '🔍', label: 'Advisee Detail' },
  { view: 'add-course', icon: '📚', label: 'Add New Course' },
  { view: 'staff-invitations', icon: '🔑', label: 'Staff Invitations' }
], 'Advisees');
let startView = 'overview';
try { const v = sessionStorage.getItem('SPP_VIEW_advisor'); if (v && $('view-' + v)) startView = v; } catch (e) {}
loadData().then(() => showView(startView));
}
