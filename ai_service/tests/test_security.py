"""Security and production-hardening tests for ai_service."""
from __future__ import annotations

import importlib
import sys
from pathlib import Path

import pytest
from fastapi.testclient import TestClient

AI_SERVICE_DIR = Path(__file__).resolve().parents[1]
if str(AI_SERVICE_DIR) not in sys.path:
    sys.path.insert(0, str(AI_SERVICE_DIR))


def _load_main(monkeypatch: pytest.MonkeyPatch, env_mode: str, cors_origins: str = ""):
    monkeypatch.setenv("ENV", env_mode)
    if cors_origins:
        monkeypatch.setenv("CORS_ORIGINS", cors_origins)
    else:
        monkeypatch.delenv("CORS_ORIGINS", raising=False)
    import main as main_mod

    return importlib.reload(main_mod)


def test_early_warning_fails_closed_when_no_key_configured(monkeypatch: pytest.MonkeyPatch):
    for var in ("EARLY_WARNING_API_KEY", "RISK_API_KEY", "AI_SERVICE_KEY", "RAG_API_KEY"):
        monkeypatch.delenv(var, raising=False)

    main_mod = _load_main(monkeypatch, "production")
    client = TestClient(main_mod.app)

    res = client.get("/early-warning/health")
    assert res.status_code == 401


def test_early_warning_rejects_wrong_key_and_accepts_valid_key(monkeypatch: pytest.MonkeyPatch):
    monkeypatch.setenv("EARLY_WARNING_API_KEY", "super-secret-ew-key")
    main_mod = _load_main(monkeypatch, "production")
    client = TestClient(main_mod.app)

    assert client.get("/early-warning/health").status_code == 401
    assert client.get("/early-warning/health", headers={"X-API-Key": "wrong"}).status_code == 401
    assert client.get("/early-warning/health", headers={"X-API-Key": "super-secret-ew-key"}).status_code == 200


def test_rag_fails_closed_and_accepts_valid_key(monkeypatch: pytest.MonkeyPatch, tmp_path: Path):
    monkeypatch.setenv("RAG_DATA_DIR", str(tmp_path))
    monkeypatch.setenv("RAG_API_KEY", "super-secret-rag-key")
    monkeypatch.delenv("EMBED_MODEL", raising=False)

    main_mod = _load_main(monkeypatch, "production")
    rag_router_mod = importlib.import_module("modules.rag_qa.router")

    rag_router_mod.get_knowledge_base.cache_clear()
    client = TestClient(main_mod.app)

    assert client.get("/rag/status").status_code == 401
    assert client.get("/rag/status", headers={"X-RAG-Key": "wrong"}).status_code == 401
    res = client.get("/rag/status", headers={"X-RAG-Key": "super-secret-rag-key"})
    assert res.status_code == 200
    assert res.json()["ok"] is True


def test_rag_upload_rejects_oversized_file(monkeypatch: pytest.MonkeyPatch, tmp_path: Path):
    monkeypatch.setenv("RAG_DATA_DIR", str(tmp_path))
    monkeypatch.setenv("RAG_API_KEY", "super-secret-rag-key")
    monkeypatch.delenv("EMBED_MODEL", raising=False)

    main_mod = _load_main(monkeypatch, "production")
    rag_router_mod = importlib.import_module("modules.rag_qa.router")

    rag_router_mod.get_knowledge_base.cache_clear()
    monkeypatch.setattr(rag_router_mod, "MAX_UPLOAD_BYTES", 10)
    client = TestClient(main_mod.app)

    res = client.post(
        "/rag/documents",
        headers={"X-RAG-Key": "super-secret-rag-key"},
        data={"course_id": "1", "ext_key": "k1"},
        files={"file": ("big.txt", b"0123456789abcdef", "text/plain")},
    )
    assert res.status_code == 413


def test_production_disables_docs_and_wildcard_cors(monkeypatch: pytest.MonkeyPatch):
    main_mod = _load_main(monkeypatch, "production")
    client = TestClient(main_mod.app)

    assert client.get("/docs").status_code == 404
    assert client.get("/openapi.json").status_code == 404
    root = client.get("/")
    assert root.status_code == 200
    assert "docs_url" not in root.json()

    res = client.get("/health", headers={"Origin": "https://evil.example"})
    assert res.status_code == 200
    assert "access-control-allow-origin" not in res.headers


def test_development_keeps_docs_enabled(monkeypatch: pytest.MonkeyPatch):
    main_mod = _load_main(monkeypatch, "development")
    client = TestClient(main_mod.app)

    assert client.get("/docs").status_code == 200
    assert "docs_url" in client.get("/").json()
