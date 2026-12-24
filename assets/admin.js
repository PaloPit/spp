// Admin-only dashboard: account management, subject catalogue and staff invitations.
const AUTH_OK = requireRole('admin');
// ---------------- Add New Course ----------------
async function createAdvisorCourse() {
  const btn = $('adv-course-create-btn');
  if (btn.disabled) return;
  btn.disabled = true;
  try {
    const d = await api('admin_courses.php', { body: {
      action: 'create',
      code: $('adv-course-code').value.trim(),
      name: $('adv-course-name').value.trim()
    } });
    $('adv-course-form').reset();
    showAlert('adv-course-alert', 'success', '✅ ' + esc(d.message));
    $('admin-subject-search').value = '';
    await loadAdminSubjects(1);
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
      return `<tr><td>${esc(r.staff_id)}</td><td>${esc(r.email)}</td><td>${esc(staffInviteRole(r.role))}</td><td>${esc(r.issuer_id || 'Former account')}</td>
        <td>${esc(invitationDate(r.created_at))}</td><td>${esc(invitationDate(r.expires_at))}</td>
        <td><span class="badge" style="color:${color}">${esc(r.status)}</span></td><td>${action}</td></tr>`;
    }).join('');
    wrap.innerHTML = '<table><thead><tr><th>Staff ID</th><th>Email</th><th>Role</th><th>Issued by</th><th>Created</th><th>Expires</th><th>Status</th><th>Action</th></tr></thead><tbody>' + body + '</tbody></table>';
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

// ---------------- System administration ----------------
const adminRoleName = role => ({student:'Student', lecturer:'Lecturer', advisor:'Academic Advisor', admin:'Admin'}[role] || role);
function adminTable(headers, body) {
  return '<table><thead><tr>' + headers.map(h => '<th>' + esc(h) + '</th>').join('') +
    '</tr></thead><tbody>' + body + '</tbody></table>';
}
function adminPagination(prefix, d) {
  const end = Math.min(d.total, d.page * d.size);
  $('admin-' + prefix + '-page').textContent = d.total ? 'Showing ' + ((d.page - 1) * d.size + 1) + '–' + end + ' of ' + d.total : 'No results';
  $('admin-' + prefix + '-prev').disabled = d.page <= 1;
  $('admin-' + prefix + '-next').disabled = end >= d.total;
}
async function loadAdminOverview() {
  const wrap = $('admin-overview-metrics');
  wrap.textContent = 'Loading overview…';
  try {
    const {counts} = await api('admin_management.php?view=overview');
    wrap.innerHTML = [
      ['🎓','Students',counts.student], ['👨‍🏫','Lecturers',counts.lecturer],
      ['🧑‍💼','Academic Advisors',counts.advisor], ['🛡️','Administrators',counts.admin],
      ['📚','Subjects',counts.subjects], ['🔒','Suspended Accounts',counts.suspended]
    ].map(([icon, label, value]) => '<div class="metric-card"><div class="m-icon">' + icon + '</div><div class="m-label">' + label + '</div><div class="m-value">' + esc(value) + '</div></div>').join('');
  } catch (e) { wrap.textContent = e.message; }
}

