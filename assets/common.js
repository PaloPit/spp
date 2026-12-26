// ============================================================
// STUDENT PERFORMANCE PREDICTION SYSTEM  ·  shared module
// Loaded by every dashboard page: session, API client, charts, ML-aware helpers.
// All data now comes from MySQL through api/*.php; predictions are made by the trained model on the server.
// ============================================================
const SPP = window.SPP_SESSION || {};
const HOME = { lecturer: 'lecturer.php', student: 'student.php', advisor: 'advisor.php', admin: 'admin.php' };
const ROLE_BADGE = { lecturer: '👨‍🏫 Lecturer', student: '🎓 Student', advisor: '🧑‍💼 Academic Advisor', admin: '🛡️ Admin' };
const RISK_ICON = { 'High Risk': '🔴', 'Medium Risk': '🟡', 'Low Risk': '🟢' };
const RISK_CLS = { 'High Risk': 'high', 'Medium Risk': 'med', 'Low Risk': 'low' };
const RISK_ORDER = { 'High Risk': 0, 'Medium Risk': 1, 'Low Risk': 2 };

// The five assessments the model uses (known before the final exam) and their weight in the final grade.
const SCORE_KEYS = ['midterm', 'assignments', 'quizzes', 'participation', 'projects'];
const SCORE_LABELS = { midterm: 'Midterm', assignments: 'Assignments', quizzes: 'Quizzes', participation: 'Participation', projects: 'Projects' };
const SCORE_ICONS = { midterm: '📝', assignments: '📑', quizzes: '❓', participation: '🙋', projects: '🛠️' };
const SCORE_WEIGHTS = { midterm: 15, assignments: 15, quizzes: 10, participation: 5, projects: 30 };   // final exam = 25
const PASS_BAR = 60;     // an assessment below this is flagged
const ATT_BAR = 75;      // university attendance requirement

// ---------- tiny helpers ----------
function $(id) { return document.getElementById(id); }
function esc(s) {
  return String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}
function fmt(n) { return n == null ? '—' : String(+Number(n).toFixed(1)); }
function debounce(fn, ms) { let t; return (...a) => { clearTimeout(t); t = setTimeout(() => fn(...a), ms); }; }


// Standard list pagination: filter the complete list first, then show 20 rows.
const SPP_PAGE_SIZE = 20;
function sppPage(rows, requested = 1) {
  const total = rows.length;
  const pages = Math.max(1, Math.ceil(total / SPP_PAGE_SIZE));
  const page = Math.max(1, Math.min(pages, Math.floor(Number(requested) || 1)));
  const offset = (page - 1) * SPP_PAGE_SIZE;
  return { rows: rows.slice(offset, offset + SPP_PAGE_SIZE), total, pages, page,
    start: total ? offset + 1 : 0, end: Math.min(total, offset + SPP_PAGE_SIZE) };
}
// Place the pager outside a table's scroll container. Only the controls
// disappear on a single page; the count stays visible for nonempty lists.
function sppPager(anchorId, info, onPage, noun = 'records') {
  const element = $(anchorId);
  if (!element) return;
  const anchor = element.tagName === 'TBODY' ? (element.closest('.table-wrap') || element.closest('table')) : element;
  if (!anchor) return;
  const id = anchorId + '-page-controls';
  let pager = $(id);
  if (!pager) {
    pager = document.createElement('div');
    pager.id = id;
    pager.className = 'record-pager';
    anchor.insertAdjacentElement('afterend', pager);
  }
  pager.replaceChildren();
  pager.hidden = !info.total;
  if (!info.total) return;
  const status = document.createElement('span');
  status.setAttribute('aria-live', 'polite');
  status.textContent = 'Showing ' + info.start + '–' + info.end + ' of ' + info.total + ' ' + noun;
  pager.append(status);
  if (info.pages <= 1) return;
  const controls = document.createElement('span');
  controls.className = 'record-pager-buttons';
  [['← Previous', info.page - 1, info.page === 1], ['Next →', info.page + 1, info.page === info.pages]].forEach(([label, page, disabled]) => {
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'btn btn-ghost btn-sm';
    button.textContent = label;
    button.disabled = disabled;
    button.addEventListener('click', () => onPage(page));
    controls.append(button);
  });
  pager.append(controls);
}
function sppClearPager(anchorId) {
  const pager = $(anchorId + '-page-controls');
  if (pager) { pager.replaceChildren(); pager.hidden = true; }
}

