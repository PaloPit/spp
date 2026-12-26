// ============================================================
// STUDENT DASHBOARD  (student.php)
// Own risk report (from the trained model, via api/records.php), per-course diagnosis and the AI assistant
// ============================================================
const AUTH_OK = requireRole('student');

let REC = null;          // this student's record (or null if the lecturer hasn't entered data yet)
let CUR = null;          // course currently shown in the cards/charts
let loadError = '';

function firstName() { return String(SPP.name || 'Student').split(' ')[0]; }
function courseLabel(co) {
  const lecturer = String(co.lecturer || '').trim();
  return `${co.code} - ${co.name}${lecturer ? ' · ' + lecturer : ''}`;
}
function cap(s) { return s.charAt(0).toUpperCase() + s.slice(1); }

// ---------------- page rendering ----------------
async function loadStudent() {
  try {
    const [rd] = await Promise.all([api('records.php'), loadSummary()]);
    REC = rd.records && rd.records[0] ? rd.records[0] : null;
    loadError = '';
  } catch (e) {
    REC = null;
    loadError = e.message;
  }
  setSbCount(REC ? REC.courses.length + (REC.pending || []).length : 0);
  renderStudentView();
}

// Courses the student has enrolled in but that have no marks yet
function renderPending(page = 1) {
  const items = (REC && REC.pending) || [];
  const pagination = sppPage(items, page);
  const p = pagination.rows;
  $('stu-pending').innerHTML = p.length ? `<div class="card" style="padding:1rem 1.25rem">
      <div class="card-title" style="margin-bottom:0.5rem">⏳ Enrolled, awaiting marks</div>
      ${p.map(c => `<div class="rec-card"><span class="rec-icon">📘</span><div><strong>${esc(courseLabel(c))}</strong> <span style="color:var(--text3)">(${esc(c.semester)})</span><br>
        <span style="font-size:0.8rem;color:var(--text2)">Your lecturer has not entered your marks yet</span></div></div>`).join('')}
    </div>` : '';
  sppPager('stu-pending', pagination, renderPending, 'subjects');
}

function renderCourseSelect() {
  const wrap = $('stu-course-wrap');
  const sel = $('stu-course-select');
  if (!REC || REC.courses.length < 2) { wrap.classList.add('hidden'); return; }
  wrap.classList.remove('hidden');
  const keep = CUR ? CUR.enrollmentId : null;
  sel.innerHTML = REC.courses.map(co =>
    `<option value="${co.enrollmentId}">${esc(courseLabel(co))} (${esc(co.risk)})</option>`).join('');
  sel.value = String(keep || (worstCourse(REC) || REC.courses[0]).enrollmentId);
}

function pickCourse() {
  const id = +$('stu-course-select').value;
  CUR = REC.courses.find(c => c.enrollmentId === id) || CUR;
  renderCourseDetail();
}

function renderStudentView() {
  const err = $('stu-error');
  err.innerHTML = loadError ? `<div class="alert alert-error">⚠️ ${esc(loadError)}</div>` : '';
  $('stu-advisor-line').textContent = REC && REC.advisorName ? '🧑‍💼 Academic advisor: ' + REC.advisorName : '';
  renderPending();
  if (!REC || !REC.courses.length) {
    $('stu-no-record-text').textContent = REC && (REC.pending || []).length
      ? 'Your lecturers have not entered your marks yet. Your risk report appears here as soon as they do.'
      : 'You are not enrolled in any course yet. Enroll first; your risk report appears as soon as your lecturer enters your marks.';
    $('stu-no-record').classList.toggle('hidden', !!loadError);
    $('stu-content').classList.add('hidden');
    return;
  }
  $('stu-no-record').classList.add('hidden');
  $('stu-content').classList.remove('hidden');
  const wb = wellbeingNotes(REC);
  $('stu-wellbeing').innerHTML = wb.length ? `<div class="alert alert-info">💬 ${wb.map(esc).join(' · ')}. Student services and your advisor can help.</div>` : '';
  riskBanner($('stu-banner'), 'Current outlook: ' + ({'High Risk':'Needs urgent support','Medium Risk':'Watch closely','Low Risk':'On track'}[REC.risk] || REC.risk), REC.risk);
  renderStudentSubjects();
  if (!CUR || !REC.courses.some(c => c.enrollmentId === CUR.enrollmentId)) CUR = worstCourse(REC);
  renderCourseSelect();
  renderCourseDetail();
}

