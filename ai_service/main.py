from dotenv import load_dotenv
from fastapi import FastAPI
from fastapi.middleware.cors import CORSMiddleware
import os

load_dotenv()  # optional ai_service/.env (see .env.example); real env vars take precedence

from modules.rag_qa import router as rag_qa_router  # noqa: E402
from modules.early_warning import router as early_warning_router  # noqa: E402

IS_PRODUCTION = os.getenv("ENV", "development").strip().lower() == "production"

app = FastAPI(
    title="Intelligent LMS AI Backend",
    description="AI Microservices for Moodle: Advisor, Course Material RAG, and Early Warning Risk Analytics",
    version="1.0.0",
    docs_url=None if IS_PRODUCTION else "/docs",
    redoc_url=None if IS_PRODUCTION else "/redoc",
    openapi_url=None if IS_PRODUCTION else "/openapi.json",
)

# Moodle calls this service server-to-server, so CORS is only enabled in development
# or when explicit trusted origins are configured via CORS_ORIGINS.
cors_origins_env = os.getenv("CORS_ORIGINS", "").strip()
if cors_origins_env:
    allowed_origins = [o.strip() for o in cors_origins_env.split(",") if o.strip()]
    app.add_middleware(
        CORSMiddleware,
        allow_origins=allowed_origins,
        allow_credentials=False,
        allow_methods=["GET", "POST"],
        allow_headers=["X-RAG-Key", "X-API-Key", "Content-Type"],
    )
elif not IS_PRODUCTION:
    app.add_middleware(
        CORSMiddleware,
        allow_origins=["*"],
        allow_credentials=False,
        allow_methods=["*"],
        allow_headers=["*"],
    )

# Course Material RAG Q&A (AI learning assistant)
app.include_router(rag_qa_router)

# Early Warning Risk Prediction (CatBoost + TreeSHAP)
app.include_router(early_warning_router)


@app.get("/")
def read_root():
    info = {
        "status": "online",
        "service": "LMS AI Backend Service",
    }
    if not IS_PRODUCTION:
        info["docs_url"] = "/docs"
    return info


@app.get("/health")
def health_check():
    return {"status": "healthy"}
