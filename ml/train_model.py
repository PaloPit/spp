#!/usr/bin/env python3
"""
Train the early-warning model for the Student Performance Prediction system.

    pip install -r ml/requirements.txt
    python ml/train_model.py --csv Students_Performance_Dataset.csv

What it does
  * Target  : risk class derived from the final Grade  (default, as in the team's notebook: D/F -> High, C -> Medium, A/B -> Low; --labels original: F High, D Medium, A/B/C Low).
  * Inputs  : the five assessment scores known BEFORE the final exam
              (midterm, assignments, quizzes, participation, projects).
              Final_Score / Total_Score / Grade are never used as inputs: Total_Score is an exact
              weighted sum that includes the final exam, so using it would be label leakage.
  * Model   : multinomial logistic regression (calibrated probabilities, fully explainable) plus a
              ridge regression that predicts the final total mark. Both are exported as plain JSON
              so PHP can run them directly - no Python is needed on the web server.
  * Compares against Random Forest and Gradient Boosting, tests whether attendance / study hours /
    stress / sleep help, tunes the High/Medium decision thresholds by cross-validation, and writes
    everything (metrics, confusion matrix, importances) into the model file and a markdown report.
  * Gender, age, family income, parent education are deliberately NOT used.
"""
import argparse, json, os, sys, warnings
from datetime import datetime, timezone

import numpy as np
import pandas as pd
import sklearn
from sklearn.ensemble import GradientBoostingClassifier, RandomForestClassifier
from sklearn.inspection import permutation_importance
from sklearn.linear_model import LogisticRegression, Ridge
from sklearn.metrics import (accuracy_score, balanced_accuracy_score, confusion_matrix, f1_score,
                             log_loss, mean_absolute_error, precision_score, r2_score, recall_score)
from sklearn.model_selection import StratifiedKFold, cross_val_predict, train_test_split
from sklearn.pipeline import make_pipeline
from sklearn.preprocessing import StandardScaler

warnings.filterwarnings("ignore")
SEED = 42

# dataset column -> (feature key, label, valid range)
MODEL_FEATURES = [
    ("Midterm_Score",       "midterm",       "Midterm score",        0, 100),
    ("Assignments_Avg",     "assignments",   "Assignments average",  0, 100),
    ("Quizzes_Avg",         "quizzes",       "Quizzes average",      0, 100),
    ("Participation_Score", "participation", "Participation score",  0, 100),
    ("Projects_Score",      "projects",      "Projects score",       0, 100),
]
EXTRA_COLUMNS = {   # tested, but not used by the model
    "attendance": "Attendance (%)", "study_hours": "Study_Hours_per_Week",
    "stress": "Stress_Level (1-10)", "sleep": "Sleep_Hours_per_Night",
}
RISK_CLASSES = ["High Risk", "Medium Risk", "Low Risk"]
# Grade -> risk class (0 = High, 1 = Medium, 2 = Low). Choose with --labels.
LABEL_SCHEMES = {
    # same definition as the team's workshop notebook: A/B = Low, C = Medium, D/F = High
    "team":     ({"F": 0, "D": 0, "C": 1, "B": 2, "A": 2}, "Risk class from final grade: D/F=High Risk, C=Medium Risk, A/B=Low Risk"),
    # the earlier definition: only F is High, D is Medium, A/B/C are Low
    "original": ({"F": 0, "D": 1, "C": 2, "B": 2, "A": 2}, "Risk class from final grade: F=High Risk, D=Medium Risk, A/B/C=Low Risk"),
}
GRADE_CUTOFFS = {"A": 90, "B": 80, "C": 70, "D": 60}   # verified against the dataset (Grade = f(Total_Score))
WEIGHTS = {"midterm": .15, "final": .25, "assignments": .15, "quizzes": .10, "participation": .05, "projects": .30}


def label_rule(P, a, b):
    """High if P(High) >= a; else Medium if P(High)+P(Medium) >= b; else Low."""
    return np.where(P[:, 0] >= a, 0, np.where(P[:, 0] + P[:, 1] >= b, 1, 2))


