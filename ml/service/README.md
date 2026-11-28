# Optional prediction service (Flask)

The team's `predict_api.py` serves the tuned Random Forest over HTTP; `predict_risk.php` is the team's standalone PHP client for it.
The website does **not** need this: by default PHP runs the exported forest itself (see the Machine learning section of the main README).
Use the service only if you want predictions to come from the original `.joblib` file, on a host that can run Python.

1. `pip install -r requirements.txt` (the scikit-learn version must match the one that trained the model).
2. Copy the notebook's `outputs/random_forest_tuned.joblib` to `ml/service/outputs/random_forest_tuned.joblib` (not included: 20 MB). Only load a `.joblib` your own team made.
3. `python predict_api.py` (development) or `waitress-serve --host=127.0.0.1 --port=5000 predict_api:app`.
4. In `config.php` set `'ml' => ['driver' => 'service', 'service_url' => 'http://127.0.0.1:5000']`.

If the service is down the website falls back to the built-in forest. Keep the service on 127.0.0.1 (never expose it to the internet: it has no login).
