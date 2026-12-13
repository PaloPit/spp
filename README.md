# Student Performance Prediction – PHP + MySQL + machine learning

## Online Deployment (InfinityFree + PHP 8.1+ / MySQL or MariaDB)
1. Upload the web application files to `/htdocs/` (automated via `.github/workflows/deploy.yml` on pushes to `main`).
2. Import `database/student_performance.sql` in InfinityFree's phpMyAdmin.
   **Upgrading an older install?** Just deploy the updated files: the first login upgrades the old tables automatically (`includes/upgrade.php`; it separates old shared course rows into lecturer-specific classes and lets marks be empty until entered).
3. Configure `config.php` on the server with your InfinityFree MySQL Control Panel credentials (`host`, `name`, `user`, `pass`) and `default_semester`.
4. Enable a **Free SSL Certificate** in your InfinityFree Client Area so all users access the site over `https://` without browser warnings.
5. Open your live site URL and log in or register.

No Python runtime or background server is needed to run the system; the trained Random Forest is stored in `ml/models/` and evaluated directly in PHP.

## How it works (workflow)
1. **Lecturer > My Courses:** pick the subjects you teach from the catalogue (or create a missing one). The system creates a separate class offering for each lecturer, even when the subject code is the same.
2. **Student > Enroll Course:** the student chooses both the subject and the specific lecturer/class for the current semester. Until that lecturer enters marks, the class shows "awaiting marks".
3. **Lecturer > Add Student Marks:** choose a course you teach, then a student *enrolled in that course* from the dropdown (waiting students are listed first), enter the marks, and the model predicts the risk. Import CSV does the same in bulk, for enrolled students only.
4. The student's risk report, recommendations and chatbot then use those marks. A lecturer only sees and manages students enrolled in that lecturer's own class offering; another lecturer teaching the same subject cannot see that roster or its marks.

**Student ID format:** `B` + faculty code (`00`-`15`) + enrolment year (2 digits) + 5-digit running number, e.g. `B152510001`. It is enforced when students register (`student_id_problem()` in `includes/bootstrap.php`; the pattern is in `SPP_STUDENT_ID_PATTERN`) and shown as the example on the login and register pages. Lecturer and advisor IDs are free-form.

## Database tables (`database/student_performance.sql`)
| Table | Purpose |
|---|---|
| `users` | Accounts (lecturer / advisor / student), unchanged from your schema |
| `courses` | Subject/class offerings (same code + name may appear once per lecturer) |
| `course_lecturers` | The single lecturer assigned to each class offering |
| `student_records` | One row per student (matric, name, department, advisor, optional study hours / stress / sleep); created when the student first enrolls |
| `enrollments` | A student's enrollment in one course + semester. Marks (midterm, assignments, quizzes, participation, projects, optional attendance and final) stay empty until a lecturer enters them |
| `ml_models` | Registry of trained models (version, metrics, which one is active) |
| `predictions` | Every prediction (risk, probabilities, predicted mark/grade, inputs); `is_current` marks the latest |
| `advisor_notes` | Advising notes (visible to advisors and lecturers only) |
| `chat_messages` | Each student's conversation with the AI Academic Assistant (private to that student) |

## Machine learning (`ml/`)
The model is the team's **tuned Random Forest** (300 trees), trained in `ml/model_training.ipynb`. Its inputs are the five assessment marks known **before** the final exam
(midterm, assignments, quizzes, participation, projects). The labels are the notebook's: High Risk = final grade D or F, Medium = C, Low = A/B.
Total_Score / Final_Score / Grade are never inputs (that would be label leakage).

- **How the website runs it:** PHP cannot open the notebook's `.joblib` file, so `python ml/export_forest.py --rf <outputs/random_forest_tuned.joblib>` converts the forest to plain numbers
  (`ml/models/random_forest.bin`, 6.8 MB) plus `ml/models/risk_model.json` (metrics and a ridge regression for the predicted final mark). PHP walks the trees itself (`includes/ml.php`):
  no Python, no extra server, works directly on shared hosting such as InfinityFree. Both files are already included. The PHP result is identical to scikit-learn's
  (checked on 25,005 inputs: same risk class every time, probabilities equal to 2e-16).
- **After retraining:** run the notebook, run `export_forest.py`, upload the two files in `ml/models/` (in **binary** mode for `random_forest.bin`; the site refuses a damaged copy and says so). The new model is registered automatically on the next page load, and lecturers can press **Re-score** to update stored predictions.
- **Results on 1,000 unseen students:** accuracy 63.6% (always guessing the biggest class: 46.1%), 72% of D/F students flagged High Risk, 73% of High Risk flags are correct.
  See `ml/TRAINING_REPORT.md` for the confusion matrix and the three-model comparison.
- `ml/archive/` keeps the earlier logistic-regression model (it still loads) and its training script.

## AI Academic Assistant (students only)
The 🤖 button on `student.php` opens the chat. It runs **on your server** (`includes/chatbot.php`, served by `api/assistant.php`): rule-based intent matching over the logged-in student's own record and the trained model. External AI is optional and disabled until an API key is configured.

**General questions:** it also answers things that are not about your marks, from a built-in knowledge base (`includes/chatbot_general.php`): study skills (Pomodoro, exam preparation, notes, memory, time management, procrastination, group work, presentations, essay writing), academic integrity, emailing a lecturer, GPA/CGPA, credit hours, internships and CVs, short notes on each catalogue course topic (NLP, AI, machine learning, algorithm analysis/Big-O, OOP, operating systems, discrete maths, visualization), quick maths (`12*(3+4)`, `20% of 150`), the date/time and some small talk. For broader questions, configure an LLM with `SPP_LLM_API_KEY`; unmatched questions are sent to the configured provider. The default is OpenRouter's OpenAI-compatible API (`SPP_LLM_PROVIDER=openai-compatible`, `SPP_LLM_URL=https://openrouter.ai/api/v1/chat/completions`, `SPP_LLM_MODEL=openrouter/auto`). You can also point those settings at OpenAI or another compatible gateway. Set `SPP_LLM_REFERER` optionally for OpenRouter attribution. Only the current question and previous general-knowledge turns are sent; marks, names, IDs and student-specific answers stay on the server. It is off by default.

It answers: problematic course, risk level, why (top drivers), predicted final mark, each assessment, attendance, advisor, lecturer, best course, what-if scenarios (*"What if I score 80 in projects?"* re-runs the real model), how to improve, study tips, and how the model works. It remembers the course being discussed for follow-ups, refuses to edit data, gives support lines for stress, and shows crisis helplines (Befrienders KL, MIASA, Talian Kasih, 999) for self-harm messages. Check those numbers are current for your campus before launch.

History is saved in `chat_messages`, so it survives reloads. The 🗑 button deletes it. Limits: 500 characters per message, 20 messages per minute.

## Pages
`index.php` login/sign-up · `lecturer.php` overview, my courses, add marks, CSV import/export, what-if diagnostic · `advisor.php` advisees + notes ·
`student.php` own report, enroll course + chat assistant · `profile.php` edit profile / password · `api/*.php` JSON endpoints.