function renderStudentSubjects(page = 1) {
  const pagination = sppPage((REC && REC.courses) || [], page);
  $('stu-subjects-table-wrap').innerHTML = courseTable({ ...REC, courses: pagination.rows }, {
    action: co => `<button class="btn btn-ghost btn-sm" data-course="${esc(courseLabel(co))}" onclick="askAiAboutCourse(this.dataset.course)" title="Ask AI about this course">💬 Ask AI</button>`
  });
  sppPager('stu-subjects-table-wrap', pagination, renderStudentSubjects, 'subjects');
}

function renderCourseDetail() {
  const co = CUR;
  if (!co) return;
  $('stu-course-title').textContent = courseLabel(co);
  $('stu-metrics').innerHTML = metricCards(co);
  renderRadar('radarChartStu', co.scores);
  $('stu-conf').innerHTML = renderConfBars(co.probs) + `<div class="mt-4">${predictionSummary(co)}</div>`;
  $('stu-drivers').innerHTML = driversHtml(co);
  $('stu-recs').innerHTML = recCards(studentRecs(co, REC));
}

function askAboutProblematicSubject() {
  if (!chatOpen) toggleChat();
  sendChatMsg('What is my problematic course?');
}
function askAiAboutCourse(label) {
  if (!chatOpen) toggleChat();
  sendChatMsg(`What is my status for ${label}?`);
}

// ---------------- chat assistant ----------------
// The answers come from the server (api/assistant.php -> includes/chatbot.php), based on this student's own record and the
// trained model. Conversations are organized into sessions: each new login starts with a fresh chat, while past
// conversations are stored and easily accessible via the History drawer.
let chatOpen = false;
let chatLoaded = false;
let chatBusy = false;
let chatFaqOpen = false;
let activeSessionId = null;
let viewingPastSession = false;
let chatFlowIntent = null;
let chatFlowChoices = [];

// Both decision prompts and ended chats must remain read-only.
function chatRequiresChoice(intent = chatFlowIntent) {
  return ['unrelated', 'subject_unenrolled'].includes(intent);
}

function chatComposerLocked() {
  return !chatLoaded || viewingPastSession || chatFlowIntent === 'chat_ended' || chatRequiresChoice();
}

function chatFaqAvailable() {
  return !chatComposerLocked() && !chatBusy
    && !['model_plan_select', 'risk_subject_select'].includes(chatFlowIntent);
}

function syncChatFaq() {
  const available = chatFaqAvailable();
  const panel = $('chat-faq');
  const toggle = $('chat-faq-toggle');
  const list = $('chat-suggestions');
  if (!available || !panel || !toggle || !list) chatFaqOpen = false;
  // Missing markup (for example, during a partial deployment) must not expose
  // suggestions while a decision is pending or cause the chat to stop working.
  if (!panel || !toggle || !list) {
    if (panel) panel.classList.add('hidden');
    if (list) list.classList.add('hidden');
    return;
  }
  panel.classList.toggle('hidden', !available);
  toggle.disabled = !available;
  toggle.setAttribute('aria-expanded', String(available && chatFaqOpen));
  list.classList.toggle('hidden', !available || !chatFaqOpen);
}

function toggleChatFaq(forceState) {
  chatFaqOpen = chatFaqAvailable()
    && (typeof forceState === 'boolean' ? forceState : !chatFaqOpen);
  syncChatFaq();
  const box = $('chat-messages');
  if (box) box.scrollTop = box.scrollHeight;
}

