"""Pydantic schemas for the /early-warning/* Early Warning endpoints."""
from __future__ import annotations

from typing import Literal
from pydantic import BaseModel, Field


FEATURE_COLUMNS: list[str] = [
    "course_progress",
    "total_weeks",
    "max_consecutive_days_without_access",
    "days_with_logs_avg",
    "first_log_days_diff",
    "missed_assigns",
    "delay_avg",
    "quiz_avg_score",
    "quiz_drop_pct",
]


class RiskPredictRequest(BaseModel):
    user_id: int = Field(..., ge=1)
    course_id: int = Field(..., ge=1)
    current_week: int = Field(1, ge=1)
    total_weeks: int = Field(15, ge=1)
    course_progress: float = Field(..., ge=0.0, le=1.0)
    max_consecutive_days_without_access: int = Field(0, ge=0)
    days_with_logs_avg: float = Field(0.0, ge=0.0)
    first_log_days_diff: int = Field(0, ge=0)
    missed_assigns: int = Field(0, ge=0)
    delay_avg: float = Field(0.0, ge=0.0)
    quiz_avg_score: float = Field(0.0, ge=0.0, le=100.0)
    quiz_drop_pct: float = Field(0.0)
    risk_threshold: float = Field(0.5, gt=0.0, lt=1.0)


class RiskBatchRequest(BaseModel):
    items: list[RiskPredictRequest] = Field(..., min_length=1)


class TopFeatureContribution(BaseModel):
    feature: str
    value: float
    shap_value: float


class RiskPredictResponse(BaseModel):
    user_id: int
    course_id: int
    risk_level: Literal["safe", "borderline", "at_risk"]
    risk_score: float = Field(..., ge=0.0, le=1.0)
    model_version: str
    shap_base_value: float
    shap_contributions: dict[str, float]
    top_features: list[TopFeatureContribution]


class RiskBatchResponse(BaseModel):
    predictions: list[RiskPredictResponse]


class RiskStatusResponse(BaseModel):
    ok: bool
    model_loaded: bool
    model_path: str
    model_version: str
    features: list[str]