// ============================================================
// SESSION  (owned by PHP: login.php / logout.php; the page receives it as window.SPP_SESSION)
// ============================================================
let session = { loggedIn: !!SPP.loggedIn, role: SPP.role || null, username: SPP.username || null };
function doLogout() {
  try { Object.keys(HOME).forEach(r => sessionStorage.removeItem('SPP_VIEW_' + r)); } catch (e) {}
  const f = document.createElement('form');
  f.method = 'post'; f.action = 'logout.php';
  f.innerHTML = '<input type="hidden" name="csrf" value="' + esc(SPP.csrf || '') + '">';
  document.body.appendChild(f);
  f.submit();
}
// PHP has already checked login + role before sending the page; this just confirms the session object is present.
function requireRole(role) { return session.loggedIn && session.role === role; }

// ============================================================
// API CLIENT  (JSON in/out, CSRF header, friendly errors)
// api('records.php?q=ali')  ·  api('save_record.php', { body: {...} })  ·  api('import_csv.php', { form: FormData })
// ============================================================
async function api(path, opts = {}) {
  const init = { method: opts.method || ((opts.body || opts.form) ? 'POST' : 'GET'), credentials: 'same-origin',
                 headers: { 'X-CSRF-Token': SPP.csrf || '', 'Accept': 'application/json' } };
  if (opts.body) {
    init.headers['Content-Type'] = 'application/json';
    const payload = Object.assign({}, opts.body);
    if (!payload.csrf && SPP.csrf) payload.csrf = SPP.csrf;
    init.body = JSON.stringify(payload);
  }
  if (opts.form) {
    if (opts.form instanceof FormData && SPP.csrf && !opts.form.has('csrf')) {
      opts.form.append('csrf', SPP.csrf);
    }
    init.body = opts.form;
  }
  let res, data = null;
  try {
    res = await fetch('api/' + path, init);
  } catch (e) {
    console.error('Fetch failed for api/' + path, e);
    throw new Error('Cannot reach the server. Check your connection.');
  }
  try { data = await res.json(); } catch (e) {}
  if (res.status === 401) { location.href = 'index.php'; throw new Error('Session expired'); }
  if (!res.ok || !data || data.ok === false) {
    const err = new Error((data && data.error) || 'Request failed (' + res.status + ')');
    err.fields = (data && data.fields) || {};
    throw err;
  }
  return data;
}

// Model description + evaluation, cached for the page (cohort means for charts, accuracy for notes).
let MODEL = null;
async function loadSummary() {
  const d = await api('summary.php');
  MODEL = d.model;
  const pill = $('sb-model-name');
  if (pill) pill.textContent = shortModelName(MODEL);
  return d;
}
function shortModelName(m) { return /logistic/i.test(m.algorithm) ? 'Logistic Regression' : m.algorithm.split('+')[0].replace(/\s*\(.*?\)/, '').trim(); }
function cohortMean(key) { return (MODEL && MODEL.cohortMeans && MODEL.cohortMeans[key]) != null ? MODEL.cohortMeans[key] : 70; }
function typicalError() { return MODEL && MODEL.metrics && MODEL.metrics.score_regression ? MODEL.metrics.score_regression.mae : null; }

