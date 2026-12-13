"""Offline training and benchmarking for CatBoost + TreeSHAP, XGBoost, and MLP baseline.

Supports:
  - OULAD (Open University Learning Analytics Dataset) — primary benchmark:
    https://analyse.kmi.open.ac.uk/open_dataset
  - University of Oviedo Moodle dataset (Riestra-Gonzalez et al., 2021) — legacy reference:
    https://github.com/moisesriestra/moodle-early-performance-prediction

Usage:
    python -m modules.early_warning.train --dataset oulad --data-dir data/oulad
    python -m modules.early_warning.train --dataset oviedo --data-dir data/oviedo
    python -m modules.early_warning.train --dataset oviedo --data-dir data/oviedo --inspect-only
"""
from __future__ import annotations

import argparse
import json
import re
from datetime import datetime, timezone
from pathlib import Path
from typing import Any

import numpy as np
import pandas as pd
from catboost import CatBoostClassifier
from imblearn.over_sampling import ADASYN
from sklearn.metrics import (
    accuracy_score,
    average_precision_score,
    f1_score,
    precision_score,
    recall_score,
    roc_auc_score,
)
from sklearn.model_selection import train_test_split
from sklearn.neural_network import MLPClassifier
from sklearn.pipeline import Pipeline
from sklearn.preprocessing import StandardScaler
from xgboost import XGBClassifier

from .oulad_loader import load_oulad_dataset
from .schemas import FEATURE_COLUMNS

DEFAULT_OULAD_DIR = Path(__file__).resolve().parents[2] / "data" / "oulad"
DEFAULT_DATA_DIR = Path(__file__).resolve().parents[2] / "data" / "oviedo"
DEFAULT_MODEL_DIR = Path(__file__).resolve().parents[2] / "models" / "early_warning"

COLUMN_ALIASES: dict[str, list[str]] = {
    "course_progress": ["course_progress", "progress", "pct", "percentage"],
    "total_weeks": ["total_weeks", "weeks", "course_weeks", "duration_weeks"],
    "max_consecutive_days_without_access": [
        "max_consecutive_days_without_access",
        "max_inactivity_days",
        "max_days_without_access",
        "inactivity_gap",
    ],
    "days_with_logs_avg": [
        "days_with_logs_avg",
        "avg_days_with_logs",
        "active_days_per_week",
        "days_active_avg",
    ],
    "first_log_days_diff": [
        "first_log_days_diff",
        "first_access_delay",
        "days_to_first_log",
    ],
    "missed_assigns": [
        "missed_assigns",
        "missed_assignments",
        "unsubmitted_assigns",
    ],
    "delay_avg": [
        "delay_avg",
        "avg_submission_delay",
        "submission_delay_avg",
    ],
    "quiz_avg_score": [
        "quiz_avg_score",
        "avg_quiz_score",
        "quiz_mean",
        "mean_quiz_score",
        "grade_avg",
    ],
    "quiz_drop_pct": [
        "quiz_drop_pct",
        "quiz_decline_pct",
        "quiz_trend",
    ],
}

TARGET_ALIASES: list[str] = ["at_risk", "failed", "fail", "dropout", "target", "label", "class", "passed", "pass", "bin_target"]
INVERTED_TARGETS: set[str] = {"passed", "pass", "bin_target"}


def detect_csv_delimiter(path: Path) -> str:
    """Detect delimiter (';', '#', or ',') from the header line of a CSV file."""
    with path.open("r", encoding="utf-8", errors="replace") as fh:
        header = fh.readline()
    counts = {sep: header.count(sep) for sep in (";", "#", ",")}
    return max(counts, key=counts.get)


def infer_progress_from_filename(path: Path) -> float | None:
    match = re.search(r"(10|25|33|50)", path.stem)
    if match:
        return round(int(match.group(1)) / 100.0, 2)
    return None


def resolve_column(df: pd.DataFrame, canonical: str) -> str | None:
    lower_map = {c.lower().strip(): c for c in df.columns}
    for alias in COLUMN_ALIASES.get(canonical, [canonical]):
        if alias.lower() in lower_map:
            return lower_map[alias.lower()]
    return None


def resolve_target(df: pd.DataFrame) -> tuple[str, bool]:
    """Return (column_name, invert_binary) for the binary risk target."""
    lower_map = {c.lower().strip(): c for c in df.columns}
    for alias in TARGET_ALIASES:
        if alias in lower_map:
            return lower_map[alias], alias in INVERTED_TARGETS
    raise ValueError(f"Could not find target column in CSV columns: {list(df.columns)}")


