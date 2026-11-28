"""Turn the team's trained Random Forest into the files the website reads.

The team trains in ml/model_training.ipynb, which saves outputs/random_forest_tuned.joblib. PHP cannot open a
.joblib file, so this script converts the forest into plain numbers that PHP evaluates directly (no Python on the web
server) and writes the metadata the dashboards and the chatbot show:

    ml/models/random_forest.bin   the 300 trees (compact binary; every split threshold and leaf kept exactly)
    ml/models/risk_model.json     name, version, honest hold-out metrics, a ridge regression for the predicted final
                                  mark, the cohort means and the weights used for the "why this prediction" drivers

Run from the project root:

    python ml/export_forest.py --rf path/to/outputs/random_forest_tuned.joblib \
        [--comparison path/to/outputs/model_comparison.csv] [--test-split path/to/outputs/test_split.csv]

Only open a .joblib file your own team made: loading one runs Python code. Use the same scikit-learn version that trained
it (see ml/service/requirements.txt).
"""
from __future__ import annotations

import argparse
import hashlib
import json
import struct
from datetime import datetime, timezone
from pathlib import Path

import joblib
import numpy as np
import pandas as pd
import sklearn
from sklearn.inspection import permutation_importance
from sklearn.linear_model import Ridge
from sklearn.metrics import (accuracy_score, balanced_accuracy_score, confusion_matrix, f1_score, log_loss,
                             mean_absolute_error, precision_recall_fscore_support, r2_score)
from sklearn.model_selection import train_test_split

ROOT = Path(__file__).resolve().parent
SEED = 42

# notebook column name -> key the website uses -> label shown to people
FEATURES = [
    ("midterm_score", "midterm", "Midterm score"),
    ("assignment_avg", "assignments", "Assignments average"),
    ("quiz_avg", "quizzes", "Quizzes average"),
    ("participation_score", "participation", "Participation score"),
    ("projects_score", "projects", "Projects score"),
]
RAW_COLUMNS = {"midterm_score": "Midterm_Score", "assignment_avg": "Assignments_Avg", "quiz_avg": "Quizzes_Avg",
               "participation_score": "Participation_Score", "projects_score": "Projects_Score"}
GRADE_TO_RISK = {"A": "Low", "B": "Low", "C": "Medium", "D": "High", "F": "High"}   # same as the notebook
RISK_NAME = {"High": "High Risk", "Medium": "Medium Risk", "Low": "Low Risk"}
SITE_ORDER = ["High", "Medium", "Low"]            # order used in the dashboards and the database columns

# binary layout, little endian:
#   header  : 4s magic "SPPF", u32 version, u32 trees, u32 nodes, u32 leaves, u32 features, u32 classes
#   roots   : u32 x trees                (index of each tree's first node)
#   nodes   : (i8 feature, f8 threshold, u32 left, u32 right) x nodes    feature -1 = leaf, then `left` = leaf number
#   leaves  : f8 x (leaves x classes)    class probabilities of each leaf, in the forest's class order
MAGIC = b"SPPF"
NODE_BYTES = 1 + 8 + 4 + 4


def load_data(csv: Path):
    raw = pd.read_csv(csv).dropna(how="all")
    grade = raw["Grade"].astype("string").str.strip().str.upper()
    df = pd.DataFrame({k: pd.to_numeric(raw[v]) for k, v in RAW_COLUMNS.items()})
    df["total_score"] = pd.to_numeric(raw["Total_Score"])
    df["risk_label"] = grade.map(GRADE_TO_RISK).astype(str)
    return df