function syncChatComposer() {
  const input = $('chat-input');
  const locked = chatComposerLocked();
  const typingSubject = ['model_plan_select', 'risk_subject_select'].includes(chatFlowIntent);
  input.disabled = locked;
  input.readOnly = locked;
  $('chat-send').disabled = chatBusy || locked;
  syncChatFaq();
  if (chatRequiresChoice() || chatFlowIntent === 'chat_ended') input.value = '';
  input.placeholder = viewingPastSession ? 'Viewing history — return to current chat'
    : !chatLoaded ? (chatBusy ? 'Loading conversation…' : 'Reopen chat or select New')
    : chatFlowIntent === 'chat_ended' ? 'Select New to start a fresh chat'
    : chatFlowIntent === 'unrelated' ? 'Choose Yes, new chat or No, end chat'
    : chatFlowIntent === 'subject_unenrolled' ? 'Choose Yes, enroll or No, thanks'
    : typingSubject ? 'Type subject name, abbreviation or code…'
    : 'Ask in English about your courses or marks…';
}

function setChatFlow(intent, choices = []) {
  chatFlowIntent = intent || null;
  chatFlowChoices = Array.isArray(choices) ? choices : [];
  $('chat-flow-actions')?.remove();
  syncChatComposer();
  const typingSubject = ['model_plan_select', 'risk_subject_select'].includes(chatFlowIntent);
  if (typingSubject && chatOpen && !chatComposerLocked()) {
    $('chat-input').focus();
  }
  if (!chatLoaded || viewingPastSession || !chatRequiresChoice()) return;
  const actions = document.createElement('div');
  actions.id = 'chat-flow-actions';
  actions.style.cssText = 'display:flex;gap:0.5rem;padding:0.5rem 1rem;flex-wrap:wrap';
  const options = chatFlowIntent === 'unrelated'
    ? [['Yes, new chat','Yes'], ['No, end chat','No']]
    : [['Yes, enroll','Yes'], ['No, thanks','No']];
  for (const [label, value] of options) {
    const btn = document.createElement('button');
    btn.type = 'button'; btn.className = 'btn btn-primary btn-sm'; btn.textContent = label;
    btn.onclick = () => sendChatMsg(value, true);
    actions.appendChild(btn);
  }
  $('chat-messages').appendChild(actions);
  $('chat-messages').scrollTop = $('chat-messages').scrollHeight;
}


function openChatFromSidebar() {
  if (!chatOpen) {
    toggleChat(true);
  } else {
    const p = $('chat-panel');
    if (p) {
      p.classList.add('chat-pulse');
      setTimeout(() => p.classList.remove('chat-pulse'), 600);
    }
  }
  const input = $('chat-input');
  if (input) input.focus();
}

function toggleChat(forceOpen) {
  chatOpen = forceOpen !== undefined ? !!forceOpen : !chatOpen;
  $('chat-panel').classList.toggle('open', chatOpen);
  const navChat = $('nav-chat');
  if (navChat) navChat.classList.toggle('active', chatOpen);
  const mnavChat = $('mnav-chat');
  if (mnavChat) mnavChat.classList.toggle('active', chatOpen);
  if (chatOpen) {
    if (!chatLoaded) loadChat();
    setTimeout(() => {
      const input = $('chat-input');
      if (input) input.focus();
    }, 60);
  } else {
    toggleChatFaq(false);
    toggleChatHistory(false);
  }
}

async function loadChat() {
  if (chatBusy) return;
  chatBusy = true;
  chatLoaded = false;
  viewingPastSession = false;
  setChatFlow(null);
  const box = $('chat-messages');
  box.innerHTML = '';
  hideSessionBanner();
  const typingId = appendTyping();
  try {
    const d = await api('assistant.php');
    removeTyping(typingId);
    activeSessionId = d.session_id;
    d.messages.forEach(m => m.sender === 'user' ? appendUserMsg(m.content) : appendBotMsg(m.content));
    chatLoaded = true;
    setChatFlow(d.intent, d.choices);
  } catch (e) {
    removeTyping(typingId);
    appendBotMsg('⚠️ ' + e.message);
  } finally {
    chatBusy = false;
    syncChatComposer();
  }
}