// ============================================================
// SIDEBAR (+ compact top bar on small screens)
// items: [{ view, icon, label }]  or  [{ href, icon, label }]     countLabel: text for the stat pill (value via setSbCount)
// ============================================================
const ON_PROFILE = /profile\.php$/.test(location.pathname);
function buildSidebar(items, countLabel) {
  // A regular link keeps the Academic Centre independent of dashboard view routing.
  const academicUrl = 'academic.php?view=' + (session.role === 'admin' ? 'semesters' : 'history');
  items = [...items, {
    view: 'academic-centre', href: academicUrl, icon: '📚', label: 'Academic Centre',
    onclick: "location.href='" + academicUrl + "'"
  }];
  const idLine = session.role === 'student' ? 'Matric: ' + SPP.username : SPP.username;
  $('sidebar').innerHTML = `
    <div class="sidebar-logo"><span style="font-size:1.6rem">🎓</span><span class="logo-text">Student Performance Prediction</span></div>
    <div class="sidebar-user">
      <div class="user-name">${esc(SPP.name)}</div>
      <div class="user-role">${esc(idLine)}</div>
      <span class="user-badge">${ROLE_BADGE[session.role]}</span>
    </div>
    <div class="nav-label">Navigation</div>
    <div id="nav-menu">${items.map(i => {
      if (i.href) return `<a class="nav-item" href="${i.href}"><span class="nav-icon">${i.icon}</span>${i.label}</a>`;
      if (i.onclick) return `<button class="nav-item" id="nav-${i.view || 'btn'}" onclick="${i.onclick}"><span class="nav-icon">${i.icon}</span>${i.label}</button>`;
      return `<button class="nav-item" id="nav-${i.view}" onclick="showView('${i.view}')"><span class="nav-icon">${i.icon}</span>${i.label}</button>`;
    }).join('')}</div>
    <div class="nav-label" style="margin-top:1rem">Account</div>
    <a class="nav-item" href="my_profile.php"><span class="nav-icon">👤</span>My Profile</a>
    <div class="sidebar-stats">
      ${session.role !== 'admin' ? `<div class="stat-pill"><span>AI Model</span><span id="sb-model-name">Random Forest</span></div>
      <div class="stat-pill"><span>${countLabel}</span><span id="sb-student-count">—</span></div>` : ''}
      <div style="margin-top:0.75rem"><button class="btn btn-danger btn-w100 btn-sm" onclick="doLogout()">🚪 Logout</button></div>
    </div>`;
  // The sidebar is hidden on phones, so give them a slim bar with the same actions.
  const bar = document.createElement('div');
  bar.className = 'mobile-bar';
  bar.innerHTML = `<span class="mb-title">🎓 ${esc(SPP.name)}</span>
    <span class="mb-nav">${items.length > 1 ? items.map(i => {
      if (i.onclick) return `<button class="mb-btn" id="mnav-${i.view || 'btn'}" onclick="${i.onclick}" title="${esc(i.label)}">${i.icon}</button>`;
      return `<button class="mb-btn" id="mnav-${i.view}" onclick="showView('${i.view}')" title="${esc(i.label)}">${i.icon}</button>`;
    }).join('') : ''}<a class="mb-btn" href="my_profile.php" title="My profile" aria-label="My profile">👤</a></span>
    <button class="mb-btn mb-out" onclick="doLogout()">🚪</button>`;
  document.body.prepend(bar);
}
function setSbCount(v) { const el = $('sb-student-count'); if (el) el.textContent = v; }

// ============================================================
// VIEW ROUTING (within a page)  ·  page sets window.VIEWS = { name: renderFn }
// ============================================================
function showView(name) {
  document.querySelectorAll('.view').forEach(v => v.classList.remove('active'));
  document.querySelectorAll('.nav-item, .mb-btn').forEach(b => b.classList.remove('active'));
  const v = $('view-' + name);
  if (!v) return;
  v.classList.add('active');
  [$('nav-' + name), $('mnav-' + name)].forEach(b => b && b.classList.add('active'));
  window.scrollTo(0, 0);
  try { sessionStorage.setItem('SPP_VIEW_' + session.role, name); } catch (e) {}
  if (window.VIEWS && window.VIEWS[name]) window.VIEWS[name]();
}

