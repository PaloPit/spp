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

  // Give immediate, field-specific registration feedback. PHP repeats all checks.
  const registration = document.getElementById('register-panel');
  const password = document.getElementById('reg-pass');
  const confirmation = document.getElementById('reg-pass2');
  const passwordError = document.getElementById('reg-error-password');
  const confirmationError = document.getElementById('reg-error-password2');
  if (!registration || !password || !confirmation || !passwordError || !confirmationError) return;

  const requirementLabels = {
    length: 'at least 12 characters',
    lower: 'one lowercase letter (a-z)',
    upper: 'one uppercase letter (A-Z)',
    number: 'one number (0-9)',
    special: 'one special character (e.g. !, @, #, $)'
  };
  function requirements(value) {
    return {
      length: Array.from(value).length >= 12,
      lower: /[a-z]/.test(value),
      upper: /[A-Z]/.test(value),
      number: /[0-9]/.test(value),
      special: /[\x21-\x2F\x3A-\x40\x5B-\x60\x7B-\x7E]/.test(value)
    };
  }
  function updateRules() {
    const checks = requirements(password.value);
    registration.querySelectorAll('[data-password-rule]').forEach(row => {
      const met = Boolean(checks[row.dataset.passwordRule]);
      row.dataset.met = met ? 'true' : 'false';
      const icon = row.querySelector('.rule-icon');
      if (icon) icon.textContent = met ? '✓' : '○';
    });
    return checks;
  }
  function passwordMessage(checks) {
    if (!password.value) return 'Please enter a password.';
    if (/\x00/.test(password.value)) return 'Please enter a valid password.';
    if (typeof TextEncoder !== 'undefined' && new TextEncoder().encode(password.value).length > 72) {
      return 'Password is too long. Please use fewer characters (maximum 72 UTF-8 bytes).';
    }
    const missing = Object.keys(requirementLabels).filter(key => !checks[key]).map(key => requirementLabels[key]);
    return missing.length ? 'Password must include ' + missing.join('; ') + '.' : '';
  }
  function confirmationMessage() {
    if (!confirmation.value) return 'Please confirm your password.';
    return confirmation.value === password.value ? '' : 'Passwords do not match. Please enter the same password.';
  }
  function setError(input, messageBox, message) {
    input.classList.toggle('invalid', Boolean(message));
    input.setAttribute('aria-invalid', message ? 'true' : 'false');
    messageBox.textContent = message;
    messageBox.hidden = !message;
  }
  password.addEventListener('input', () => {
    const checks = updateRules();
    if (!passwordError.hidden) setError(password, passwordError, passwordMessage(checks));
    if (confirmation.value || !confirmationError.hidden) {
      setError(confirmation, confirmationError, confirmationMessage());
    }
  });
  password.addEventListener('blur', () => {
    if (password.value) setError(password, passwordError, passwordMessage(updateRules()));
  });
  confirmation.addEventListener('input', () => {
    if (confirmation.value || !confirmationError.hidden) {
      setError(confirmation, confirmationError, confirmationMessage());
    }
  });
  registration.addEventListener('submit', event => {
    const first = passwordMessage(updateRules());
    const second = confirmationMessage();
    setError(password, passwordError, first);
    setError(confirmation, confirmationError, second);
    if (first || second) {
      event.preventDefault();
      (first ? password : confirmation).focus();
    }
  });
  updateRules();
})();