function toggleChatHistory(forceState) {
  const drawer = $('chat-history-drawer');
  if (!drawer) return;
  const isOpen = forceState !== undefined ? !!forceState : !drawer.classList.contains('open');
  drawer.classList.toggle('open', isOpen);
  if (isOpen) {
    loadChatSessions();
  }
}

async function loadChatSessions() {
  const list = $('chat-history-list');
  const footer = $('chat-history-footer');
  if (!list) return;
  list.innerHTML = '<div style="text-align:center;color:var(--text3);padding:1.5rem 0;font-size:0.85rem">Loading conversations…</div>';
  try {
    const d = await api('assistant.php?action=sessions');
    if (!d.sessions || d.sessions.length === 0) {
      list.innerHTML = '<div class="history-empty">💬 No previous conversations yet.<br><span style="font-size:0.75rem">Your chat sessions will appear here.</span></div>';
      if (footer) footer.style.display = 'none';
      return;
    }
    if (footer) footer.style.display = 'block';
    list.innerHTML = d.sessions.map(s => {
      const isCurrent = s.is_current || (s.session_id === activeSessionId && !viewingPastSession);
      const isViewing = s.session_id === activeSessionId && viewingPastSession;
      const dateText = formatChatDate(s.last_at || s.started_at);
      return `
        <div class="history-item ${isCurrent || isViewing ? 'active' : ''}">
          <div class="history-item-content" onclick="viewPastSession('${esc(s.session_id)}', '${esc(s.title)}')">
            <div class="history-item-top">
              <span class="history-item-title" title="${esc(s.title)}">${esc(s.title)}</span>
              ${isCurrent ? '<span class="history-item-badge current">Current</span>' : isViewing ? '<span class="history-item-badge">Viewing</span>' : ''}
            </div>
            <div class="history-item-meta">
              <span>🕒 ${esc(dateText)}</span>
              <span class="history-item-badge">${s.msg_count} msgs</span>
            </div>
          </div>
          <button class="history-delete-btn" onclick="deleteChatSession(event, '${esc(s.session_id)}', '${esc(s.title)}')" title="Delete this conversation">🗑</button>
        </div>`;
    }).join('');
  } catch (e) {
    list.innerHTML = `<div class="history-empty" style="color:var(--danger)">⚠️ Failed to load history: ${esc(e.message)}</div>`;
    if (footer) footer.style.display = 'none';
  }
}

async function deleteChatSession(e, sessionId, title) {
  if (e && e.stopPropagation) e.stopPropagation();
  const confirmMsg = title ? `Delete this conversation?\n\n"${title}"` : 'Delete this conversation?';
  if (!confirm(confirmMsg)) return;

  try {
    await api('assistant.php', { body: { action: 'clear', session_id: sessionId } });

    // If deleting the session currently loaded in the chat window:
    if (activeSessionId === sessionId) {
      if (viewingPastSession) {
        await returnToCurrentChat();
      } else {
        await startNewChat();
      }
    }
    await loadChatSessions();
  } catch (err) {
    alert('⚠️ Failed to delete conversation: ' + (err.message || err));
  }
}

async function deleteCurrentViewingSession() {
  if (!activeSessionId) return;
  await deleteChatSession(null, activeSessionId, '');
}

async function deleteAllChatHistory() {
  if (!confirm('Are you sure you want to delete ALL your chat history? This cannot be undone.')) return;
  try {
    await api('assistant.php', { body: { action: 'clear', all: true } });
    await startNewChat();
    await loadChatSessions();
  } catch (err) {
    alert('⚠️ Failed to clear history: ' + (err.message || err));
  }
}

