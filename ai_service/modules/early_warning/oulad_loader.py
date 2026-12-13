"""OULAD (Open University Learning Analytics Dataset) feature builder.

Builds course-agnostic Smart-LMS FEATURE_COLUMNS snapshots at 10%, 25%, 33%,
and 50% of each module presentation strictly from data available on or before
each cutoff day (no future data leakage).

Expected files under data_dir:
  - courses.csv
  - studentInfo.csv
  - assessments.csv
  - studentAssessment.csv
  - studentVle.csv
"""
from __future__ import annotations

from pathlib import Path

import numpy as np
import pandas as pd

from .schemas import FEATURE_COLUMNS

PROGRESS_CHECKPOINTS: tuple[float, ...] = (0.10, 0.25, 0.33, 0.50)
REQUIRED_FILES: tuple[str, ...] = (
    "courses.csv",
    "studentInfo.csv",
    "assessments.csv",
    "studentAssessment.csv",
    "studentVle.csv",
)


def _compute_max_gap(days: np.ndarray, cutoff_day: int) -> float:
    """Compute max consecutive days without access within [0, cutoff_day]."""
    if days.size == 0:
        return float(cutoff_day)
    in_window = days[(days >= 0) & (days <= cutoff_day)]
    if in_window.size == 0:
        return float(cutoff_day)
    # Include course start (0) and cutoff_day boundaries
    gaps = [float(in_window[0] - 0), float(cutoff_day - in_window[-1])]
    if in_window.size > 1:
        gaps.append(float(np.max(np.diff(in_window))))
    return float(max(gaps))


def _load_daily_vle_days(student_vle_path: Path) -> dict[tuple[str, str, int], np.ndarray]:
    """Read studentVle.csv in chunks and collapse to sorted unique active days per enrollment."""
    key_days: dict[tuple[str, str, int], list[np.ndarray]] = {}
    chunks = pd.read_csv(
        student_vle_path,
        usecols=["code_module", "code_presentation", "id_student", "date"],
        dtype={
            "code_module": "category",
            "code_presentation": "category",
            "id_student": np.int64,
            "date": np.int32,
        },
        chunksize=1_000_000,
    )
    for chunk in chunks:
        unique_days = chunk.drop_duplicates()
        for (mod, pres, sid), grp in unique_days.groupby(
            ["code_module", "code_presentation", "id_student"], observed=True
        ):
            key = (str(mod), str(pres), int(sid))
            key_days.setdefault(key, []).append(grp["date"].to_numpy(dtype=np.int32))

    result: dict[tuple[str, str, int], np.ndarray] = {}
    for key, arrays in key_days.items():
        merged = np.unique(np.concatenate(arrays))
        merged.sort()
        result[key] = merged
    return result


