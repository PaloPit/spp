<?php
require __DIR__ . '/includes/bootstrap.php';
$user = require_role('student');
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <link rel="icon" type="image/svg+xml" href="assets/favicon.svg" />
  <title>My Risk Assessment · Student Performance Prediction 🎓</title>
  <link rel="preconnect" href="https://fonts.googleapis.com" />
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet" />
  <script src="assets/vendor/chart.umd.min.js?v=<?= (int) @filemtime(__DIR__ . '/assets/vendor/chart.umd.min.js') ?>"></script>
  <link rel="stylesheet" href="assets/styles.css?v=<?= (int) @filemtime(__DIR__ . '/assets/styles.css') ?>" />
</head>
<body>
<div id="app-page" class="page">
  <nav class="sidebar" id="sidebar"></nav>
  <main class="main-content">

    <!-- VIEW: Student -->
    <div class="view" id="view-student">
      <div class="page-header">
        <h1 id="stu-welcome">🎓 My Academic Risk Assessment</h1>
        <p>Your personalised AI-powered academic risk report. <span id="stu-advisor-line"></span></p>
        <?php if (($SPP_CONFIG['chatbot_llm']['academic_context_enabled'] ?? false) === true && ($SPP_CONFIG['chatbot_llm']['academic_context_automatic_authorized'] ?? false) === true): ?>
        <p style="font-size:0.8rem">Privacy notice: For model-based AI explanations, Ollama Cloud receives your derived academic risk category and assessment priorities, not your exact marks or student identifiers. Contact your academic advisor about privacy options.</p>
        <?php endif; ?>
      </div>
      <div id="stu-error"></div>
      <div id="stu-pending"></div>
      <div id="stu-no-record" class="hidden">
        <div class="card" style="text-align:center;padding:2rem 1.25rem">
          <div style="font-size:2.2rem;margin-bottom:0.4rem">📚</div>
          <div style="font-weight:700;font-size:1.05rem;margin-bottom:0.3rem">No marks to analyse yet</div>
          <div style="font-size:0.85rem;color:var(--text3);margin-bottom:1rem" id="stu-no-record-text">Enroll in your courses first. Your risk report appears as soon as your lecturer enters your marks.</div>
          <button class="btn btn-primary" onclick="showView('enroll')">📚 Enroll in a course</button>
        </div>
      </div>
      <div id="stu-content">
        <div id="stu-banner" class="risk-banner low">🟢 Current outlook: On track</div>
        <div id="stu-wellbeing"></div>
        <div id="stu-course-wrap" class="card hidden" style="padding:0.9rem 1.25rem">
          <label for="stu-course-select">Show details for course</label>
          <select id="stu-course-select" onchange="pickCourse()" style="margin-bottom:0"></select>
        </div>
        <div class="grid-2">
          <div class="card">
            <div class="card-title">📊 Your Academic Profile <span id="stu-course-title" class="badge" style="margin-left:auto"></span></div>
            <div class="metric-grid" id="stu-metrics"></div>
          </div>
          <div class="card">
            <div class="card-title">📡 Performance Radar</div>
            <div class="chart-wrap"><canvas id="radarChartStu"></canvas></div>
          </div>
        </div>
        <div class="card">
          <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:0.75rem;margin-bottom:0.75rem">
            <div>
              <div class="card-title" style="margin-bottom:0.2rem">📚 My Enrolled Subjects &amp; Academic Diagnosis</div>
              <div class="card-subtitle">Detailed risk breakdown and problem identification across your registered subjects</div>
            </div>
            <button class="btn btn-primary btn-sm" onclick="askAboutProblematicSubject()">💬 Ask AI About Problematic Subject</button>
          </div>
          <div id="stu-subjects-table-wrap" style="overflow-x:auto"></div>
        </div>
        <div class="card">
          <div class="card-title">🤖 Likely Grade Outcome</div>
          <div id="stu-conf"></div>
        </div>
        <div class="card">
          <div class="card-title">🔎 Why This Prediction?</div>
          <div class="card-subtitle" style="margin-bottom:0.75rem">The assessments that push your risk up or down compared with the students the model was trained on</div>
          <div id="stu-drivers"></div>
        </div>
        <div class="card">
          <div class="card-title">💡 Personalised Improvement Recommendations</div>
          <div id="stu-recs"></div>
        </div>
      </div>
    </div>

    <!-- VIEW: Enroll Course -->
    <div class="view" id="view-enroll">
      <div class="page-header">
        <h1>📚 Enroll Course</h1>
        <p>Enroll in the courses you are taking this semester (<strong id="enr-semester">…</strong>). Your lecturer can enter your marks once you are enrolled, and your risk report is created from them.</p>
      </div>
      <div id="enr-alert"></div>
      <div class="card">
        <div class="card-title">✅ My Enrolled Courses <span id="enr-subject-count" class="badge" style="margin-left:auto" aria-live="polite">— / 6 this semester</span></div>
        <div id="enr-limit-message" class="card-subtitle" role="status" style="margin-bottom:0.75rem">You can enroll in a maximum of 6 subjects per semester.</div>
        <div id="enr-mine" style="overflow-x:auto"></div>
      </div>
      <div class="card">
        <div class="card-title">🗂️ Available Courses</div>
        <div class="roster-toolbar">
          <div class="search-box">
            <span class="search-icon">🔍</span>
            <input type="text" id="enr-search" placeholder="Search by course code, name or lecturer..." oninput="renderEnrollCatalog()" />
          </div>
        </div>
        <div id="enr-catalog" style="overflow-x:auto"></div>
      </div>
    </div>
  </main>