let adminUsersPage = 1, adminUsersRequest = 0, adminUserRows = [], adminSelectedAccount = null;
function clearAdminAccountAction() {
  if ($('admin-account-submit').disabled) return;
  adminSelectedAccount = null;
  $('admin-account-action-form').reset();
  $('admin-account-action').classList.add('hidden');
}
async function loadAdminUsers(page = 1) {
  clearAdminAccountAction();
  const request = ++adminUsersRequest;
  const wrap = $('admin-users-table');
  wrap.textContent = 'Loading accounts…';
  $('admin-users-prev').disabled = true;
  $('admin-users-next').disabled = true;
  $('admin-users-page').textContent = '';
  try {
    const query = new URLSearchParams({ view: 'users', page: String(page),
      q: $('admin-user-search').value.trim(), role: $('admin-user-role').value, status: $('admin-user-status').value });
    const d = await api('admin_management.php?' + query);
    if (request !== adminUsersRequest) return;
    adminUsersPage = d.page;
    adminUserRows = d.rows;
    const body = d.rows.map((r, i) => {
      const suspended = r.status === 'suspended';
      const action = r.role === 'admin' ? 'Protected' :
        '<button type="button" class="btn btn-' + (suspended ? 'primary' : 'danger') + ' btn-sm" onclick="selectAdminAccount(' + i + ')">' + (suspended ? 'Reactivate' : 'Suspend') + '</button>';
      return '<tr><td>' + esc(r.user_id) + '</td><td><strong>' + esc(r.full_name) + '</strong></td><td>' + esc(r.email) + '</td><td>' + esc(adminRoleName(r.role)) +
        '</td><td><span class="badge" style="color:var(--' + (suspended ? 'red' : 'green') + ')">' + (suspended ? 'Suspended' : 'Active') + '</span></td><td>' + action + '</td></tr>';
    }).join('');
    wrap.innerHTML = body ? adminTable(['ID','Full Name','Email','Role','Status','Action'], body) : emptyNote('No matching accounts.');
    adminPagination('users', d);
  } catch (e) { if (request === adminUsersRequest) wrap.textContent = e.message; }
}
function selectAdminAccount(index) {
  if ($('admin-account-submit').disabled) return;
  const r = adminUserRows[index];
  if (!r || r.role === 'admin') return;
  adminSelectedAccount = { id: r.id, action: r.status === 'suspended' ? 'reactivated' : 'suspended' };
  const reactivate = adminSelectedAccount.action === 'reactivated';
  $('admin-account-action-form').reset();
  $('admin-account-action-title').textContent = (reactivate ? 'Reactivate ' : 'Suspend ') + r.full_name + ' (' + r.user_id + ')';
  $('admin-account-action-description').textContent = reactivate ? 'Restore sign-in access. The user must sign in again.' : 'This blocks sign-in and invalidates existing sessions. Academic records remain unchanged.';
  $('admin-account-submit').textContent = reactivate ? 'Confirm Reactivation' : 'Confirm Suspension';
  $('admin-account-action').classList.remove('hidden');
  $('admin-account-action').scrollIntoView({behavior:'smooth', block:'nearest'});
  $('admin-account-reason').focus();
}
async function submitAdminAccountAction() {
  const btn = $('admin-account-submit');
  if (!adminSelectedAccount || btn.disabled) return;
  btn.disabled = true;
  $('admin-account-cancel').disabled = true;
  const selected = adminSelectedAccount;
  let success = false;
  try {
    const d = await api('admin_management.php', {body: {id: selected.id, action: selected.action,
      reason: $('admin-account-reason').value.trim(), password: $('admin-account-password').value}});
    showAlert('admin-user-alert', 'success', esc(d.message));
    success = true;
  } catch (e) {
    showAlert('admin-user-alert', 'error', esc(e.message));
  } finally {
    $('admin-account-password').value = '';
    btn.disabled = false;
    $('admin-account-cancel').disabled = false;
  }
  if (success) {
    clearAdminAccountAction();
    await loadAdminUsers(adminUsersPage);
  }
}

let adminSubjectsPage = 1, adminSubjectsRequest = 0, adminSubjectRows = [], adminSubjectSearchTimer = null;
let adminSubjectDeleting = false;

function scheduleAdminSubjectSearch() {
  clearTimeout(adminSubjectSearchTimer);
  // Do not let a stale search result replace the next query.
  ++adminSubjectsRequest;
  $('admin-subjects-table').textContent = 'Searching subjects…';
  adminSubjectRows = [];
  $('admin-subjects-prev').disabled = true;
  $('admin-subjects-next').disabled = true;
  if (!$('admin-subject-search').value.trim()) {
    loadAdminSubjects(1);
  } else {
    adminSubjectSearchTimer = setTimeout(() => loadAdminSubjects(1), 250);
  }
}