async function viewPastSession(sessionId, title) {
  if (chatBusy) return;
  chatBusy = true;
  viewingPastSession = true;
  setChatFlow(null);
  toggleChatHistory(false);
  const box = $('chat-messages');
  box.innerHTML = '';
  showSessionBanner(`Viewing past conversation: "${title}"`);
  activeSessionId = sessionId;
  const typingId = appendTyping();
  try {
    const d = await api('assistant.php?session_id=' + encodeURIComponent(sessionId));
    removeTyping(typingId);
    d.messages.forEach(m => m.sender === 'user' ? appendUserMsg(m.content) : appendBotMsg(m.content));
  } catch (e) {
    removeTyping(typingId);
    appendBotMsg('⚠️ ' + e.message);
  } finally {
    chatBusy = false;
    syncChatComposer();
  }
}

async function startNewChat() {
  if (chatBusy) return;
  chatBusy = true;
  chatLoaded = false;
  viewingPastSession = false;
  setChatFlow(null);
  toggleChatHistory(false);
  const box = $('chat-messages');
  box.innerHTML = '';
  hideSessionBanner();
  const typingId = appendTyping();
  try {
    const d = await api('assistant.php', { body: { action: 'new_chat' } });
    removeTyping(typingId);
    activeSessionId = d.session_id;
    d.messages.forEach(m => m.sender === 'user' ? appendUserMsg(m.content) : appendBotMsg(m.content));
    chatLoaded = true;
    setChatFlow(d.intent, d.choices);
    setTimeout(() => {
      const input = $('chat-input');
      if (input) input.focus();
    }, 60);
  } catch (e) {
    removeTyping(typingId);
    appendBotMsg('⚠️ ' + e.message);
  } finally {
    chatBusy = false;
    syncChatComposer();
  }
}

function returnToCurrentChat() {
  if (chatBusy) return;
  return loadChat();
}

function showSessionBanner(text) {
  const b = $('chat-session-banner');
  const t = $('chat-banner-text');
  if (b && t) {
    t.textContent = text;
    b.classList.remove('hidden');
  }
}

function hideSessionBanner() {
  const b = $('chat-session-banner');
  if (b) b.classList.add('hidden');
}

function formatChatDate(str) {
  if (!str) return '';
  const d = new Date(str.replace(' ', 'T'));
  if (isNaN(d.getTime())) return str;
  const now = new Date();
  const isToday = d.toDateString() === now.toDateString();
  const time = d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
  if (isToday) return 'Today, ' + time;
  const month = d.toLocaleString('en', { month: 'short' });
  const day = d.getDate();
  return `${month} ${day}, ${time}`;
}

async function clearChat() {
  if (!confirm('Clear the current conversation?')) return;
  try {
    await api('assistant.php', { body: { action: 'clear', session_id: activeSessionId } });
    chatLoaded = false;
    await loadChat();
  } catch (e) { appendBotMsg('⚠️ ' + e.message); }
}

function sendSuggestion(el) {
  if (!chatFaqAvailable() || !chatFaqOpen) return;
  const msg = el.textContent.trim();
  if (!msg) return;
  toggleChatFaq(false);
  return sendChatMsg(msg);
}

function sendChat() {
  const input = $('chat-input');
  // Preserve the draft while an earlier request is still running.
  if (chatBusy || input.disabled) return;
  const msg = input.value.trim();
  if (!msg) return;
  input.value = '';
  sendChatMsg(msg);
}

