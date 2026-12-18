// Admin-only dashboard: subject catalogue and staff invitations.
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

if (AUTH_OK) {
  window.VIEWS = {
    'add-course': clearStaffInvitation,
    'staff-invitations': renderStaffInvitations
  };
  buildSidebar([
    { view: 'add-course', icon: '📚', label: 'Add New Subject' },
    { view: 'staff-invitations', icon: '🔑', label: 'Staff Invitations' }
  ], '');
  let startView = 'staff-invitations';
  try { const v = sessionStorage.getItem('SPP_VIEW_admin'); if (v && $('view-' + v)) startView = v; } catch (e) {}
  showView(startView);
}
