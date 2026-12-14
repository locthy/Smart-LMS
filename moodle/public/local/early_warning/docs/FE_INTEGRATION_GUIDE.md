# Early Warning (`local_early_warning`) — Frontend Developer Integration Guide

> **Audience:** Frontend (FE) / Moodle UI Developers (Mustache templates, AMD/JS, Moodle External Web Services)  
> **Scope:** How to seed test data, run the Early Warning AI model end-to-end, and consume the resulting risk scores, TreeSHAP explanations, and intervention email drafts in the UI.

---

## 1. Architecture Overview (What FE Reads vs. What FastAPI Does)

The Early Warning feature is split into two services:

1. **Python FastAPI AI Service (`ai_service/modules/early_warning`)**
   - Runs CatBoost + TreeSHAP inference on 9 student behavioral/academic features.
   - Exposes `/early-warning/*` REST endpoints (`http://localhost:8001` locally, `http://ai-service:8001` in Docker).
2. **Moodle Local Plugin (`moodle/public/local/early_warning`, UI name: `Early Warning`)**
   - Extracts the 9 features from Moodle (`feature_extractor.php`).
   - Calls FastAPI `/early-warning/predict-batch` (`ai_client.php`).
   - Translates Top-3 TreeSHAP factors into localized (`en` / `vi`) pedagogical advice and drafts an intervention email (`intervention_advisor.php`).
   - Persists everything into Moodle PostgreSQL tables (`mdl_local_early_warning_snapshots`, `mdl_local_early_warning_insights`, `mdl_local_early_warning_configs`) via `risk_manager.php`.

> **Key Takeaway for FE:** The Moodle UI does **not** need to call FastAPI directly from the browser. Moodle's backend (`risk_manager`) orchestrates FastAPI calls and stores all UI-ready data in Moodle's database.

---

## 2. Step-by-Step Local Runbook (From Seed Data to Model Output)

### Step 1: Start & Verify the FastAPI AI Service

From `ai_service/` (using the Python virtual environment or Docker):

```bash
cd ai_service
.venv/bin/uvicorn main:app --host 0.0.0.0 --port 8001 --reload
```

Verify the trained CatBoost model (`models/early_warning/catboost_risk.cbm`) is loaded:

```bash
curl http://localhost:8001/early-warning/health
```

Expected response:
```json
{
  "status": "healthy",
  "model_loaded": true,
  "model_version": "catboost_treeshap_oulad_v1"
}
```

> If `EARLY_WARNING_API_KEY` (or `AI_SERVICE_KEY` / `RAG_API_KEY`) is configured in `.env`, pass `-H "X-API-Key: <your-key>"` when calling `/early-warning/status`, `/early-warning/predict`, or `/early-warning/predict-batch`.

---

### Step 2: Seed Synthetic Student Data in Moodle

Run the Moodle CLI seeder (using Docker or local PHP from the `Smart-LMS` project root):

```bash
# In Docker (Recommended)
docker exec -u www-data lms-moodle php /var/www/html/public/local/early_warning/cli/seed_analytics.php --students=15 --courses=2

# Or with local PHP
php moodle/public/local/early_warning/cli/seed_analytics.php --students=15 --courses=2
```

This creates 2 courses (`AISEED_COURSE_1`, `AISEED_COURSE_2`) and 15 students (`aiseed_student_001`–`015`) across 3 ground-truth profiles:
- **Safe (`001`–`005`)**: ~25 views, 100% assignments submitted, grades 80–100.
- **Borderline (`006`–`010`)**: ~10 declining views, ~66% assignments, grades 45–60.
- **At-Risk (`011`–`015`)**: ~3 views (disengaged after week 2–3), <33% assignments, grades 20–35.

---

### Step 3: Run the Early Warning Evaluation Pipeline

Run the CLI evaluator to extract features, call FastAPI `/early-warning/predict-batch`, and save results to Moodle DB:

```bash
# In Docker (Recommended)
docker exec -u www-data lms-moodle php /var/www/html/public/local/early_warning/cli/evaluate_risks.php --prefix=AISEED --lang=en

# Or with local PHP
php moodle/public/local/early_warning/cli/evaluate_risks.php --prefix=AISEED --serviceurl=http://localhost:8001 --lang=en
```

**Options:**
- `--courseid=ID`: Evaluate a specific Moodle course ID.
- `--prefix=AISEED`: Evaluate all courses whose `shortname` starts with `AISEED`.
- `--week=N`: Override the current week number (auto-detected if omitted).
- `--lang=en|vi`: Language for `top_explanations` and `email_draft` (auto-detected from course/UI if omitted).
- `--serviceurl=URL`: Override FastAPI URL (defaults to Moodle config `local_early_warning/serviceurl`, `AI_SERVICE_URL`, or `http://ai-service:8001`).

---

### Step 4: Clean Up Synthetic Data (Optional)

```bash
# In Docker (Recommended)
docker exec -u www-data lms-moodle php /var/www/html/public/local/early_warning/cli/clean_analytics.php --prefix=AISEED

# Or with local PHP
php moodle/public/local/early_warning/cli/clean_analytics.php --prefix=AISEED
```

---

## 3. Data Contract for Frontend Developers

### 3.1. What FE Reads from Moodle (`mdl_local_early_warning_insights` + `mdl_local_early_warning_snapshots`)

When building the **Lecturer Early Warning Dashboard** or **Student Warning View**, query/expose the latest record per `(user_id, course_id)` from `mdl_local_early_warning_insights` joined with `mdl_local_early_warning_snapshots` (on `snapshot_id = mdl_local_early_warning_snapshots.id`) and `mdl_user`.

