"""End-to-end tests of the /early-warning endpoints through the FastAPI app."""
from __future__ import annotations

import json
from pathlib import Path

import numpy as np
import pytest
from catboost import CatBoostClassifier
from fastapi.testclient import TestClient

from main import app
from modules.early_warning.predictor import RiskPredictor
from modules.early_warning.router import get_predictor
from modules.early_warning.schemas import FEATURE_COLUMNS


@pytest.fixture()
def trained_client(tmp_path: Path, monkeypatch: pytest.MonkeyPatch):
    """Train a tiny deterministic CatBoost model in tmp_path and mount it on the app."""
    rng = np.random.default_rng(42)
    n = 40
    # Synthetic linearly separable patterns for test verification only.
    x_safe = np.column_stack([
        rng.uniform(0.2, 0.8, n // 2),   # course_progress
        np.full(n // 2, 15.0),           # total_weeks
        rng.integers(0, 3, n // 2),      # max_consecutive_days_without_access
        rng.uniform(3.0, 6.0, n // 2),   # days_with_logs_avg
        rng.integers(0, 2, n // 2),      # first_log_days_diff
        np.zeros(n // 2),                # missed_assigns
        rng.uniform(0.0, 2.0, n // 2),   # delay_avg
        rng.uniform(75.0, 98.0, n // 2), # quiz_avg_score
        rng.uniform(-5.0, 5.0, n // 2),  # quiz_drop_pct
    ])
    x_risk = np.column_stack([
        rng.uniform(0.2, 0.8, n // 2),
        np.full(n // 2, 15.0),
        rng.integers(10, 25, n // 2),
        rng.uniform(0.0, 1.0, n // 2),
        rng.integers(5, 14, n // 2),
        rng.integers(2, 5, n // 2),
        rng.uniform(24.0, 72.0, n // 2),
        rng.uniform(15.0, 45.0, n // 2),
        rng.uniform(15.0, 40.0, n // 2),
    ])
    x = np.vstack([x_safe, x_risk])
    y = np.array([0] * (n // 2) + [1] * (n // 2))

    clf = CatBoostClassifier(iterations=30, depth=4, random_seed=42, verbose=False)
    clf.fit(x, y)
    clf.save_model(str(tmp_path / "catboost_risk.cbm"))
    (tmp_path / "model_meta.json").write_text(
        json.dumps({"model_version": "test_cb_v1", "features": FEATURE_COLUMNS}),
        encoding="utf-8",
    )

    monkeypatch.setenv("EARLY_WARNING_API_KEY", "test-risk-key")
    predictor = RiskPredictor(model_dir=tmp_path)
    app.dependency_overrides[get_predictor] = lambda: predictor
    try:
        yield TestClient(app)
    finally:
        app.dependency_overrides.clear()


def test_risk_auth_and_status(trained_client: TestClient):
    assert trained_client.get("/early-warning/status").status_code == 401
    r = trained_client.get("/early-warning/status", headers={"X-API-Key": "test-risk-key"})
    assert r.status_code == 200
    body = r.json()
    assert body["model_loaded"] is True
    assert body["model_version"] == "test_cb_v1"


def test_early_warning_predict_and_batch_treeshap(trained_client: TestClient):
    headers = {"X-API-Key": "test-risk-key"}
    at_risk_payload = {
        "user_id": 15,
        "course_id": 2,
        "current_week": 8,
        "total_weeks": 15,
        "course_progress": 0.5333,
        "max_consecutive_days_without_access": 21,
        "days_with_logs_avg": 0.25,
        "first_log_days_diff": 10,
        "missed_assigns": 3,
        "delay_avg": 48.0,
        "quiz_avg_score": 25.0,
        "quiz_drop_pct": 30.0,
        "risk_threshold": 0.5,
    }
    safe_payload = {
        "user_id": 1,
        "course_id": 2,
        "current_week": 8,
        "total_weeks": 15,
        "course_progress": 0.5333,
        "max_consecutive_days_without_access": 1,
        "days_with_logs_avg": 4.5,
        "first_log_days_diff": 0,
        "missed_assigns": 0,
        "delay_avg": 0.0,
        "quiz_avg_score": 92.0,
        "quiz_drop_pct": 0.0,
        "risk_threshold": 0.5,
    }

    r1 = trained_client.post("/early-warning/predict", headers=headers, json=at_risk_payload)
    assert r1.status_code == 200
    d1 = r1.json()
    assert d1["risk_level"] == "at_risk"
    assert d1["risk_score"] >= 0.5
    assert len(d1["top_features"]) == 3
    assert set(d1["shap_contributions"].keys()) == set(FEATURE_COLUMNS)

    r_batch = trained_client.post(
        "/early-warning/predict-batch",
        headers=headers,
        json={"items": [safe_payload, at_risk_payload]},
    )
    assert r_batch.status_code == 200
    preds = r_batch.json()["predictions"]
    assert len(preds) == 2
    assert preds[0]["risk_level"] == "safe"
    assert preds[1]["risk_level"] == "at_risk"