def load_oulad_dataset(
    data_dir: Path,
    progress_checkpoints: tuple[float, ...] = PROGRESS_CHECKPOINTS,
) -> tuple[pd.DataFrame, np.ndarray, np.ndarray]:
    """Load OULAD CSVs and return (X_features, y_at_risk, enrollment_groups).

    Demographics are intentionally excluded to keep the model course-agnostic.
    y_at_risk = 1 for {'Fail', 'Withdrawn'}, 0 for {'Pass', 'Distinction'}.
    enrollment_groups identifies each unique (module, presentation, student)
    so train/test splitting can prevent cross-checkpoint leakage.
    """
    missing = [name for name in REQUIRED_FILES if not (data_dir / name).exists()]
    if missing:
        raise FileNotFoundError(
            f"Missing OULAD files in '{data_dir}': {missing}\n"
            "Download anonymisedData.zip from https://analyse.kmi.open.ac.uk/open_dataset "
            "and extract all CSV files into that directory."
        )

    courses = pd.read_csv(data_dir / "courses.csv")
    student_info = pd.read_csv(
        data_dir / "studentInfo.csv",
        usecols=["code_module", "code_presentation", "id_student", "final_result"],
    )
    assessments = pd.read_csv(
        data_dir / "assessments.csv",
        usecols=["id_assessment", "code_module", "code_presentation", "assessment_type", "date"],
    )
    student_assess = pd.read_csv(
        data_dir / "studentAssessment.csv",
        usecols=["id_assessment", "id_student", "date_submitted", "is_banked", "score"],
    )

    # Filter out final Exams (not available during early-warning checkpoints)
    coursework = assessments[assessments["assessment_type"] != "Exam"].copy()
    coursework["date"] = pd.to_numeric(coursework["date"], errors="coerce")

    # Join student submissions with assessment due dates & module/presentation
    subs = student_assess.merge(
        coursework,
        on="id_assessment",
        how="inner",
    )
    subs["date_submitted"] = pd.to_numeric(subs["date_submitted"], errors="coerce")
    subs["score"] = pd.to_numeric(subs["score"], errors="coerce")
    subs = subs.dropna(subset=["date_submitted"])

    # Pre-index submissions per (code_module, code_presentation, id_student)
    subs_by_key: dict[tuple[str, str, int], tuple[np.ndarray, np.ndarray, np.ndarray, np.ndarray, np.ndarray]] = {}
    for (mod, pres, sid), grp in subs.groupby(["code_module", "code_presentation", "id_student"]):
        g = grp.sort_values(by=["date", "date_submitted"], na_position="last")
        key = (str(mod), str(pres), int(sid))
        subs_by_key[key] = (
            g["id_assessment"].to_numpy(dtype=np.int64),
            g["date"].to_numpy(dtype=np.float64),
            g["date_submitted"].to_numpy(dtype=np.float64),
            g["is_banked"].to_numpy(dtype=np.int8),
            g["score"].to_numpy(dtype=np.float64),
        )

    # Pre-index due dates per (code_module, code_presentation)
    due_by_pres: dict[tuple[str, str], np.ndarray] = {}
    for (mod, pres), grp in coursework.groupby(["code_module", "code_presentation"]):
        valid = grp.dropna(subset=["date"])
        due_by_pres[(str(mod), str(pres))] = valid[["id_assessment", "date"]].to_numpy(dtype=np.float64)

    # Presentation length mapping
    length_by_pres: dict[tuple[str, str], int] = {
        (str(r.code_module), str(r.code_presentation)): int(r.module_presentation_length)
        for r in courses.itertuples(index=False)
    }

    # Load daily VLE active days
    print(f"Loading daily VLE activity from {data_dir / 'studentVle.csv'} ...")
    vle_by_key = _load_daily_vle_days(data_dir / "studentVle.csv")

    # Build enrollment-level label map
    risk_labels = {"Fail", "Withdrawn"}
    rows: list[dict[str, float]] = []
    targets: list[int] = []
    groups: list[str] = []

    print(f"Building features for {len(student_info):,} enrollments x {len(progress_checkpoints)} checkpoints ...")
    for r in student_info.itertuples(index=False):
        mod = str(r.code_module)
        pres = str(r.code_presentation)
        sid = int(r.id_student)
        key = (mod, pres, sid)
        pres_key = (mod, pres)
        length_days = length_by_pres.get(pres_key, 240)
        total_weeks = round(length_days / 7.0, 2)
        y_val = 1 if str(r.final_result).strip() in risk_labels else 0
        group_id = f"{mod}_{pres}_{sid}"

        days_arr = vle_by_key.get(key)
        due_arr = due_by_pres.get(pres_key)
        sub_tuple = subs_by_key.get(key)

        for pct in progress_checkpoints:
            cutoff_day = int(round(pct * length_days))
            elapsed_weeks = max(cutoff_day / 7.0, 1.0)

            # VLE engagement features (strictly date <= cutoff_day)
            if days_arr is not None and days_arr.size > 0:
                upto = days_arr[days_arr <= cutoff_day]
                if upto.size > 0:
                    first_day = float(max(0, int(upto[0])))
                    active_days = float(upto.size)
                    max_gap = _compute_max_gap(upto, cutoff_day)
                else:
                    first_day = float(cutoff_day)
                    active_days = 0.0
                    max_gap = float(cutoff_day)
            else:
                first_day = float(cutoff_day)
                active_days = 0.0
                max_gap = float(cutoff_day)

            days_avg = round(active_days / elapsed_weeks, 4)

            # Assessment features (strictly date_submitted <= cutoff_day)
            missed_assigns = 0.0
            delay_avg = 0.0
            quiz_avg_score = 0.0
            quiz_drop_pct = 0.0

            if sub_tuple is not None:
                sub_ids, sub_due, sub_date, sub_banked, sub_score = sub_tuple
                # Banked scores come from a previous presentation and count as available at start
                sub_mask = (sub_date <= cutoff_day) | (sub_banked == 1)
                submitted_ids = set(sub_ids[sub_mask].tolist())

                if np.any(sub_mask):
                    # Submission delay in hours (banked = 0 delay)
                    due_sel = sub_due[sub_mask]
                    date_sel = sub_date[sub_mask]
                    banked_sel = sub_banked[sub_mask]
                    valid_delay = (~np.isnan(due_sel)) & (banked_sel == 0)
                    if np.any(valid_delay):
                        delays_days = np.maximum(0.0, date_sel[valid_delay] - due_sel[valid_delay])
                        delay_avg = float(np.mean(delays_days) * 24.0)

                    # Mean score and score-trend drop proxy (OULAD lacks incomplete quiz attempt logs)
                    scores_sel = sub_score[sub_mask]
                    scores_sel = scores_sel[~np.isnan(scores_sel)]
                    if scores_sel.size > 0:
                        quiz_avg_score = float(np.clip(np.mean(scores_sel), 0.0, 100.0))
                        if scores_sel.size >= 2:
                            prev_mean = float(np.mean(scores_sel[:-1]))
                            last_score = float(scores_sel[-1])
                            quiz_drop_pct = float(prev_mean - last_score)
            else:
                submitted_ids = set()

            if due_arr is not None and due_arr.size > 0:
                due_now = due_arr[due_arr[:, 1] <= cutoff_day, 0]
                missed_assigns = float(sum(1 for aid in due_now.tolist() if int(aid) not in submitted_ids))

            rows.append(
                {
                    "course_progress": float(pct),
                    "total_weeks": total_weeks,
                    "max_consecutive_days_without_access": max_gap,
                    "days_with_logs_avg": days_avg,
                    "first_log_days_diff": first_day,
                    "missed_assigns": missed_assigns,
                    "delay_avg": round(delay_avg, 4),
                    "quiz_avg_score": round(quiz_avg_score, 4),
                    "quiz_drop_pct": round(quiz_drop_pct, 4),
                }
            )
            targets.append(y_val)
            groups.append(group_id)

    x_df = pd.DataFrame(rows, columns=FEATURE_COLUMNS)
    y = np.asarray(targets, dtype=np.int64)
    group_arr = np.asarray(groups, dtype=object)
    return x_df, y, group_arr