async function sendChatMsg(msg, fromFlowButton = false) {
  if (chatBusy || !chatLoaded || viewingPastSession || chatFlowIntent === 'chat_ended') return;
  const pending = chatRequiresChoice();
  const isChoice = fromFlowButton && ['Yes', 'No'].includes(msg);
  // Typed messages, keyboard submission and suggested questions cannot bypass the prompt.
  if ((pending && !isChoice) || (!pending && fromFlowButton)) return;
  const body = isChoice
    ? { action: 'flow_choice', message: msg, expected_intent: chatFlowIntent }
    : { message: msg };
  chatBusy = true;
  $('chat-flow-actions')?.remove();
  syncChatComposer();
  appendUserMsg(msg);
  const typingId = appendTyping();
  const started = Date.now();
  try {
    const d = await api('assistant.php', { body });
    const wait = 450 - (Date.now() - started);
    if (wait > 0) await new Promise(r => setTimeout(r, wait));
    removeTyping(typingId);
    if (Array.isArray(d.messages)) {
      $('chat-messages').innerHTML = '';
      d.messages.forEach(m => m.sender === 'user' ? appendUserMsg(m.content) : appendBotMsg(m.content));
    } else {
      appendBotMsg(d.reply);
    }
    if (d.session_id) activeSessionId = d.session_id;
    setChatFlow(d.intent, d.choices);
    if (d.intent === 'enrollment_open') {
      toggleChat(false);
      showView('enroll');
    }
  } catch (e) {
    removeTyping(typingId);
    appendBotMsg('⚠️ ' + e.message);
    setChatFlow(chatFlowIntent, chatFlowChoices);
  } finally {
    chatBusy = false;
    syncChatComposer();
    if (chatOpen && !chatComposerLocked()) $('chat-input').focus();
  }
}

function appendBotMsg(text) {
  // Display previously saved refusal messages using the mandatory-choice wording.
  text = String(text ?? '').replace(
    'You can ask another academic question in this chat, start a new chat, or end the chat.',
    'Would you like to continue in a new chat? Please select one of the options below.'
  );
  const msgs = $('chat-messages');
  const div = document.createElement('div');
  div.className = 'msg msg-bot';
  const formatted = esc(text)
    .replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>')
    .replace(/\*"(.+?)"\*/g, '<em>"$1"</em>')
    .replace(/(\n|^)\s*([━─=\-]{3,})\s*(\n|$)/g, '<hr class="chat-divider">')
    .replace(/\n/g, '<br>');
  div.innerHTML = `<div class="msg-icon">🤖</div><div class="msg-bubble">${formatted}</div>`;
  msgs.appendChild(div);
  msgs.scrollTop = msgs.scrollHeight;
}
function appendUserMsg(text) {
  const msgs = $('chat-messages');
  const div = document.createElement('div');
  div.className = 'msg msg-user';
  div.innerHTML = `<div class="msg-bubble">${esc(text)}</div>`;
  msgs.appendChild(div);
  msgs.scrollTop = msgs.scrollHeight;
}
function appendTyping() {
  const msgs = $('chat-messages');
  const div = document.createElement('div');
  const id = 'typing-' + Date.now();
  div.id = id;
  div.className = 'msg msg-bot msg-typing';
  div.innerHTML = `<div class="msg-icon">🤖</div><div class="msg-bubble"><div class="typing-dots"><span></span><span></span><span></span></div></div>`;
  msgs.appendChild(div);
  msgs.scrollTop = msgs.scrollHeight;
  return id;
}
function removeTyping(id) { const el = $(id); if (el) el.remove(); }

// ============================================================
// ENROLL COURSE  (api/courses.php)
// ============================================================
// ============================================================
// ENROLL COURSE (api/courses.php)
// ============================================================

let ENR = {
    semester: '',
    catalog: [],
    mine: [],
    subjectCount: 0,
    maxSubjects: 6
};

let enrMinePage = 1, enrCatalogPage = 1;

function enrollmentCount() {
    if (Number.isInteger(ENR.subjectCount) && ENR.subjectCount >= 0) return ENR.subjectCount;
    // Compatibility with an older API while the updated files are deployed.
    return new Set(ENR.mine.filter(c => c.semester === ENR.semester).map(c => String(c.code).toUpperCase())).size;
}

function enrollmentLimit() {
    return Number.isInteger(ENR.maxSubjects) && ENR.maxSubjects > 0 ? ENR.maxSubjects : 6;
}

function enrollmentLimitReached() {
    return enrollmentCount() >= enrollmentLimit();
}

