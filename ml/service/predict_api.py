"""Prediction service for the Intelligent Student Performance Prediction System.

Loads the tuned Random Forest trained in model_training.ipynb and answers
risk predictions over HTTP, so the PHP backend can use the model without
running Python itself.

PHP sends:   POST /predict   {"midterm_score": 62, "assignment_avg": 70, ...}
Flask sends: {"risk": "High", "probabilities": {"High": 0.617, ...}, "model": ...}

Run (development):  python predict_api.py
Run (demo/live):    waitress-serve --host=127.0.0.1 --port=5000 predict_api:app
"""
import math
from pathlib import Path

import joblib
import pandas as pd
from flask import Flask, jsonify, request

# The model file sits in outputs/ next to this script. Change MODEL_PATH if
# you move it. Only ever load a .joblib file your team created: loading one
# runs Python code from inside the file.
MODEL_PATH = Path(__file__).resolve().parent / "outputs" / "random_forest_tuned.joblib"

# Same five inputs, same names and same order as in model_training.ipynb.
FEATURES = [
    "midterm_score",
    "assignment_avg",
    "quiz_avg",
    "participation_score",
    "projects_score",
]

model = joblib.load(MODEL_PATH)

# Fail at startup, not on the first request, if the file is not the model
# this service was written for (for example, a model trained on other inputs).
if list(model.feature_names_in_) != FEATURES:
    raise RuntimeError(
        f"Model expects {list(model.feature_names_in_)}, but this service sends {FEATURES}. "
        "Retrain the model or update FEATURES so they match."
    )

app = Flask(__name__)
app.config["MAX_CONTENT_LENGTH"] = 2 * 1024   # one student's marks is tiny; refuse anything bigger


def read_marks(data):
    """Check the request body and return the five marks, or an error message."""
    if not isinstance(data, dict):
        return None, "Send a JSON object with the five marks."

    missing = [name for name in FEATURES if name not in data]
    if missing:
        return None, f"Missing marks: {', '.join(missing)}"

    marks = {}
    for name in FEATURES:
        value = data[name]
        # bool is a kind of int in Python, so reject it explicitly
        if isinstance(value, bool) or not isinstance(value, (int, float)):
            return None, f"{name} must be a number."
        if math.isnan(value) or not 0 <= value <= 100:
            return None, f"{name} must be between 0 and 100."
        marks[name] = float(value)
    return marks, None


@app.get("/health")
def health():
    """Lets PHP (or you) check the service is up before relying on it."""
    return jsonify(status="ok", model=MODEL_PATH.name)


@app.post("/predict")
def predict():
    marks, error = read_marks(request.get_json(silent=True))
    if error:
        return jsonify(error=error), 400

    student = pd.DataFrame([marks], columns=FEATURES)
    probabilities = model.predict_proba(student)[0]
    by_class = {label: round(float(p), 3) for label, p in zip(model.classes_, probabilities)}

    return jsonify(
        risk=str(model.predict(student)[0]),   # Low, Medium or High
        probabilities=by_class,                 # model estimates, not certainties
        model=MODEL_PATH.name,
    )


if __name__ == "__main__":
    # 127.0.0.1 = only programs on this same computer (your PHP) can reach it.
    # Never switch debug to True outside your own laptop: Flask's debug page
    # lets anyone who can open it run code on the machine.
    app.run(host="127.0.0.1", port=5000, debug=False)