def normalize_target_series(series: pd.Series, invert: bool) -> np.ndarray:
    if pd.api.types.is_bool_dtype(series):
        vals = series.fillna(False).astype(int).to_numpy()
    elif pd.api.types.is_numeric_dtype(series):
        vals = (series.fillna(0).astype(float) > 0).astype(int).to_numpy()
    else:
        positive_tokens = {"1", "true", "yes", "fail", "failed", "at_risk", "dropout", "risk"}
        vals = series.astype(str).str.strip().str.lower().isin(positive_tokens).astype(int).to_numpy()
    return 1 - vals if invert else vals


def _num_col(df: pd.DataFrame, name: str, default: float = 0.0) -> pd.Series:
    if name in df.columns:
        return pd.to_numeric(df[name], errors="coerce").fillna(default)
    return pd.Series(default, index=df.index, dtype=float)


def map_oviedo_features(df: pd.DataFrame, csv_path: Path) -> pd.DataFrame:
    """Map University of Oviedo normalized Moodle log columns to Smart-LMS FEATURE_COLUMNS."""
    progress = infer_progress_from_filename(csv_path)
    progress_val = progress if progress is not None else 0.25
    total_weeks = 15.0
    elapsed_days = progress_val * total_weeks * 7.0

    course_view = _num_col(df, "COURSE_VIEW_PCT").clip(0.0, 1.0)
    resource_view = _num_col(df, "RESOURCE_VIEW_PCT").clip(0.0, 1.0)
    course_time_1 = _num_col(df, "COURSE_VIEW_TIME_1").clip(0.0, 1.0)
    assign_submit_unique = _num_col(df, "ASSIGN_SUBMIT_UNIQUE_PCT").clip(0.0, 1.0)
    assign_submit_time = _num_col(df, "ASSIGN_SUBMIT_TIME_PCT").clip(0.0, 1.0)
    mandatory_grade = _num_col(df, "ACCOMPLISH_MANDATORY_GRADE").clip(0.0, 1.0)
    quiz_attempt = _num_col(df, "QUIZ_ATTEMPT_PCT").clip(0.0, 1.0)
    quiz_close = _num_col(df, "QUIZ_CLOSE_ATTEMPT_PCT").clip(0.0, 1.0)

    return pd.DataFrame(
        {
            "course_progress": progress_val,
            "total_weeks": total_weeks,
            "max_consecutive_days_without_access": (1.0 - course_view) * elapsed_days * 0.3,
            "days_with_logs_avg": (course_view + resource_view).clip(0.0, 2.0) * 3.5,
            "first_log_days_diff": course_time_1 * elapsed_days * 0.5,
            "missed_assigns": ((1.0 - assign_submit_unique) * 5.0).round(),
            "delay_avg": assign_submit_time * 48.0,
            "quiz_avg_score": mandatory_grade * 100.0,
            "quiz_drop_pct": (quiz_attempt - quiz_close) * 100.0,
        },
        index=df.index,
    )


def select_oviedo_csv_files(data_dir: Path, threshold: str = "2.5") -> list[Path]:
    """Prefer supervised clean_df_*_{threshold}.csv files when present."""
    supervised_files = sorted(data_dir.rglob("clean_df_*.csv"))
    if supervised_files:
        if threshold != "all":
            filtered = [p for p in supervised_files if p.stem.endswith(f"_{threshold}")]
            if filtered:
                return filtered
        return supervised_files
    return sorted(data_dir.rglob("*.csv"))


def load_oviedo_dataset(data_dir: Path, threshold: str = "2.5") -> tuple[pd.DataFrame, np.ndarray]:
    csv_files = select_oviedo_csv_files(data_dir, threshold=threshold)
    if not csv_files:
        raise FileNotFoundError(
            f"No CSV files found under '{data_dir}'.\n"
            "Clone the University of Oviedo dataset first:\n"
            "  git clone https://github.com/moisesriestra/moodle-early-performance-prediction "
            f'"{data_dir}"'
        )

    frames: list[pd.DataFrame] = []
    targets: list[np.ndarray] = []

    for csv_path in csv_files:
        sep = detect_csv_delimiter(csv_path)
        df = pd.read_csv(csv_path, sep=sep)
        if df.empty:
            continue

        target_col, invert = resolve_target(df)
        y_part = normalize_target_series(df[target_col], invert)

        if "COURSE_VIEW_PCT" in df.columns and "ACCOMPLISH_MANDATORY_GRADE" in df.columns:
            normalized = map_oviedo_features(df, csv_path)
        else:
            normalized = pd.DataFrame(index=df.index)
            for feat in FEATURE_COLUMNS:
                src_col = resolve_column(df, feat)
                if src_col is not None:
                    normalized[feat] = pd.to_numeric(df[src_col], errors="coerce").fillna(0.0)
                elif feat == "course_progress":
                    inferred = infer_progress_from_filename(csv_path)
                    normalized[feat] = inferred if inferred is not None else 0.25
                elif feat == "total_weeks":
                    normalized[feat] = 15.0
                else:
                    normalized[feat] = 0.0

        frames.append(normalized)
        targets.append(y_part)

    if not frames:
        raise ValueError(f"All CSV files under '{data_dir}' were empty.")

    x_df = pd.concat(frames, ignore_index=True)
    y = np.concatenate(targets)
    return x_df, y