async function loadAdminSubjects(page = 1) {
  clearTimeout(adminSubjectSearchTimer);
  const request = ++adminSubjectsRequest;
  const wrap = $('admin-subjects-table');
  adminSubjectRows = [];
  wrap.textContent = 'Loading subjects…';
  $('admin-subjects-prev').disabled = true;
  $('admin-subjects-next').disabled = true;
  $('admin-subjects-prev').classList.add('hidden');
  $('admin-subjects-next').classList.add('hidden');
  $('admin-subjects-page').textContent = '';
  try {
    const d = await api('admin_management.php?' + new URLSearchParams({ view:'subjects', page:String(page), q:$('admin-subject-search').value.trim() }));
    if (request !== adminSubjectsRequest) return;
    adminSubjectsPage = d.page;
    adminSubjectRows = d.rows;
    const body = d.rows.map((r, i) => {
      const enrollments = Number(r.enrollment_count);
      const assigned = Number(r.assigned_class_count);
      const inUse = !Number.isFinite(enrollments) || !Number.isFinite(assigned) || enrollments > 0 || assigned > 0;
      const action = inUse
        ? '<button type="button" class="btn btn-danger btn-sm" disabled style="opacity:.45;cursor:not-allowed">Delete</button><span class="form-hint" style="display:block">In use</span>'
        : '<button type="button" class="btn btn-danger btn-sm" onclick="deleteAdminSubject(' + i + ', this)">Delete</button>';
      return '<tr><td><strong>' + esc(r.code) + '</strong></td><td>' + esc(r.name) +
        '</td><td>' + esc(enrollments) + '</td><td>' + esc(assigned) + '</td><td>' + action + '</td></tr>';
    }).join('');
    wrap.innerHTML = body ? adminTable(['Course Code','Course Name','Enrollments','Lecturer Classes','Action'], body) : emptyNote('No matching subjects.');
    adminPagination('subjects', d);
    const multipage = Number(d.total) > Number(d.size);
    $('admin-subjects-prev').classList.toggle('hidden', !multipage);
    $('admin-subjects-next').classList.toggle('hidden', !multipage);
  } catch (e) { if (request === adminSubjectsRequest) wrap.textContent = e.message; }
}

async function deleteAdminSubject(index, button) {
  const subject = adminSubjectRows[index];
  if (!subject || adminSubjectDeleting || button.disabled) return;
  if (Number(subject.enrollment_count) !== 0 || Number(subject.assigned_class_count) !== 0) return;
  if (!confirm('Permanently delete ' + subject.code + ' — ' + subject.name + '? This removes the unused subject from the catalogue.')) return;
  adminSubjectDeleting = true;
  button.disabled = true;
  try {
    const data = await api('admin_courses.php', { body: { action:'delete', code:subject.code, confirm:true } });
    showAlert('admin-subject-delete-alert', 'success', '✅ ' + esc(data.message));
    await loadAdminSubjects(adminSubjectsPage);
  } catch (e) {
    showAlert('admin-subject-delete-alert', 'error', '⚠️ ' + esc(e.message));
    await loadAdminSubjects(adminSubjectsPage);
  } finally {
    adminSubjectDeleting = false;
    button.disabled = false;
  }
}

async function loadAdminActivity() {
  const wrap = $('admin-activity-table');
  wrap.textContent = 'Loading activity…';
  try {
    const d = await api('admin_management.php?view=activity');
    const body = d.rows.map(r => '<tr><td>' + esc(r.created_at) + '</td><td>' + esc(r.actor_user_id) + '</td><td>' + esc(r.target_user_id) + '</td><td>' +
      esc(adminRoleName(r.target_role)) + '</td><td>' + (r.action === 'suspended' ? 'Suspended' : 'Reactivated') + '</td><td>' + esc(r.reason) + '</td></tr>').join('');
    wrap.innerHTML = body ? adminTable(['Date / Time','Admin ID','Account ID','Role','Action','Reason'], body) : emptyNote('No account access changes yet.');
  } catch (e) { wrap.textContent = e.message; }
}
function adminView(render) {
  clearStaffInvitation();
  $('staff-invite-password').value = '';
  clearAdminAccountAction();
  render();
}

if (AUTH_OK) {
  window.VIEWS = {
    'overview': () => adminView(loadAdminOverview),
    'users': () => adminView(() => loadAdminUsers(1)),
    'add-course': () => adminView(() => loadAdminSubjects(1)),
    'staff-invitations': () => adminView(renderStaffInvitations),
    'account-activity': () => adminView(loadAdminActivity)
  };
  buildSidebar([
    { view: 'overview', icon: '🏠', label: 'Overview' },
    { view: 'users', icon: '👥', label: 'User Management' },
    { view: 'add-course', icon: '📚', label: 'Subject Management' },
    { view: 'staff-invitations', icon: '🔑', label: 'Staff Invitations' },
    { view: 'account-activity', icon: '📋', label: 'Account Activity' }
  ], '');
  let startView = 'overview';
  try { const v = sessionStorage.getItem('SPP_VIEW_admin'); if (v && $('view-' + v)) startView = v; } catch (e) {}
  showView(startView);
}