// ============================================================
// CHART CONTROLLERS
// ============================================================
const chartInstances = {};
function destroyChart(id) { if (chartInstances[id]) { chartInstances[id].destroy(); delete chartInstances[id]; } }
function donut(canvasId, high, med, low, cutout, fontSize) {
  destroyChart(canvasId);
  if (typeof Chart === 'undefined') return;
  const total = high + med + low;
  chartInstances[canvasId] = new Chart($(canvasId), {
    type: 'doughnut',
    data: {
      labels: total === 0 ? ['No records yet'] : ['High Risk', 'Medium Risk', 'Low Risk'],
      datasets: [{ data: total === 0 ? [1] : [high, med, low], backgroundColor: total === 0 ? ['#eef0fb'] : ['#ef553b', '#fecb52', '#00cc96'], borderWidth: 0, hoverOffset: total === 0 ? 0 : 6 }]
    },
    options: { responsive: true, maintainAspectRatio: false, cutout: cutout || '60%', plugins: { legend: { labels: { color: '#4a5080', font: { family: 'Inter', size: fontSize || 12 } } } } }
  });
}
// scores: { midterm, assignments, ... } (0-100). The dashed line is the cohort average the model was trained on.
function renderRadar(canvasId, scores) {
  destroyChart(canvasId);
  if (typeof Chart === 'undefined') return;
  chartInstances[canvasId] = new Chart($(canvasId), {
    type: 'radar',
    data: {
      labels: SCORE_KEYS.map(k => SCORE_LABELS[k]),
      datasets: [
        { label: 'Student', data: SCORE_KEYS.map(k => scores[k]), fill: true, backgroundColor: 'rgba(90,111,214,0.15)', borderColor: '#5a6fd6', pointBackgroundColor: '#5a6fd6', borderWidth: 2, pointRadius: 4 },
        { label: 'Cohort average', data: SCORE_KEYS.map(k => cohortMean(k)), fill: false, borderColor: '#00a876', borderWidth: 1.5, borderDash: [5, 5], pointRadius: 0 }
      ]
    },
    options: {
      responsive: true, maintainAspectRatio: false,
      plugins: { legend: { labels: { color: '#4a5080', font: { family: 'Inter', size: 11 } } } },
      scales: { r: { min: 0, max: 100, ticks: { color: '#8890b8', backdropColor: 'transparent', font: { family: 'Inter', size: 10 } }, grid: { color: 'rgba(90,111,214,0.1)' }, pointLabels: { color: '#4a5080', font: { family: 'Inter', size: 11 } } } }
    }
  });
}
function renderConfBars(probs) {
  const order = ['High Risk', 'Medium Risk', 'Low Risk'];
  const barCls = { 'High Risk': 'bar-high', 'Medium Risk': 'bar-med', 'Low Risk': 'bar-low' };
  const labels = {
    'High Risk': 'May finish with D/F',
    'Medium Risk': 'May finish with C',
    'Low Risk': 'May finish with A/B'
  };
  return order.map(k => {
    const pv = probs && probs[k] != null ? (probs[k] * 100).toFixed(1) : '0.0';
    return `<div class="conf-row"><span class="conf-label">${labels[k]}</span><div class="conf-bar-wrap"><div class="conf-bar ${barCls[k]}" style="width:${pv}%"></div></div><span class="conf-pct">${pv}%</span></div>`;
  }).join('') + `<div class="confidence-note">These are model estimates based on the marks entered so far — not guaranteed results. The largest percentage is the model's current best estimate.</div>`;
}