def compute_metrics(y_true: np.ndarray, y_prob: np.ndarray, threshold: float = 0.5) -> dict[str, float]:
    y_pred = (y_prob >= threshold).astype(int)
    metrics = {
        "accuracy": round(float(accuracy_score(y_true, y_pred)), 4),
        "precision": round(float(precision_score(y_true, y_pred, zero_division=0)), 4),
        "recall": round(float(recall_score(y_true, y_pred, zero_division=0)), 4),
        "f1": round(float(f1_score(y_true, y_pred, zero_division=0)), 4),
    }
    if len(np.unique(y_true)) > 1:
        metrics["roc_auc"] = round(float(roc_auc_score(y_true, y_prob)), 4)
        metrics["pr_auc"] = round(float(average_precision_score(y_true, y_prob)), 4)
    return metrics


def _split_train_test(
    x_df: pd.DataFrame,
    y: np.ndarray,
    groups: np.ndarray | None,
    test_size: float = 0.30,
    random_state: int = 42,
) -> tuple[pd.DataFrame, pd.DataFrame, np.ndarray, np.ndarray, str]:
    """Split train/test by enrollment group when available to prevent cross-checkpoint leakage."""
    if groups is not None:
        group_df = pd.DataFrame({"group": groups, "y": y}).drop_duplicates(subset=["group"])
        train_groups, test_groups = train_test_split(
            group_df["group"].to_numpy(),
            test_size=test_size,
            stratify=group_df["y"].to_numpy(),
            random_state=random_state,
        )
        train_set = set(train_groups.tolist())
        train_mask = np.fromiter((g in train_set for g in groups), dtype=bool, count=len(groups))
        test_mask = ~train_mask
        return (
            x_df.loc[train_mask].reset_index(drop=True),
            x_df.loc[test_mask].reset_index(drop=True),
            y[train_mask],
            y[test_mask],
            "stratified_group_by_enrollment",
        )

    x_train, x_test, y_train, y_test = train_test_split(
        x_df,
        y,
        test_size=test_size,
        stratify=y,
        random_state=random_state,
    )
    return x_train, x_test, y_train, y_test, "stratified_row_holdout"