def scores(y, pred, proba=None):
    out = {
        "accuracy": accuracy_score(y, pred),
        "balanced_accuracy": balanced_accuracy_score(y, pred),
        "macro_f1": f1_score(y, pred, average="macro"),
        "high_risk_recall": recall_score(y, pred, labels=[0], average=None)[0],
    }
    if proba is not None:
        out["log_loss"] = log_loss(y, proba, labels=[0, 1, 2])
    return {k: round(float(v), 4) for k, v in out.items()}


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--csv", required=True)
    ap.add_argument("--out", default=os.path.join(os.path.dirname(os.path.abspath(__file__)), "models", "risk_model.json"))
    ap.add_argument("--min-high-recall", type=float, default=0.75,
                    help="threshold tuning keeps at least this share of truly failing students flagged High Risk")
    ap.add_argument("--labels", choices=list(LABEL_SCHEMES), default="team",
                    help="how grades map to risk classes (default: team = A/B Low, C Medium, D/F High)")
    args = ap.parse_args()
    grade_to_risk, target_text = LABEL_SCHEMES[args.labels]

    df = pd.read_csv(args.csv)
    need = [c for c, *_ in MODEL_FEATURES] + ["Grade", "Total_Score", "Final_Score"]
    missing = [c for c in need if c not in df.columns]
    if missing:
        sys.exit(f"CSV is missing columns: {missing}")
    df = df.dropna(subset=need).reset_index(drop=True)
    keys = [k for _, k, *_ in MODEL_FEATURES]
    X = df[[c for c, *_ in MODEL_FEATURES]].rename(columns={c: k for c, k, *_ in MODEL_FEATURES})
    y = df["Grade"].map(grade_to_risk).values
    total = df["Total_Score"].values
    print(f"{len(df)} rows; risk distribution:",
          {RISK_CLASSES[i]: round(float((y == i).mean()), 3) for i in range(3)})

    idx = np.arange(len(df))
    # Stratify on the label NAMES (Low/Medium/High), exactly like the team's notebook (train_test_split(..., stratify=<risk_label>)),
    # so both use the very same 4,000 training / 1,000 test students and their results are directly comparable.
    y_names = np.array(["High", "Medium", "Low"])[y]
    tr, te = train_test_split(idx, test_size=0.2, stratify=y_names, random_state=SEED)

    # ---- 1. benchmark: which approach and which inputs? (hold-out test, default argmax decision)
    bench = []
    candidates = {
        "Logistic Regression": lambda: make_pipeline(StandardScaler(), LogisticRegression(max_iter=3000)),
        "Random Forest": lambda: RandomForestClassifier(300, min_samples_leaf=5, random_state=SEED, n_jobs=-1),
        "Gradient Boosting": lambda: GradientBoostingClassifier(random_state=SEED),
    }
    for name, make in candidates.items():
        m = make().fit(X.iloc[tr], y[tr])
        bench.append({"model": name, "inputs": "5 assessment scores",
                      **scores(y[te], m.predict(X.iloc[te]), m.predict_proba(X.iloc[te]))})
    feat_sets = {
        "5 assessment scores": [],
        "+ attendance": ["attendance"],
        "+ attendance, study hours, stress, sleep": list(EXTRA_COLUMNS),
    }
    input_tests = []
    for label, extra in feat_sets.items():
        Xe = X.copy()
        for k in extra:
            Xe[k] = df[EXTRA_COLUMNS[k]].values
        m = make_pipeline(StandardScaler(), LogisticRegression(max_iter=3000)).fit(Xe.iloc[tr], y[tr])
        input_tests.append({"inputs": label, **scores(y[te], m.predict(Xe.iloc[te]), m.predict_proba(Xe.iloc[te]))})

    # ---- 2. tune decision thresholds by cross-validation on the training split only
    clf = make_pipeline(StandardScaler(), LogisticRegression(max_iter=3000))
    P_cv = cross_val_predict(clf, X.iloc[tr], y[tr], cv=StratifiedKFold(5, shuffle=True, random_state=SEED), method="predict_proba")
    best = None
    for a in np.arange(0.06, 0.50, 0.01):
        for b in np.arange(0.20, 0.90, 0.01):
            lab = label_rule(P_cv, a, b)
            hr = recall_score(y[tr], lab, labels=[0], average=None)[0]
            f1 = f1_score(y[tr], lab, average="macro")
            if hr >= args.min_high_recall and (best is None or f1 > best[0]):
                best = (f1, round(float(a), 2), round(float(b), 2))
    _, thr_high, thr_med = best
    print(f"thresholds: High if P(High) >= {thr_high}; Medium if P(High)+P(Medium) >= {thr_med}")

    # ---- 3. honest hold-out evaluation of the final design (fit on train split only)
    clf.fit(X.iloc[tr], y[tr])
    P_te = clf.predict_proba(X.iloc[te])
    lab_te = label_rule(P_te, thr_high, thr_med)
    final_eval = scores(y[te], lab_te, P_te)
    cm = confusion_matrix(y[te], lab_te, labels=[0, 1, 2]).tolist()
    per_class = {RISK_CLASSES[i]: {
        "recall": round(float(recall_score(y[te], lab_te, labels=[i], average=None)[0]), 3),
        "precision": round(float(precision_score(y[te], lab_te, labels=[i], average=None, zero_division=0)[0]), 3),
        "support": int((y[te] == i).sum())} for i in range(3)}
    reg_eval = Ridge(alpha=1.0).fit(X.iloc[tr], total[tr])
    pred_te = reg_eval.predict(X.iloc[te])
    reg_metrics = {"mae": round(float(mean_absolute_error(total[te], pred_te)), 2),
                   "r2": round(float(r2_score(total[te], pred_te)), 3)}
    imp = permutation_importance(clf, X.iloc[te], y[te], scoring="neg_log_loss", n_repeats=20, random_state=SEED)
    importance = {k: round(float(v), 4) for k, v in zip(keys, imp.importances_mean)}

    # ---- 4. refit on ALL rows for deployment (same settings) and export as JSON
    clf.fit(X, y)
    reg = Ridge(alpha=1.0).fit(X, total)
    resid_sd = float(np.std(total - reg.predict(X)))
    scaler, lr = clf[0], clf[-1]
    model = {
        "name": "Early-warning risk model",
        "version": datetime.now(timezone.utc).strftime("%Y%m%d.%H%M"),
        "algorithm": "Multinomial logistic regression + ridge score regression",
        "trained_at": datetime.now(timezone.utc).isoformat(timespec="seconds"),
        "trained_on_rows": int(len(df)),
        "sklearn_version": sklearn.__version__,
        "target": target_text,
        "features": [{"key": k, "label": lbl, "min": lo, "max": hi} for _, k, lbl, lo, hi in MODEL_FEATURES],
        "scaler": {"mean": scaler.mean_.tolist(), "scale": scaler.scale_.tolist()},
        "classifier": {"classes": RISK_CLASSES, "coef": lr.coef_.tolist(), "intercept": lr.intercept_.tolist()},
        "thresholds": {"high": thr_high, "medium_or_worse": thr_med},
        "regressor": {"coef": reg.coef_.tolist(), "intercept": float(reg.intercept_), "residual_sd": round(resid_sd, 3)},
        "grade_cutoffs": GRADE_CUTOFFS,
        "final_weights": WEIGHTS,
        "metrics": {
            "holdout_rows": int(len(te)), "holdout": final_eval, "confusion_matrix": cm,
            "confusion_labels": RISK_CLASSES, "per_class": per_class, "score_regression": reg_metrics,
            "majority_baseline_accuracy": round(float((y[te] == np.bincount(y[tr]).argmax()).mean()), 4),
            "benchmark": bench, "input_tests": input_tests, "permutation_importance": importance,
            "class_balance": {RISK_CLASSES[i]: round(float((y == i).mean()), 4) for i in range(3)},
            "min_high_recall_target": args.min_high_recall,
        },
        "notes": [
            "Inputs are limited to assessments available before the final exam; the final exam is unknown at prediction time.",
            "Attendance, study hours, stress and sleep were tested and added no predictive value in this dataset.",
            "Gender, age, family income and parent education are intentionally excluded.",
        ],
    }
    os.makedirs(os.path.dirname(args.out), exist_ok=True)
    with open(args.out, "w", encoding="utf-8") as f:
        json.dump(model, f, indent=1)
    write_report(model, os.path.join(os.path.dirname(args.out), "..", "TRAINING_REPORT.md"))
    print("hold-out:", final_eval)
    print("saved", args.out)