// ============================================================
// MISC FORMATTERS
// ============================================================
function showAlert(elId, type, msg) {
  const el = $(elId);
  el.innerHTML = `<div class="alert alert-${type}">${msg}</div>`;
  clearTimeout(el._t);
  el._t = setTimeout(() => { el.innerHTML = ''; }, type === 'error' ? 8000 : 4500);
}
function pct(n, t) { return t ? (n / t * 100).toFixed(1) : '0.0'; }
function updateRangeVal(sid, vid) { $(vid).textContent = $(sid).value; }
function riskBadge(risk) {
  if (!risk) return '<span class="risk-badge" style="background:var(--bg3);color:var(--text3)">No data</span>';
  const cls = { 'High Risk': 'risk-high', 'Medium Risk': 'risk-med', 'Low Risk': 'risk-low' };
  return `<span class="risk-badge ${cls[risk]}">${RISK_ICON[risk]} ${risk}</span>`;
}
function riskBanner(el, text, risk) {
  el.className = 'risk-banner ' + (risk ? RISK_CLS[risk] : 'low');
  el.textContent = (risk ? RISK_ICON[risk] + ' ' : 'ℹ️ ') + text;
}
function gradeBadge(g) { return g ? `<span class="badge" style="font-size:0.78rem">Grade ${esc(g)}</span>` : ''; }
function emptyNote(text) { return `<div style="color:var(--text3);font-size:0.85rem;padding:0.5rem 0">${text}</div>`; }
function recCards(list) {
  return list.map(([ic, ti, de]) => `<div class="rec-card"><span class="rec-icon">${ic}</span><div><strong>${ti}:</strong> ${de}</div></div>`).join('');
}
function metricCard(icon, label, value, isGood) {
  return `<div class="metric-card"><div class="m-icon">${icon}</div><div class="m-label">${label}</div><div class="m-value">${value}</div><div class="m-status ${isGood ? 'm-good' : 'm-bad'}">${isGood ? '✓ Good' : '⚠ Low'}</div></div>`;
}
// The five model inputs + attendance for one course.
function metricCards(co) {
  const cards = SCORE_KEYS.map(k => metricCard(SCORE_ICONS[k], `${SCORE_LABELS[k]} (${SCORE_WEIGHTS[k]}%)`, fmt(co.scores[k]) + '%', co.scores[k] >= PASS_BAR));
  if (co.attendance != null) cards.push(metricCard('📅', 'Attendance', fmt(co.attendance) + '%', co.attendance >= ATT_BAR));
  return cards.join('');
}

// ============================================================
// COURSE / RECORD HELPERS   (record shape: see api/records.php)
// ============================================================
function problemCourses(rec) { return rec.courses.filter(isProblematic); }
function isProblematic(co) { return co.risk !== 'Low Risk'; }
function courseStatusBadge(co) {
  return isProblematic(co)
    ? `<span style="background:rgba(239,85,59,0.12);color:var(--red);padding:0.25rem 0.6rem;border-radius:999px;font-weight:600;font-size:0.78rem;white-space:nowrap">⚠️ Problematic</span>`
    : `<span style="background:rgba(0,204,150,0.12);color:var(--green);padding:0.25rem 0.6rem;border-radius:999px;font-weight:600;font-size:0.78rem;white-space:nowrap">✓ On Track</span>`;
}
// The course that decides the overall risk (worst risk, then highest P(High)).
function worstCourse(rec) {
  return rec.courses.slice().sort((a, b) => RISK_ORDER[a.risk] - RISK_ORDER[b.risk] || b.probs['High Risk'] - a.probs['High Risk'])[0] || null;
}
// Assessments below the benchmark + attendance below the university requirement (rule-based, from the marks themselves).
function courseIssues(co) {
  const out = [];
  SCORE_KEYS.forEach(k => {
    if (co.scores[k] < PASS_BAR) out.push(`${SCORE_LABELS[k]} is ${fmt(co.scores[k])}% (below ${PASS_BAR}%; worth ${SCORE_WEIGHTS[k]}% of the final grade)`);
  });
  if (co.attendance != null && co.attendance < ATT_BAR) out.push(`Attendance is ${fmt(co.attendance)}% (below the university ${ATT_BAR}% requirement 🚨)`);
  return out;
}
// Wellbeing context. Not used by the model (it showed no predictive value in the training data) but still worth a conversation.
function wellbeingNotes(rec) {
  const n = [];
  if (rec.stress != null && rec.stress >= 8) n.push(`Reported stress is ${rec.stress}/10`);
  if (rec.sleep != null && rec.sleep < 6) n.push(`Sleeps only ${fmt(rec.sleep)} h per night`);
  return n;
}
// "Why this prediction?" - the model's strongest factors for this student.
function driversHtml(co) {
  const d = co.drivers || [];
  const up = d.filter(x => x.push > 0.15).slice(0, 3);
  const down = d.filter(x => x.push < -0.15).slice(-2).reverse();
  if (!up.length && !down.length) return emptyNote('Every assessment is close to the cohort average, so none stands out.');
  const row = (x, raising) => `<div class="rec-card"><span class="rec-icon">${raising ? '📉' : '📈'}</span><div><strong>${esc(x.label)}</strong> ${fmt(x.value)}% vs cohort average ${fmt(x.cohortMean)}% — ${raising ? 'pushes the risk <strong>up</strong>' : 'helps keep the risk <strong>down</strong>'}</div></div>`;
  return up.map(x => row(x, true)).join('') + down.map(x => row(x, false)).join('');
}
// Predicted final mark (the final exam is unknown at prediction time) and, once entered, the actual result.
function predictionSummary(co) {
  const err = typicalError();
  let h = `<div class="rec-card"><span class="rec-icon">🎯</span><div><strong>Predicted final mark:</strong> about ${fmt(co.predictedTotal)} / 100 (grade ${esc(co.predictedGrade)})${err != null ? `, typically within ±${fmt(err)} marks` : ''}. The final exam (25% of the grade) is not known yet.</div></div>`;
  if (co.final != null) h += `<div class="rec-card"><span class="rec-icon">🏁</span><div><strong>Final result:</strong> exam ${fmt(co.final)}% → total ${fmt(co.actualTotal)} / 100 (grade ${esc(co.actualGrade)}).</div></div>`;
  return h;
}