function renderEnrollmentLimit() {
    const count = enrollmentCount();
    const max = enrollmentLimit();
    const countEl = $('enr-subject-count');
    const message = $('enr-limit-message');
    if (countEl) countEl.textContent = count + ' / ' + max + ' this semester';
    if (message) {
        message.textContent = count >= max
            ? 'Subject limit reached. Unenroll from a subject first to enroll in another.'
            : 'You can enroll in a maximum of ' + max + ' subjects per semester.';
        message.style.color = count >= max ? 'var(--yellow)' : '';
    }
}

async function loadEnroll() {
    try {
        const d = await api('courses.php');

        ENR = d;

        $('enr-semester').textContent = d.semester;

    } catch (e) {
        showAlert(
            'enr-alert',
            'error',
            '⚠️ ' + esc(e.message)
        );

        return;
    }

    renderEnrollmentLimit();
    renderEnrollMine(enrMinePage);
    renderEnrollCatalog(enrCatalogPage);
}

function lecturersText(c) {
    return c.lecturers && c.lecturers.length
        ? esc(c.lecturers.join(', '))
        : '<span style="color:var(--text3)">No lecturer yet</span>';
}


// DISPLAY ENROLLED COURSES
function renderEnrollMine(page = 1) {
    const pagination = sppPage(ENR.mine, page);
    enrMinePage = pagination.page;
    const th = 'padding:0.6rem 0.75rem';
    const td = 'padding:0.7rem 0.75rem';

    $('enr-mine').innerHTML = ENR.mine.length
        ? `
        <table style="width:100%;border-collapse:collapse;font-size:0.875rem">

            <thead>
                <tr style="border-bottom:2px solid var(--border);text-align:left;color:var(--text2)">
                    <th style="${th}">Course</th>
                    <th style="${th}">Class lecturer</th>
                    <th style="${th}">Semester</th>
                    <th style="${th}">Status</th>
                    <th style="${th}"></th>
                </tr>
            </thead>

            <tbody>
                ${pagination.rows.map(c => `
                    <tr style="border-bottom:1px solid var(--border)">

                        <td style="${td}">
                            <strong>${esc(c.code)}</strong> -
                            ${esc(c.name)}
                        </td>

                        <td style="${td}">
                            ${lecturersText(c)}
                        </td>

                        <td style="${td}">
                            ${esc(c.semester)}
                        </td>

                        <td style="${td}">
                            ${
                                c.hasMarks
                                ? `<span class="badge"
                                    style="background:rgba(0,204,150,0.12);color:var(--green)">
                                    ✓ Marks recorded
                                   </span>`
                                : `<span class="badge"
                                    style="background:rgba(255,170,0,0.14);color:var(--yellow)">
                                    ⏳ Awaiting marks
                                   </span>`
                            }
                        </td>

                        <td style="${td};text-align:right">
                            ${
                                c.semester !== ENR.semester
                                ? `<span style="font-size:0.78rem;color:var(--text3)">Previous semester</span>`
                                : c.hasMarks
                                ? `<span style="font-size:0.78rem;color:var(--text3)">
                                    Contact lecturer to withdraw
                                   </span>`
                                : `<button
                                    class="btn btn-ghost btn-sm"
                                    onclick="dropCourse(${c.enrollmentId})">
                                    Unenroll
                                   </button>`
                            }
                        </td>

                    </tr>
                `).join('')}
            </tbody>

        </table>
        `
        : emptyNote(
            'You have not enrolled in any course yet. Pick one below.'
        );
    sppPager('enr-mine', pagination, renderEnrollMine, 'subjects');
}


