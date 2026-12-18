// Login / register page behaviour: Login<->Register toggle and the role tabs.
// The forms themselves are plain HTML posts handled by login.php / register.php.
(function () {
  const ROLE_NAME = { lecturer: 'Lecturer', advisor: 'Advisor', student: 'Student', admin: 'Admin' };

  function showMode(mode) {
    document.getElementById('login-panel').classList.toggle('hidden', mode !== 'login');
    document.getElementById('register-panel').classList.toggle('hidden', mode !== 'register');
    document.getElementById('btn-show-login').classList.toggle('active', mode === 'login');
    document.getElementById('btn-show-register').classList.toggle('active', mode === 'register');
  }
  document.querySelectorAll('.toggle-btn').forEach(b => b.addEventListener('click', () => showMode(b.dataset.mode)));

  document.querySelectorAll('form').forEach(form => {
    const tabs = form.querySelectorAll('.role-tab');
    tabs.forEach(tab => tab.addEventListener('click', () => {
      const role = tab.dataset.role;
      tabs.forEach(t => t.classList.toggle('active', t === tab));
      form.querySelector('[data-role-input]').value = role;
      const label = form.querySelector('[data-id-label-target]');
      const idInput = form.querySelector('[data-id-ph-target]');
      const nameInput = form.querySelector('[data-name-ph-target]');
      if (label) label.textContent = tab.dataset.idLabel;
      if (idInput) idInput.placeholder = tab.dataset.idPh;
      if (idInput && tab.dataset.idMax) idInput.maxLength = +tab.dataset.idMax;
      const hint = form.querySelector('[data-id-hint-target]');
      if (hint) { hint.style.display = tab.dataset.idHint ? '' : 'none'; }
      if (nameInput && tab.dataset.namePh) nameInput.placeholder = tab.dataset.namePh;
      const invitation = form.querySelector('[data-staff-invite]');
      if (invitation) {
        const code = invitation.querySelector('input');
        const staff = role !== 'student';
        invitation.hidden = !staff;
        code.disabled = !staff;
        code.required = staff;
        code.value = '';
      }
      const submit = form.querySelector('[data-submit-label]');
      if (submit) submit.textContent = submit.dataset.submitLabel + ROLE_NAME[role];
    }));
  });
})();