#### Primary Insight Fields (`mdl_local_early_warning_insights`)

| Column | Type | Values / Format | How FE Should Display It |
| :--- | :--- | :--- | :--- |
| `id` | `int` | Primary key | Record identifier |
| `snapshot_id` | `int` | FK -> `mdl_local_early_warning_snapshots.id` | Links to raw behavioral metrics |
| `user_id` | `int` | FK -> `mdl_user.id` | Student profile link / name |
| `course_id` | `int` | FK -> `mdl_course.id` | Course filter |
| `risk_level` | `string` | `"safe"` \| `"borderline"` \| `"at_risk"` | Status badge: **Safe** (green), **Borderline** (amber/yellow), **At-Risk** (red) |
| `risk_score` | `float` | `0.0000` – `1.0000` | Risk probability; render as percentage e.g. `round(risk_score * 100)`% |
| `top_explanations` | `string` | Localized plain text (`en` or `vi`) | Human-readable summary of why the student was flagged |
| `shap_values` | `JSON string` | See schema below | Parse JSON for TreeSHAP chart + pre-filled email draft |
| `evaluated_at` | `int` | Unix timestamp (seconds) | "Last evaluated" date/time |

#### Parsed `shap_values` JSON Schema

```json
{
  "model_version": "catboost_treeshap_oulad_v1",
  "shap_base_value": -0.14231,
  "shap_contributions": {
    "course_progress": 0.0124,
    "total_weeks": 0.0,
    "max_consecutive_days_without_access": 1.2451,
    "days_with_logs_avg": 0.612,
    "first_log_days_diff": 0.105,
    "missed_assigns": 0.8932,
    "delay_avg": 0.214,
    "quiz_avg_score": 0.451,
    "quiz_drop_pct": 0.189
  },
  "top_features": [
    {
      "feature": "max_consecutive_days_without_access",
      "value": 21.0,
      "shap_value": 1.2451
    },
    {
      "feature": "missed_assigns",
      "value": 3.0,
      "shap_value": 0.8932
    },
    {
      "feature": "days_with_logs_avg",
      "value": 0.25,
      "shap_value": 0.612
    }
  ],
  "email_draft": {
    "subject": "[Early Warning] Check-in on your progress in ...",
    "body": "Dear ..., ..."
  }
}
```

**FE Usage Notes for `shap_values`:**
- `top_features`: Always sorted by `|shap_value|` descending (up to 3 items). Use this for the "Top Contributing Factors" bar/list. Positive `shap_value` increases risk; negative `shap_value` decreases risk.
- `email_draft`: Pre-populates the lecturer's "Send Reminder / Intervention" modal (`subject` + `body`). Lecturers should be able to edit the text before sending.

---

### 3.2. Raw Behavioral Metrics (`mdl_local_early_warning_snapshots`)

If FE shows a student detail drawer/tooltip, these are the 9 extracted features stored per `(user_id, course_id, current_week)`:

| Column | Type | Meaning |
| :--- | :--- | :--- |
| `current_week` | `int` | Evaluation week number |
| `total_weeks` | `int` | Total course duration in weeks |
| `max_consecutive_days_without_access` | `int` | Longest inactivity gap (days) |
| `days_with_logs_avg` | `float` | Average active days per week |
| `first_log_days_diff` | `int` | Days from course start to first access |
| `missed_assigns` | `int` | Number of missed assignments |
| `delay_avg` | `float` | Average assignment submission delay (hours) |
| `quiz_avg_score` | `float` | Average quiz score (`0`–`100`) |
| `snapshot_date` | `int` | Unix timestamp when snapshot was extracted |

---

### 3.3. Course Threshold Settings (`mdl_local_early_warning_configs`)

For the **Course Early Warning Settings** UI, FE reads/updates `mdl_local_early_warning_configs`:

| Column | Default | Description |
| :--- | :--- | :--- |
| `total_weeks` | `15` | Course duration in weeks |
| `risk_threshold` | `0.5000` | Probability cutoff for `at_risk` (`borderline` floor is `max(0.25, risk_threshold * 0.6)`) |
| `inactivity_days_threshold` | `7` | Days of inactivity alert threshold |
| `quiz_drop_pct_threshold` | `20.0000` | Quiz score drop percentage threshold |
| `missed_assign_threshold` | `2` | Missed assignments threshold |

---

## 4. Direct FastAPI Endpoints Reference (`/early-warning/*`)

If debugging or building a Moodle Web Service proxy, FastAPI exposes:

| Method | Endpoint | Auth Header | Purpose |
| :--- | :--- | :--- | :--- |
| `GET` | `/early-warning/health` | Optional | Health & model load check |
| `GET` | `/early-warning/status` | `X-API-Key` | Model path, version, feature list |
| `POST` | `/early-warning/predict` | `X-API-Key` | Score a single student feature vector |
| `POST` | `/early-warning/predict-batch` | `X-API-Key` | Score `{ "items": [ ... ] }` in one call |

### Example `POST /early-warning/predict` Request

```json
{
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
  "risk_threshold": 0.5
}
```

### Error Handling States FE Should Support
- **HTTP `503` / `serviceunavailable`**: FastAPI service is down or the CatBoost model is not trained yet — show a non-blocking banner ("Early Warning analysis is currently unavailable").
- **Empty `mdl_local_early_warning_insights`**: Course has not been evaluated yet — show an empty state with a "Run Early Warning Evaluation" action (for lecturers with `local/early_warning:manage`) or "No warnings recorded yet" (for students).