// Per-course table used by the student, advisor and lecturer pages.
// opts.action(co) -> html for an extra last column (optional)
function courseTable(rec, opts = {}) {
  const th = 'padding:0.6rem 0.75rem';
  const td = 'padding:0.75rem';
  if (!rec.courses.length) return emptyNote('No course marks have been entered yet.');
  return `<table style="width:100%;border-collapse:collapse;font-size:0.875rem">
    <thead><tr style="border-bottom:2px solid var(--border);text-align:left;color:var(--text2)">
      <th style="${th}">Course</th><th style="${th}">Lecturer</th><th style="${th}">Attendance</th><th style="${th}">Predicted final</th>
      <th style="${th}">Risk Level</th><th style="${th}">Diagnosis</th><th style="${th}">What needs attention</th>${opts.action ? `<th style="${th}">Action</th>` : ''}
    </tr></thead><tbody>${rec.courses.map(co => {
      const issues = courseIssues(co);
      return `<tr style="border-bottom:1px solid var(--border);vertical-align:top">
        <td style="${td}"><strong>${esc(co.code)}</strong> - ${esc(co.name)}<div style="font-size:0.72rem;color:var(--text3)">${esc(co.semester)}</div></td>
        <td style="${td};color:var(--text2)">${esc(co.lecturer) || '—'}</td>
        <td style="${td}">${co.attendance != null ? fmt(co.attendance) + '%' : '—'}</td>
        <td style="${td}">${fmt(co.predictedTotal)} ${gradeBadge(co.predictedGrade)}${co.final != null ? `<div style="font-size:0.72rem;color:var(--text3)">Actual: ${fmt(co.actualTotal)} (${esc(co.actualGrade)})</div>` : ''}</td>
        <td style="${td}">${riskBadge(co.risk)}</td>
        <td style="${td}">${courseStatusBadge(co)}</td>
        <td style="${td};min-width:220px;font-size:0.8rem;color:var(--text2)">${issues.length ? issues.map(i => '• ' + esc(i)).join('<br>') : '—'}</td>
        ${opts.action ? `<td style="${td}">${opts.action(co)}</td>` : ''}
      </tr>`;
    }).join('')}</tbody></table>`;
}