</div>

<!-- ============================
     AI CHATBOT (Student Only)
============================ -->
<button id="chat-fab" class="show" onclick="toggleChat()" title="Ask AI Assistant">🤖</button>

<div id="chat-panel">
  <div class="chat-header">
    <div class="chat-avatar">🤖</div>
    <div class="chat-header-info">
      <div class="chat-name">AI Academic Assistant</div>
      <div class="chat-status"><span class="chat-status-dot"></span> Online – Ready to help</div>
    </div>
    <div class="chat-header-actions">
      <button class="chat-hdr-btn" id="chat-history-toggle" onclick="toggleChatHistory()" title="Past Conversations / History">📜 <span class="hdr-btn-txt">History</span></button>
      <button class="chat-hdr-btn" id="chat-new-btn" onclick="startNewChat()" title="Start New Chat">➕ <span class="hdr-btn-txt">New</span></button>
      <button class="chat-close-btn" onclick="toggleChat()" title="Close chat">✕</button>
    </div>
  </div>

  <!-- Session banner when reviewing past conversation -->
  <div id="chat-session-banner" class="chat-session-banner hidden">
    <span id="chat-banner-text">Viewing past conversation</span>
    <div style="display:flex;align-items:center;gap:0.6rem">
      <button class="banner-del-btn" onclick="deleteCurrentViewingSession()" title="Delete this conversation">🗑 Delete</button>
      <button class="banner-link-btn" onclick="returnToCurrentChat()">Current chat ↩</button>
    </div>
  </div>

  <!-- Slide-out History Drawer inside Chatbox -->
  <div id="chat-history-drawer" class="chat-history-drawer">
    <div class="history-drawer-header">
      <div class="history-title">📜 Conversation History</div>
      <button class="history-close-btn" onclick="toggleChatHistory(false)" title="Close history">✕</button>
    </div>
    <div class="history-drawer-actions">
      <button class="btn btn-primary btn-sm btn-w100" onclick="startNewChat()">➕ Start Fresh Chat</button>
    </div>
    <div class="history-list" id="chat-history-list">
      <div class="history-loading" style="text-align:center;color:var(--text3);padding:1.5rem 0;font-size:0.85rem">Loading conversations…</div>
    </div>
    <div class="history-drawer-footer" id="chat-history-footer" style="display:none">
      <button class="btn btn-sm btn-w100 btn-clear-all" onclick="deleteAllChatHistory()">🗑 Clear All History</button>
    </div>
  </div>

  <div class="chat-messages" id="chat-messages"></div>
  <div class="chat-faq hidden" id="chat-faq">
    <button type="button" class="chat-faq-toggle" id="chat-faq-toggle" aria-expanded="false" aria-controls="chat-suggestions" onclick="toggleChatFaq()">
      <span>FAQ / Suggested questions</span>
      <span class="chat-faq-chevron" aria-hidden="true">▾</span>
    </button>
    <div class="chat-suggestions hidden" id="chat-suggestions" role="group" aria-label="Suggested questions">
      <button type="button" class="suggestion-chip" onclick="sendSuggestion(this)">What is my current risk level?</button>
      <button type="button" class="suggestion-chip" onclick="sendSuggestion(this)">What is my problematic course?</button>
      <button type="button" class="suggestion-chip" onclick="sendSuggestion(this)">What is my predicted final mark?</button>
      <button type="button" class="suggestion-chip" onclick="sendSuggestion(this)">What do I need on the final to pass?</button>
      <button type="button" class="suggestion-chip" onclick="sendSuggestion(this)">Model-based study plan</button>
      <button type="button" class="suggestion-chip" onclick="sendSuggestion(this)">What can you help me with?</button>
    </div>
  </div>
  <div class="chat-input-row">
    <input type="text" id="chat-input" placeholder="Loading conversation…" disabled onkeydown="if(event.key==='Enter')sendChat()" />
    <button id="chat-send" onclick="sendChat()" disabled>➤</button>
  </div>
</div>

<?= dashboard_boot_script($user) ?>
<script src="assets/common.js?v=<?= (int) @filemtime(__DIR__ . '/assets/common.js') ?>"></script>
<script src="assets/student.js?v=<?= (int) @filemtime(__DIR__ . '/assets/student.js') ?>"></script>
</body>
</html>