def export_forest(rf, path: Path) -> dict:
    trees = [e.tree_ for e in rf.estimators_]
    n_classes = len(rf.classes_)
    nodes = sum(t.node_count for t in trees)
    leaves = sum(int((t.children_left == -1).sum()) for t in trees)
    rec = np.dtype([("f", "i1"), ("t", "<f8"), ("l", "<u4"), ("r", "<u4")])
    assert rec.itemsize == NODE_BYTES
    node_arr = np.zeros(nodes, dtype=rec)
    leaf_arr = np.zeros((leaves, n_classes), dtype="<f8")
    roots, base, leaf_no = [], 0, 0
    for t in trees:
        n = t.node_count
        roots.append(base)
        left, right = t.children_left, t.children_right
        is_leaf = left == -1
        sl = slice(base, base + n)
        node_arr["f"][sl] = np.where(is_leaf, -1, t.feature)
        node_arr["t"][sl] = np.where(is_leaf, 0.0, t.threshold)
        node_arr["l"][sl] = np.where(is_leaf, 0, left + base)
        node_arr["r"][sl] = np.where(is_leaf, 0, right + base)
        idx = np.flatnonzero(is_leaf)
        value = t.value[idx, 0, :]
        leaf_arr[leaf_no:leaf_no + len(idx)] = value / value.sum(axis=1, keepdims=True)   # = DecisionTree.predict_proba
        node_arr["l"][base + idx] = np.arange(leaf_no, leaf_no + len(idx))
        leaf_no += len(idx)
        base += n
    assert leaf_no == leaves
    with open(path, "wb") as f:
        f.write(struct.pack("<4sIIIIII", MAGIC, 1, len(trees), nodes, leaves, rf.n_features_in_, n_classes))
        f.write(np.asarray(roots, dtype="<u4").tobytes())
        f.write(node_arr.tobytes())
        f.write(leaf_arr.tobytes())
    data = path.read_bytes()
    return {"file": path.name, "bytes": len(data), "sha256": hashlib.sha256(data).hexdigest(),
            "trees": len(trees), "nodes": nodes, "leaves": leaves}