// ============================================================
// RECOMMENDATIONS  (rule-based advice, driven by the marks and the model's risk)
// ============================================================
const LECTURER_TIPS = {
  midterm: 'Review the weak topics from the midterm with the student and plan revision before the final exam.',
  assignments: 'Check for missing or low-quality assignments and agree a catch-up plan.',
  quizzes: 'Quiz results are low: suggest short, regular practice quizzes and review the missed concepts.',
  participation: 'Low participation: invite the student to engage in class and tutorials.',
  projects: 'Projects carry 30% of the grade, the heaviest weight. Review project progress now and offer milestone check-ins.'
};
function lecturerActions(co, rec) {
  const a = [];
  if (co.risk === 'High Risk') a.push(['🚨', 'Urgent intervention', `The model flags a high chance of ending with a D or F in this course. Meet the student this week and refer them to their academic advisor${rec && rec.advisorName ? ' (' + esc(rec.advisorName) + ')' : ''}.`]);
  else if (co.risk === 'Medium Risk') a.push(['⚠️', 'Monitor closely', 'The student is on track to pass narrowly. A check-in before the final exam can make the difference.']);
  SCORE_KEYS.slice().sort((x, y) => co.scores[x] - co.scores[y]).filter(k => co.scores[k] < PASS_BAR).forEach(k => {
    a.push([SCORE_ICONS[k], `${SCORE_LABELS[k]} Support`, `${SCORE_LABELS[k]} is ${fmt(co.scores[k])}% (${SCORE_WEIGHTS[k]}% of the grade). ${LECTURER_TIPS[k]}`]);
  });
  if (co.attendance != null && co.attendance < ATT_BAR) a.push(['📅', 'Attendance Warning', `Attendance is ${fmt(co.attendance)}%, below the ${ATT_BAR}% requirement. Issue a reminder and share the missed material.`]);
  if (rec) wellbeingNotes(rec).forEach(n => a.push(['💬', 'Wellbeing check-in', n + '. Consider a supportive conversation or a referral to student services.']));
  if (!a.length) a.push(['✅', 'On Track', 'All assessments meet the benchmark and the model predicts a comfortable pass.']);
  return a;
}
const STUDENT_TIPS = {
  midterm: 'Go back over the midterm questions you missed and ask your lecturer about the weak topics.',
  assignments: 'Catch up on any missing assignments and ask for an extension plan if needed.',
  quizzes: 'Practise with short quizzes regularly; revisit the concepts you got wrong.',
  participation: 'Join in more during classes and tutorials; even asking one question per class helps.',
  projects: 'Your project is worth 30% of the grade. Plan your milestones and show your progress to your lecturer early.'
};
function studentRecs(co, rec) {
  const a = [];
  if (co.risk === 'High Risk') a.push(['🚨', 'Act now', 'The system sees a high chance of ending with a D or F in this course. Talk to your lecturer and your academic advisor this week.']);
  else if (co.risk === 'Medium Risk') a.push(['⚠️', 'Stay focused', 'You are on track to pass, but narrowly. Use the time before the final exam to lift your weakest areas.']);
  SCORE_KEYS.slice().sort((x, y) => co.scores[x] - co.scores[y]).filter(k => co.scores[k] < PASS_BAR).forEach(k => {
    a.push([SCORE_ICONS[k], `Improve ${SCORE_LABELS[k]}`, `${SCORE_LABELS[k]} is ${fmt(co.scores[k])}% (${SCORE_WEIGHTS[k]}% of your grade). ${STUDENT_TIPS[k]}`]);
  });
  if (co.attendance != null && co.attendance < ATT_BAR) a.push(['📌', 'Attend upcoming sessions', `Attendance is ${fmt(co.attendance)}%, below ${ATT_BAR}%. Attend upcoming sessions and ask your lecturer about missed material.`]);
  if (rec) wellbeingNotes(rec).forEach(n => a.push(['💬', 'Look after yourself', n + '. Student services and your advisor can help.']));
  if (!a.length) a.push(['✅', 'Great Job!', 'Your assessments look strong and the model predicts a comfortable pass. Keep it up!']);
  return a;
}
