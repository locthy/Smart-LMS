"""CatBoost + TreeSHAP inference engine for student academic risk prediction."""
from __future__ import annotations

import json
import os
from pathlib import Path
from typing import Any

import numpy as np
import shap
from catboost import CatBoostClassifier

from .schemas import (
    FEATURE_COLUMNS,
    RiskPredictRequest,
    RiskPredictResponse,
    TopFeatureContribution,
)

DEFAULT_MODEL_DIR = Path(__file__).resolve().parents[2] / "models" / "early_warning"


class ModelNotLoadedError(RuntimeError):
    """Raised when inference is requested before a trained CatBoost model is available."""


class RiskPredictor:
    """Stateless CatBoost classifier + TreeSHAP explainer."""

    def __init__(self, model_dir: Path | None = None) -> None:
        env_dir = (os.getenv("EARLY_WARNING_MODEL_DIR") or os.getenv("RISK_MODEL_DIR", "")).strip()
        self.model_dir = Path(env_dir) if env_dir else (model_dir or DEFAULT_MODEL_DIR)
        self.model_path = self.model_dir / "catboost_risk.cbm"
        self.meta_path = self.model_dir / "model_meta.json"
        self.model: CatBoostClassifier | None = None
        self.explainer: shap.TreeExplainer | None = None
        self.model_version: str = "untrained"
        self.features: list[str] = list(FEATURE_COLUMNS)
        self._load_if_exists()

    def _load_if_exists(self) -> None:
        if not self.model_path.exists():
            return
        clf = CatBoostClassifier()
        clf.load_model(str(self.model_path))
        self.model = clf
        self.explainer = shap.TreeExplainer(clf)
        if self.meta_path.exists():
            meta = json.loads(self.meta_path.read_text(encoding="utf-8"))
            self.model_version = str(meta.get("model_version", "catboost_treeshap_v1"))
            if isinstance(meta.get("features"), list) and meta["features"]:
                self.features = [str(f) for f in meta["features"]]
        else:
            self.model_version = "catboost_treeshap_v1"

    @property
    def is_loaded(self) -> bool:
        return self.model is not None and self.explainer is not None

    @staticmethod
    def _classify(score: float, threshold: float) -> str:
        borderline_floor = max(0.25, threshold * 0.6)
        if score >= threshold:
            return "at_risk"
        if score >= borderline_floor:
            return "borderline"
        return "safe"

    @staticmethod
    def _extract_positive_shap(shap_vals: Any, n_rows: int, n_cols: int) -> np.ndarray:
        arr = np.asarray(shap_vals)
        if isinstance(shap_vals, list):
            # Binary classifier may return [neg_class, pos_class]
            arr = np.asarray(shap_vals[-1])
        if arr.ndim == 3:
            # Shape (n_rows, n_cols, 2) -> positive class index 1
            arr = arr[:, :, -1]
        if arr.ndim == 1:
            arr = arr.reshape(1, -1)
        return arr[:n_rows, :n_cols]

    def predict_batch(self, requests: list[RiskPredictRequest]) -> list[RiskPredictResponse]:
        if not self.is_loaded or self.model is None or self.explainer is None:
            raise ModelNotLoadedError(
                f"Trained CatBoost model not found at '{self.model_path}'. "
                "Run `python -m modules.early_warning.train` to train the model first."
            )

        rows = [
            [float(getattr(req, col)) for col in self.features]
            for req in requests
        ]
        x = np.asarray(rows, dtype=np.float64)

        probs = self.model.predict_proba(x)[:, 1]
        raw_shap = self.explainer.shap_values(x)
        shap_matrix = self._extract_positive_shap(raw_shap, len(requests), len(self.features))

        expected = self.explainer.expected_value
        if isinstance(expected, (list, tuple, np.ndarray)):
            base_value = float(np.asarray(expected).ravel()[-1])
        else:
            base_value = float(expected)

        responses: list[RiskPredictResponse] = []
        for idx, req in enumerate(requests):
            score = round(float(probs[idx]), 4)
            risk_level = self._classify(score, req.risk_threshold)

            contribs: dict[str, float] = {}
            ranked: list[TopFeatureContribution] = []
            for col_idx, col_name in enumerate(self.features):
                sv = round(float(shap_matrix[idx, col_idx]), 6)
                contribs[col_name] = sv
                ranked.append(
                    TopFeatureContribution(
                        feature=col_name,
                        value=round(float(x[idx, col_idx]), 4),
                        shap_value=sv,
                    )
                )

            ranked.sort(key=lambda item: abs(item.shap_value), reverse=True)
            responses.append(
                RiskPredictResponse(
                    user_id=req.user_id,
                    course_id=req.course_id,
                    risk_level=risk_level,  # type: ignore[arg-type]
                    risk_score=score,
                    model_version=self.model_version,
                    shap_base_value=round(base_value, 6),
                    shap_contributions=contribs,
                    top_features=ranked[:3],
                )
            )

        return responses
