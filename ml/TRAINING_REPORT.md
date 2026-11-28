# Model training report

Model: tuned **Random Forest** (300 trees, `max_depth=None`, `min_samples_leaf=1`, `min_samples_split=10`, `class_weight="balanced"`), trained in
`ml/model_training.ipynb` on the Students Performance Dataset (5,000 students). The notebook also trains a Decision Tree and a KNN for comparison.

## Setup
- **Inputs (5):** midterm, assignments, quizzes, participation, projects. Everything known before the final exam. Names, IDs, gender, age, income, attendance and study hours are not used.
- **Labels:** A/B = Low Risk, C = Medium Risk, D/F = High Risk (46.1% Medium, 40.8% High, 13.1% Low).
- **Split:** 80% / 20% (4,000 / 1,000 students), stratified on the risk label, `random_state=42`.
- **Tuning:** `GridSearchCV`, 5-fold stratified cross-validation on the training rows only, scored on macro F1.

## Results on the 1,000 unseen students
| Model | Accuracy | Macro F1 | High recall | High precision | Low recall |
|---|---|---|---|---|---|
| **Random Forest (deployed)** | 0.636 | 0.614 | **0.723** | 0.728 | 0.611 |
| Decision Tree | 0.580 | 0.560 | 0.652 | 0.706 | 0.618 |
| KNN | 0.657 | 0.613 | 0.701 | 0.741 | 0.412 |

Always guessing the biggest class (Medium) scores 0.461. High recall = the share of students who really end with a D or F that the model flags High Risk; High precision = the share of High Risk flags that are right.

Confusion matrix of the Random Forest (rows = actual, columns = predicted):

| | High | Medium | Low |
|---|---|---|---|
| **High** (408) | 295 | 111 | 2 |
| **Medium** (461) | 108 | 261 | 92 |
| **Low** (131) | 2 | 49 | 80 |

Which assessments the forest relies on (drop in macro F1 when the mark is shuffled, test students): projects 0.196, midterm 0.065, assignments 0.056, participation 0.018, quizzes 0.016.

## Predicted final mark
The forest predicts a risk class, not a mark. The predicted final mark shown in the app comes from a separate ridge regression on the same five inputs and the same 4,000 training students:
typical error (MAE) 3.7 marks, R² 0.64 on the 1,000 test students. It cannot know the final exam, which is 25% of the grade.

## How the website runs the model
`ml/export_forest.py` converts the trained forest to `ml/models/random_forest.bin`; PHP walks the 300 trees (233,626 nodes) itself. Checked against scikit-learn on 25,005 inputs
(all 5,000 dataset rows, random marks, and marks placed on and just beside real split thresholds): identical risk class every time, largest probability difference 2.2e-16.
One prediction takes about 0.5 ms in PHP. The "why this prediction" factors are not part of the forest; they weigh each mark's distance from the cohort average by how much the forest relies on that assessment.

## Caveats
- The grade is a fixed weighted sum of the marks (projects 30%, midterm 15%, final 25%, ...), which is why projects and the midterm predict so well. Expect lower accuracy on real data.
- The five inputs are only usable if those marks are known before the final exam; confirm this for your course timeline.
- Read the risk level as a prompt for a conversation, not a verdict.
