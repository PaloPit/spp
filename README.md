# Student Performance Prediction – PHP + MySQL + machine learning

## Setup (XAMPP / Laragon / any PHP 8.1+ with MySQL or MariaDB)
1. Copy this folder into `htdocs` (e.g. `htdocs/spp`).
2. Import `database/schema.sql` in phpMyAdmin (or `mysql < database/schema.sql`). It creates every table and is safe to re-run.
   **Upgrading an older install?** Just replace the files: the first login upgrades the old tables automatically (`includes/upgrade.php`; it also separates old shared course rows into lecturer-specific classes and lets marks be empty until entered). You can run it by hand with `php tools/upgrade_db.php`. If students could not enroll with an "unexpected server error", an un-upgraded database was the cause.
3. Import `database/seed_courses.sql`: the course catalogue (the 9 demo courses from `course_demo_data.txt`). Edit it to match your faculty.
4. Check `config.php` (defaults: 127.0.0.1, user `root`, empty password, DB `student_performance`; `default_semester` is the semester students enroll into).
5. Open `http://localhost/spp/` and register. Optional demo data for local testing only:
   `database/seed_demo.sql` (demo lecturers/advisors/students, public passwords), then
   `php tools/import_dataset.php ml/data/Students_Performance_Dataset.csv --advisors=advisor1,advisor2`
   (5,000 demo students in the new Student ID format, enrolled in the catalogue courses and scored; about 15 s).
   Demo logins: lecturer1 / lecturer2 / advisor1 / advisor2 = `pass123`; students `B122210001` and `B082310002` = `student123`.

No Python is needed to *run* the system; the trained model is a JSON file that PHP evaluates.

## How it works (workflow)
1. **Lecturer > My Courses:** pick the subjects you teach from the catalogue (or create a missing one). The system creates a separate class offering for each lecturer, even when the subject code is the same.
2. **Student > Enroll Course:** the student chooses both the subject and the specific lecturer/class for the current semester. Until that lecturer enters marks, the class shows "awaiting marks".
3. **Lecturer > Add Student Marks:** choose a course you teach, then a student *enrolled in that course* from the dropdown (waiting students are listed first), enter the marks, and the model predicts the risk. Import CSV does the same in bulk, for enrolled students only.
4. The student's risk report, recommendations and chatbot then use those marks. A lecturer only sees and manages students enrolled in that lecturer's own class offering; another lecturer teaching the same subject cannot see that roster or its marks.

**Student ID format:** `B` + faculty code (`00`-`15`) + enrolment year (2 digits) + 5-digit running number, e.g. `B152510001`. It is enforced when students register (`student_id_problem()` in `includes/bootstrap.php`; the pattern is in `SPP_STUDENT_ID_PATTERN`) and shown as the example on the login and register pages. Lecturer and advisor IDs are free-form.

## Database tables (`database/schema.sql`)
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
  no Python, no extra server, works on XAMPP and on shared hosting such as InfinityFree. Both files are already included. The PHP result is identical to scikit-learn's
  (checked on 25,005 inputs: same risk class every time, probabilities equal to 2e-16).
- **Optional: use the team's Flask service instead** (`ml/service/predict_api.py`): set `'ml' => ['driver' => 'service']` in `config.php` (or the `SPP_ML_DRIVER` / `SPP_ML_URL` environment variables).
  If the service does not answer, the app falls back to the built-in forest. Needs a host that can run Python, so not InfinityFree.
- **After retraining:** run the notebook, run `export_forest.py`, upload the two files in `ml/models/`. The new model is registered on the next page load; run `php tools/rescore.php` (or press **Re-score**) to update stored predictions.
  Upload `random_forest.bin` in **binary** mode; the site refuses a damaged copy and says so.
- **Results on 1,000 unseen students:** accuracy 63.6% (always guessing the biggest class: 46.1%), 72% of D/F students flagged High Risk, 73% of High Risk flags are correct.
  See `ml/TRAINING_REPORT.md` for the confusion matrix and the three-model comparison.
- `ml/archive/` keeps the earlier logistic-regression model (it still loads) and its training script.

## AI Academic Assistant (students only)
The 🤖 button on `student.php` opens the chat. It runs **on your server** (`includes/chatbot.php`, served by `api/chat.php`): rule-based intent matching over the logged-in student's own record and the trained model. No external AI service is called and no data leaves the server.

**General questions:** it also answers things that are not about your marks, from a built-in knowledge base (`includes/chatbot_general.php`): study skills (Pomodoro, exam preparation, notes, memory, time management, procrastination, group work, presentations, essay writing), academic integrity, emailing a lecturer, GPA/CGPA, credit hours, internships and CVs, short notes on each catalogue course topic (NLP, AI, machine learning, algorithm analysis/Big-O, OOP, operating systems, discrete maths, visualization), quick maths (`12*(3+4)`, `20% of 150`), the date/time and some small talk. To let it answer *anything*, set `SPP_LLM_API_KEY` (or `chatbot_llm.api_key` in `config.php`): unmatched questions are then sent to an LLM. Only the question text is sent, never marks, names or IDs. It is off by default.

It answers: problematic course, risk level, why (top drivers), predicted final mark, each assessment, attendance, advisor, lecturer, best course, what-if scenarios (*"What if I score 80 in projects?"* re-runs the real model), how to improve, study tips, and how the model works. It remembers the course being discussed for follow-ups, refuses to edit data, gives support lines for stress, and shows crisis helplines (Befrienders KL, MIASA, Talian Kasih, 999) for self-harm messages. Check those numbers are current for your campus before launch.

History is saved in `chat_messages`, so it survives reloads. The 🗑 button deletes it. Limits: 500 characters per message, 20 messages per minute. Run `database/schema.sql` again to add the new table (it is idempotent).

## Pages
`index.php` login/sign-up · `lecturer.php` overview, my courses, add marks, CSV import/export, what-if diagnostic · `advisor.php` advisees + notes ·
`student.php` own report, enroll course + chat assistant · `profile.php` edit profile / password · `api/*.php` JSON endpoints · `tools/*.php` command-line helpers.

