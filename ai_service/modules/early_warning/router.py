"""FastAPI endpoints for the Early Warning module (/early-warning/*)."""
from __future__ import annotations

import os
import secrets
from functools import lru_cache

from fastapi import APIRouter, Depends, Header, HTTPException

from .predictor import ModelNotLoadedError, RiskPredictor
from .schemas import (
    RiskBatchRequest,
    RiskBatchResponse,
    RiskPredictRequest,
    RiskPredictResponse,
    RiskStatusResponse,
)


@lru_cache(maxsize=1)
def get_predictor() -> RiskPredictor:
    """Singleton RiskPredictor per process."""
    return RiskPredictor()


def require_api_key(
    x_api_key: str = Header(default=""),
    x_rag_key: str = Header(default=""),
) -> None:
    expected = (
        os.getenv("EARLY_WARNING_API_KEY")
        or os.getenv("RISK_API_KEY")
        or os.getenv("AI_SERVICE_KEY")
        or os.getenv("RAG_API_KEY")
        or ""
    )
    if not expected:
        return
    provided = x_api_key or x_rag_key
    if not provided or not secrets.compare_digest(provided, expected):
        raise HTTPException(status_code=401, detail="Missing or invalid X-API-Key header.")


router = APIRouter(prefix="/early-warning", tags=["early_warning"], dependencies=[Depends(require_api_key)])


@router.get("/health")
def health(predictor: RiskPredictor = Depends(get_predictor)):
    return {
        "status": "healthy" if predictor.is_loaded else "model_not_loaded",
        "model_loaded": predictor.is_loaded,
        "model_version": predictor.model_version,
    }


@router.get("/status", response_model=RiskStatusResponse)
def status(predictor: RiskPredictor = Depends(get_predictor)):
    return RiskStatusResponse(
        ok=predictor.is_loaded,
        model_loaded=predictor.is_loaded,
        model_path=str(predictor.model_path),
        model_version=predictor.model_version,
        features=predictor.features,
    )


@router.post("/predict", response_model=RiskPredictResponse)
def predict(body: RiskPredictRequest, predictor: RiskPredictor = Depends(get_predictor)):
    try:
        return predictor.predict_batch([body])[0]
    except ModelNotLoadedError as exc:
        raise HTTPException(status_code=503, detail=str(exc)) from exc


@router.post("/predict-batch", response_model=RiskBatchResponse)
def predict_batch(body: RiskBatchRequest, predictor: RiskPredictor = Depends(get_predictor)):
    try:
        preds = predictor.predict_batch(body.items)
        return RiskBatchResponse(predictions=preds)
    except ModelNotLoadedError as exc:
        raise HTTPException(status_code=503, detail=str(exc)) from exc