def main() -> None:
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--rf", required=True, type=Path, help="random_forest_tuned.joblib from the notebook")
    ap.add_argument("--csv", type=Path, default=ROOT / "data" / "Students_Performance_Dataset.csv")
    ap.add_argument("--comparison", type=Path, help="the notebook's model_comparison.csv (adds the 3-model table)")
    ap.add_argument("--test-split", type=Path, help="the notebook's test_split.csv (checked against the split rebuilt here)")
    ap.add_argument("--out", type=Path, default=ROOT / "models")
    args = ap.parse_args()
    args.out.mkdir(parents=True, exist_ok=True)

    rf = joblib.load(args.rf)
    cols = [f[0] for f in FEATURES]
    if list(rf.feature_names_in_) != cols:
        raise SystemExit(f"The forest expects {list(rf.feature_names_in_)}, this exporter sends {cols}.")
    if list(rf.classes_) != ["High", "Low", "Medium"]:
        raise SystemExit(f"Unexpected classes {list(rf.classes_)}.")

    df = load_data(args.csv)
    X, y = df[cols], df["risk_label"]
    # exactly the notebook's split call, so these are the very same 4,000 / 1,000 students
    X_tr, X_te, y_tr, y_te = train_test_split(X, y, test_size=0.20, random_state=SEED, stratify=y)
    if args.test_split:
        ts = pd.read_csv(args.test_split)
        same = len(ts) == len(X_te) and np.allclose(ts[cols].to_numpy(), X_te[cols].to_numpy())
        if not same:
            raise SystemExit("The rebuilt test split differs from the notebook's test_split.csv - is this the same dataset?")
        print("Test split matches the notebook's test_split.csv")

    # ---- honest evaluation on the 1,000 unseen students -----------------------------------------------------------
    proba = rf.predict_proba(X_te)
    pred = rf.classes_[proba.argmax(axis=1)]
    assert (pred == rf.predict(X_te)).all()
    labels_site = SITE_ORDER
    cm = confusion_matrix(y_te, pred, labels=labels_site)
    prec, rec, _, sup = precision_recall_fscore_support(y_te, pred, labels=labels_site, zero_division=0)
    per_class = {RISK_NAME[l]: {"recall": round(float(rec[i]), 3), "precision": round(float(prec[i]), 3), "support": int(sup[i])}
                 for i, l in enumerate(labels_site)}
    holdout = {
        "accuracy": round(float(accuracy_score(y_te, pred)), 4),
        "balanced_accuracy": round(float(balanced_accuracy_score(y_te, pred)), 4),
        "macro_f1": round(float(f1_score(y_te, pred, average="macro")), 4),
        "high_risk_recall": per_class["High Risk"]["recall"],
        "high_risk_precision": per_class["High Risk"]["precision"],
        "log_loss": round(float(log_loss(y_te, proba, labels=list(rf.classes_))), 4),
    }
    print("Hold-out:", holdout)

    # ---- predicted final mark: ridge regression on the same five inputs, trained on the same 4,000 students ------
    reg = Ridge(alpha=1.0).fit(X_tr, df.loc[X_tr.index, "total_score"])
    err = df.loc[X_te.index, "total_score"] - reg.predict(X_te)
    score_regression = {"mae": round(float(mean_absolute_error(df.loc[X_te.index, "total_score"], reg.predict(X_te))), 2),
                        "r2": round(float(r2_score(df.loc[X_te.index, "total_score"], reg.predict(X_te))), 3)}
    resid_sd = float(np.std(df.loc[X_tr.index, "total_score"] - reg.predict(X_tr)))

    # ---- how much the forest relies on each assessment -------------------------------------------------------------
    perm = permutation_importance(rf, X_te, y_te, scoring="f1_macro", n_repeats=10, random_state=SEED, n_jobs=-1)
    permutation = {FEATURES[i][1]: round(float(perm.importances_mean[i]), 4) for i in range(len(FEATURES))}
    imp = rf.feature_importances_
    driver_weights = {FEATURES[i][1]: round(float(imp[i] / imp.max()), 4) for i in range(len(FEATURES))}

    # ---- the three-model table from the notebook (Random Forest is the one deployed) -------------------------------
    benchmark = []
    if args.comparison:
        for _, r in pd.read_csv(args.comparison).iterrows():
            benchmark.append({"model": r["Model"], "inputs": "5 assessment scores", "accuracy": float(r["Accuracy"]),
                              "macro_f1": float(r["Macro F1"]), "high_risk_recall": float(r["High Recall"]),
                              "high_risk_precision": float(r["High Precision"])})

    forest = export_forest(rf, args.out / "random_forest.bin")
    forest["classes"] = [RISK_NAME[c] for c in rf.classes_]          # the forest's own class order
    scaler = StandardScalerLike(X_tr)
    now = datetime.now(timezone.utc)
    trained_at = datetime.fromtimestamp(args.rf.stat().st_mtime, timezone.utc)
    model = {
        "name": "Early-warning risk model",
        "version": now.strftime("%Y%m%d.%H%M") + "-rf",
        "algorithm": f"Random Forest ({len(rf.estimators_)} trees) + ridge score regression",
        "model_type": "forest",
        "trained_at": trained_at.isoformat(timespec="seconds"),
        "trained_on_rows": int(len(X_tr)),
        "sklearn_version": sklearn.__version__,
        "target": "Risk class from final grade: D/F=High Risk, C=Medium Risk, A/B=Low Risk",
        "features": [{"key": k, "label": l, "min": 0, "max": 100} for _, k, l in FEATURES],
        "scaler": scaler,
        "forest": forest,
        "driver_weights": driver_weights,
        "regressor": {"coef": [float(c) for c in reg.coef_], "intercept": float(reg.intercept_), "residual_sd": round(resid_sd, 3)},
        "grade_cutoffs": {"A": 90, "B": 80, "C": 70, "D": 60},
        "final_weights": {"midterm": .15, "final": .25, "assignments": .15, "quizzes": .10, "participation": .05, "projects": .30},
        "metrics": {
            "holdout_rows": int(len(X_te)), "holdout": holdout,
            "confusion_matrix": cm.tolist(), "confusion_labels": [RISK_NAME[l] for l in labels_site],
            "per_class": per_class, "score_regression": score_regression,
            "majority_baseline_accuracy": round(float(y_te.value_counts(normalize=True).max()), 3),
            "benchmark": benchmark, "permutation_importance": permutation,
            "class_balance": {RISK_NAME[l]: round(float((y == l).mean()), 4) for l in labels_site},
        },
        "notes": [
            "Inputs are limited to assessments available before the final exam; the final exam is unknown at prediction time.",
            "Gender, age, family income, parent education, attendance and study hours are not used.",
            "The risk level is the class the forest votes for. The predicted final mark comes from a separate ridge regression.",
            "The 'why this prediction' factors weigh how far each mark is from the cohort average by how much the forest relies on that assessment.",
        ],
    }
    (args.out / "risk_model.json").write_text(json.dumps(model, indent=1), encoding="utf-8")
    print(f"Wrote {args.out / 'risk_model.json'} and {args.out / forest['file']} ({forest['bytes'] / 1e6:.1f} MB)")


def StandardScalerLike(X: pd.DataFrame) -> dict:
    return {"mean": [float(v) for v in X.mean()], "scale": [float(v) for v in X.std(ddof=0)]}


if __name__ == "__main__":
    main()