def pct(v): return f"{v * 100:.1f}%"


def write_report(m, path):
    me = m["metrics"]; h = me["holdout"]
    L = [f"# Model training report", "",
         f"- Trained: {m['trained_at']} on {m['trained_on_rows']} students (scikit-learn {m['sklearn_version']})",
         f"- Algorithm: {m['algorithm']}", f"- Target: {m['target']}",
         f"- Inputs: {', '.join(f['label'] for f in m['features'])}",
         f"- Decision rule: **High Risk** if P(High) ≥ {m['thresholds']['high']}; else **Medium Risk** if P(High)+P(Medium) ≥ {m['thresholds']['medium_or_worse']}; else Low Risk", "",
         f"## Hold-out result ({me['holdout_rows']} unseen students)", "",
         f"| Metric | Value |", "|---|---|",
         f"| Accuracy | {pct(h['accuracy'])} (always guessing the majority class: {pct(me['majority_baseline_accuracy'])}) |",
         f"| Balanced accuracy | {pct(h['balanced_accuracy'])} |", f"| Macro F1 | {h['macro_f1']} |",
         f"| High-risk recall | {pct(h['high_risk_recall'])} |", f"| Log loss | {h['log_loss']} |",
         f"| Predicted final mark (MAE / R²) | ±{me['score_regression']['mae']} marks / {me['score_regression']['r2']} |", "",
         "### Per class", "", "| Class | Recall | Precision | Students |", "|---|---|---|---|"]
    for k, v in me["per_class"].items():
        L.append(f"| {k} | {pct(v['recall'])} | {pct(v['precision'])} | {v['support']} |")
    L += ["", "### Confusion matrix (rows = actual, columns = predicted)", "",
          "| | " + " | ".join(me["confusion_labels"]) + " |", "|---|---|---|---|"]
    for lbl, row in zip(me["confusion_labels"], me["confusion_matrix"]):
        L.append(f"| {lbl} | " + " | ".join(str(x) for x in row) + " |")
    L += ["", "## Model comparison (hold-out, plain argmax)", "", "| Model | Accuracy | Balanced acc. | Macro F1 | High recall | Log loss |", "|---|---|---|---|---|---|"]
    for b in me["benchmark"]:
        L.append(f"| {b['model']} | {pct(b['accuracy'])} | {pct(b['balanced_accuracy'])} | {b['macro_f1']} | {pct(b['high_risk_recall'])} | {b['log_loss']} |")
    L += ["", "## Do extra inputs help? (logistic regression)", "", "| Inputs | Accuracy | Balanced acc. | Log loss |", "|---|---|---|---|"]
    for t in me["input_tests"]:
        L.append(f"| {t['inputs']} | {pct(t['accuracy'])} | {pct(t['balanced_accuracy'])} | {t['log_loss']} |")
    L += ["", "## Permutation importance (log-loss increase when shuffled)", ""]
    for k, v in sorted(me["permutation_importance"].items(), key=lambda kv: -kv[1]):
        L.append(f"- {k}: {v}")
    L += ["", "## Notes", ""] + [f"- {n}" for n in m["notes"]]
    with open(path, "w", encoding="utf-8") as f:
        f.write("\n".join(L) + "\n")


if __name__ == "__main__":
    main()
