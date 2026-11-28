# Model training report

- Trained: 2026-11-12T21:27:18+00:00 on 5000 students (scikit-learn 1.9.1)
- Algorithm: Multinomial logistic regression + ridge score regression
- Target: Risk class from final grade: D/F=High Risk, C=Medium Risk, A/B=Low Risk
- Inputs: Midterm score, Assignments average, Quizzes average, Participation score, Projects score
- Decision rule: **High Risk** if P(High) ≥ 0.44; else **Medium Risk** if P(High)+P(Medium) ≥ 0.57; else Low Risk

## Hold-out result (1000 unseen students)

| Metric | Value |
|---|---|
| Accuracy | 67.6% (always guessing the majority class: 46.1%) |
| Balanced accuracy | 63.0% |
| Macro F1 | 0.6357 |
| High-risk recall | 77.9% |
| Log loss | 0.6486 |
| Predicted final mark (MAE / R²) | ±3.74 marks / 0.642 |

### Per class

| Class | Recall | Precision | Students |
|---|---|---|---|
| High Risk | 77.9% | 73.8% | 408 |
| Medium Risk | 64.4% | 65.0% | 461 |
| Low Risk | 46.6% | 54.5% | 131 |

### Confusion matrix (rows = actual, columns = predicted)

| | High Risk | Medium Risk | Low Risk |
|---|---|---|---|
| High Risk | 318 | 90 | 0 |
| Medium Risk | 113 | 297 | 51 |
| Low Risk | 0 | 70 | 61 |

## Model comparison (hold-out, plain argmax)

| Model | Accuracy | Balanced acc. | Macro F1 | High recall | Log loss |
|---|---|---|---|---|---|
| Logistic Regression | 68.2% | 62.0% | 0.6334 | 73.8% | 0.6486 |
| Random Forest | 65.7% | 58.8% | 0.6023 | 71.3% | 0.6749 |
| Gradient Boosting | 66.3% | 59.6% | 0.6108 | 71.8% | 0.6793 |

## Do extra inputs help? (logistic regression)

| Inputs | Accuracy | Balanced acc. | Log loss |
|---|---|---|---|
| 5 assessment scores | 68.2% | 62.0% | 0.6486 |
| + attendance | 68.1% | 62.1% | 0.6491 |
| + attendance, study hours, stress, sleep | 67.8% | 61.7% | 0.6503 |

## Permutation importance (log-loss increase when shuffled)

- projects: 0.5972
- midterm: 0.189
- assignments: 0.1404
- participation: 0.0646
- quizzes: 0.0606

## Notes

- Inputs are limited to assessments available before the final exam; the final exam is unknown at prediction time.
- Attendance, study hours, stress and sleep were tested and added no predictive value in this dataset.
- Gender, age, family income and parent education are intentionally excluded.