def train_and_benchmark(
    data_dir: Path,
    model_dir: Path,
    dataset: str = "oulad",
    random_state: int = 42,
    threshold: str = "2.5",
) -> dict[str, Any]:
    groups: np.ndarray | None = None
    if dataset == "oulad":
        x_df, y, groups = load_oulad_dataset(data_dir)
        model_version = "catboost_treeshap_oulad_v1"
    else:
        x_df, y = load_oviedo_dataset(data_dir, threshold=threshold)
        model_version = "catboost_treeshap_oviedo_v1"

    x_train, x_test, y_train, y_test, split_strategy = _split_train_test(
        x_df,
        y,
        groups=groups,
        test_size=0.30,
        random_state=random_state,
    )

    # Apply ADASYN only when the training set is meaningfully imbalanced (ratio < 0.85)
    pos_count = int(y_train.sum())
    neg_count = int(len(y_train) - pos_count)
    minority_ratio = min(pos_count, neg_count) / max(pos_count, neg_count, 1)
    if minority_ratio < 0.85:
        adasyn = ADASYN(random_state=random_state)
        x_train_fit, y_train_fit = adasyn.fit_resample(x_train, y_train)
        adasyn_applied = True
    else:
        x_train_fit, y_train_fit = x_train, y_train
        adasyn_applied = False

    catboost_model = CatBoostClassifier(
        iterations=500,
        depth=6,
        learning_rate=0.05,
        loss_function="Logloss",
        eval_metric="AUC",
        random_seed=random_state,
        verbose=False,
    )
    catboost_model.fit(x_train_fit, y_train_fit)

    xgboost_model = XGBClassifier(
        n_estimators=500,
        max_depth=6,
        learning_rate=0.05,
        subsample=0.8,
        colsample_bytree=0.8,
        eval_metric="auc",
        random_state=random_state,
        n_jobs=-1,
        tree_method="hist",
    )
    xgboost_model.fit(x_train_fit, y_train_fit)

    mlp_baseline = Pipeline(
        [
            ("scaler", StandardScaler()),
            (
                "mlp",
                MLPClassifier(
                    hidden_layer_sizes=(64,),
                    activation="relu",
                    max_iter=300,
                    random_state=random_state,
                ),
            ),
        ]
    )
    mlp_baseline.fit(x_train_fit, y_train_fit)

    cb_probs = catboost_model.predict_proba(x_test)[:, 1]
    xgb_probs = xgboost_model.predict_proba(x_test)[:, 1]
    mlp_probs = mlp_baseline.predict_proba(x_test)[:, 1]

    by_progress: dict[str, Any] = {}
    for pct in sorted(x_test["course_progress"].unique()):
        mask = (x_test["course_progress"] == pct).to_numpy()
        if int(mask.sum()) < 5:
            continue
        by_progress[f"{int(round(float(pct) * 100))}%"] = {
            "n_samples": int(mask.sum()),
            "catboost": compute_metrics(y_test[mask], cb_probs[mask]),
            "xgboost": compute_metrics(y_test[mask], xgb_probs[mask]),
            "mlp_baseline": compute_metrics(y_test[mask], mlp_probs[mask]),
        }

    results: dict[str, Any] = {
        "trained_at": datetime.now(timezone.utc).isoformat(),
        "dataset": dataset,
        "dataset_dir": str(data_dir),
        "split_strategy": split_strategy,
        "adasyn_applied": adasyn_applied,
        "n_total": int(len(x_df)),
        "n_train_raw": int(len(x_train)),
        "n_train_fit": int(len(x_train_fit)),
        "n_test": int(len(x_test)),
        "positive_rate_test": round(float(y_test.mean()), 4),
        "overall_holdout_30pct": {
            "catboost": compute_metrics(y_test, cb_probs),
            "xgboost": compute_metrics(y_test, xgb_probs),
            "mlp_baseline": compute_metrics(y_test, mlp_probs),
        },
        "by_course_progress": by_progress,
    }

    model_dir.mkdir(parents=True, exist_ok=True)
    catboost_model.save_model(str(model_dir / "catboost_risk.cbm"))
    xgboost_model.save_model(str(model_dir / "xgboost_risk.json"))
    (model_dir / "model_meta.json").write_text(
        json.dumps(
            {
                "model_version": model_version,
                "dataset": dataset,
                "features": FEATURE_COLUMNS,
                "trained_at": results["trained_at"],
                "benchmark_models": ["catboost", "xgboost", "mlp_baseline"],
                "split_strategy": split_strategy,
                "adasyn_applied": adasyn_applied,
            },
            indent=2,
        ),
        encoding="utf-8",
    )
    (model_dir / "benchmark_results.json").write_text(json.dumps(results, indent=2), encoding="utf-8")
    return results


def inspect_dataset(data_dir: Path, threshold: str = "2.5") -> None:
    csv_files = select_oviedo_csv_files(data_dir, threshold=threshold)
    if not csv_files:
        print(f"No CSV files found in {data_dir}")
        return
    for p in csv_files:
        sep = detect_csv_delimiter(p)
        df = pd.read_csv(p, sep=sep, nrows=5)
        print(f"- {p.relative_to(data_dir)} (sep={sep!r}) | columns ({len(df.columns)}): {list(df.columns)}")


def main() -> None:
    parser = argparse.ArgumentParser(description="Train CatBoost + TreeSHAP and benchmark against XGBoost and MLP baseline.")
    parser.add_argument(
        "--dataset",
        choices=["oulad", "oviedo"],
        default="oulad",
        help="Training dataset to use (default: oulad).",
    )
    parser.add_argument("--data-dir", type=Path, default=None, help="Path to dataset CSV directory.")
    parser.add_argument("--model-dir", type=Path, default=DEFAULT_MODEL_DIR, help="Output directory for model artifacts.")
    parser.add_argument(
        "--threshold",
        choices=["2.5", "5.0", "8.5", "all"],
        default="2.5",
        help="Oviedo grade threshold for supervised binary target (2.5=at-risk, 5.0=fail).",
    )
    parser.add_argument("--inspect-only", action="store_true", help="List CSV files and columns without training.")
    args = parser.parse_args()

    data_dir = args.data_dir or (DEFAULT_OULAD_DIR if args.dataset == "oulad" else DEFAULT_DATA_DIR)

    if args.inspect_only:
        inspect_dataset(data_dir, threshold=args.threshold)
        return

    summary = train_and_benchmark(
        data_dir,
        args.model_dir,
        dataset=args.dataset,
        threshold=args.threshold,
    )
    print(json.dumps(summary, indent=2))


if __name__ == "__main__":
    main()