// DISPLAY AVAILABLE COURSES
function renderEnrollCatalog(page = 1) {
    const q = (
        $('enr-search').value || ''
    ).trim().toLowerCase();

    const list = ENR.catalog.filter(c =>
        !q ||
        (
            c.code + ' ' +
            c.name + ' ' +
            c.lecturers.join(' ')
        ).toLowerCase().includes(q)
    );

    const pagination = sppPage(list, page);
    enrCatalogPage = pagination.page;
    const th = 'padding:0.6rem 0.75rem';
    const td = 'padding:0.7rem 0.75rem';

    $('enr-catalog').innerHTML = list.length
        ? `
        <table style="width:100%;border-collapse:collapse;font-size:0.875rem">

            <thead>
                <tr style="border-bottom:2px solid var(--border);text-align:left;color:var(--text2)">
                    <th style="${th}">Course</th>
                    <th style="${th}">Class lecturer</th>
                    <th style="${th}"></th>
                </tr>
            </thead>

            <tbody>
                ${pagination.rows.map(c => `
                    <tr style="border-bottom:1px solid var(--border)">

                        <td style="${td}">
                            <strong>${esc(c.code)}</strong> -
                            ${esc(c.name)}
                        </td>

                        <td style="${td}">
                            ${lecturersText(c)}
                        </td>

                        <td style="${td};text-align:right">
                            ${
                                c.enrolled
                                ? `<span class="badge">✓ Enrolled</span>`
                                : c.enrolledWith
                                ? `<span style="font-size:0.78rem;color:var(--text3)">
                                    Enrolled with ${esc(c.enrolledWith)}
                                   </span>`
                                : enrollmentLimitReached()
                                ? `<button type="button" class="btn btn-ghost btn-sm" disabled title="Maximum subjects reached">Limit reached</button>`
                                : `<button
                                    class="btn btn-primary btn-sm"
                                    onclick="enrollCourse(${c.id})">
                                    ➕ Enroll
                                   </button>`
                            }
                        </td>

                    </tr>
                `).join('')}
            </tbody>

        </table>
        `
        : emptyNote(
            ENR.catalog.length
                ? 'No course matches your search.'
                : 'No courses are available yet. Ask your lecturer to add their courses.'
        );
    sppPager('enr-catalog', pagination, renderEnrollCatalog, 'subjects');
}


// ENROL IN A SPECIFIC LECTURER'S CLASS
async function enrollCourse(id) {
    if (enrollmentLimitReached()) {
        showAlert('enr-alert', 'error', '⚠️ You have reached the maximum of ' + enrollmentLimit() + ' subjects this semester. Unenroll from a subject first.');
        return;
    }
    try {
        const d = await api('courses.php', {
            body: {
                action: 'enroll',
                courseId: id,
                semester: ENR.semester
            }
        });

        showAlert(
            'enr-alert',
            'success',
            '✅ ' + esc(d.message)
        );

        await loadEnroll();

    } catch (e) {
        showAlert(
            'enr-alert',
            'error',
            '⚠️ ' + esc(e.message)
        );
    }
}


// UNENROL FROM A SPECIFIC LECTURER'S CLASS
async function dropCourse(enrollmentId) {

    const confirmed = confirm(
        'Are you sure you want to unenroll from this specific lecturer’s class?\n\n' +
        'This will not affect other classes for the same subject.'
    );

    if (!confirmed) return;

    try {
        const d = await api('courses.php', {
            body: {
                action: 'drop',
                enrollmentId: enrollmentId
            }
        });

        showAlert(
            'enr-alert',
            'success',
            '✅ ' + esc(d.message)
        );

        await loadEnroll();

        // Refresh student dashboard so the removed enrolment
        // no longer appears in the risk assessment.
        await loadStudent();

    } catch (e) {
        showAlert(
            'enr-alert',
            'error',
            '⚠️ ' + esc(e.message)
        );
    }
}
if (AUTH_OK) {
  // ============================================================
  // PAGE WIRING
  // ============================================================
  window.VIEWS = { student: loadStudent, enroll: loadEnroll };
  buildSidebar([
    { view: 'student', icon: '🎓', label: 'My Risk Assessment' },
    { view: 'enroll', icon: '📚', label: 'Enroll Course' },
    { view: 'chat', icon: '🤖', label: 'AI Academic Assistant', onclick: 'openChatFromSidebar()' }
  ], 'My Courses');
  showView('student');
}
