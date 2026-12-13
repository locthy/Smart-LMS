"""Generate comparison charts from Early Warning benchmark_results.json.

Usage:
    python -m modules.early_warning.plot_benchmarks
    python -m modules.early_warning.plot_benchmarks --input models/early_warning/benchmark_results.json --output-dir ../report/images/early_warning
"""
from __future__ import annotations

import argparse
import json
from pathlib import Path
from typing import Any

import matplotlib
matplotlib.use("Agg")
import matplotlib.pyplot as plt
import numpy as np

REPO_ROOT = Path(__file__).resolve().parents[3]
DEFAULT_BENCHMARK_PATH = Path(__file__).resolve().parents[2] / "models" / "early_warning" / "benchmark_results.json"
DEFAULT_OUTPUT_DIR = REPO_ROOT / "report" / "images" / "early_warning"

METRICS: list[tuple[str, str]] = [
    ("accuracy", "Accuracy"),
    ("precision", "Precision"),
    ("recall", "Recall"),
    ("f1", "F1-Score"),
    ("roc_auc", "ROC-AUC"),
    ("pr_auc", "PR-AUC"),
]

CATBOOST_COLOR = "#1f77b4"
XGBOOST_COLOR = "#2ca02c"
MLP_COLOR = "#ff7f0e"


def _get_models(overall: dict[str, Any]) -> list[tuple[str, str, str, str, str]]:
    """Return list of (key, label, color, marker, linestyle) present in benchmark JSON."""
    catalog = [
        ("catboost", "CatBoost", CATBOOST_COLOR, "o", "-"),
        ("xgboost", "XGBoost", XGBOOST_COLOR, "^", "-."),
        ("mlp_baseline", "MLP Baseline", MLP_COLOR, "s", "--"),
    ]
    return [entry for entry in catalog if entry[0] in overall]


def _apply_clean_style(ax: plt.Axes) -> None:
    ax.spines["top"].set_visible(False)
    ax.spines["right"].set_visible(False)
    ax.grid(axis="y", linestyle="--", alpha=0.35)
    ax.set_axisbelow(True)


def plot_overall_comparison(results: dict[str, Any], output_path: Path) -> None:
    """Plot grouped bar chart of benchmarked models on overall 30% holdout."""
    overall = results["overall_holdout_30pct"]
    models = _get_models(overall)
    labels = [label for _, label in METRICS]

    x = np.arange(len(labels))
    n_models = len(models)
    width = 0.78 / n_models

    fig, ax = plt.subplots(figsize=(11, 5.6), dpi=300)
    for idx, (key, name, color, _, _) in enumerate(models):
        vals = [overall[key][k] for k, _ in METRICS]
        offset = (idx - (n_models - 1) / 2.0) * width
        bars = ax.bar(x + offset, vals, width, label=name, color=color, edgecolor="white")
        for bar in bars:
            height = bar.get_height()
            ax.annotate(
                f"{height:.3f}",
                xy=(bar.get_x() + bar.get_width() / 2, height),
                xytext=(0, 3),
                textcoords="offset points",
                ha="center",
                va="bottom",
                fontsize=7.2,
            )

    n_test = results.get("n_test", "?")
    dataset_label = results.get("dataset", "oviedo").upper()
    ax.set_title(
        f"Overall Holdout Performance — {dataset_label} (30% Test Set, n={n_test:,})",
        fontsize=13,
        fontweight="bold",
        pad=12,
    )
    ax.set_ylabel("Score", fontsize=11)
    ax.set_xticks(x)
    ax.set_xticklabels(labels, fontsize=10)
    ax.set_ylim(0.0, 1.08)
    ax.legend(frameon=False, fontsize=10, loc="upper right", ncol=n_models)
    _apply_clean_style(ax)

    fig.tight_layout()
    fig.savefig(output_path, bbox_inches="tight")
    plt.close(fig)


def plot_by_course_progress(results: dict[str, Any], output_path: Path) -> None:
    """Plot 2x2 grid of key metrics across course progress checkpoints."""
    by_prog = results["by_course_progress"]
    stages = list(by_prog.keys())
    models = _get_models(results["overall_holdout_30pct"])
    x = np.arange(len(stages))

    panel_metrics = [
        ("recall", "Recall (Sensitivity)"),
        ("f1", "F1-Score"),
        ("roc_auc", "ROC-AUC"),
        ("pr_auc", "PR-AUC"),
    ]

    fig, axes = plt.subplots(2, 2, figsize=(11.5, 7.6), dpi=300, sharex=True, sharey=True)
    for ax, (key, title) in zip(axes.flat, panel_metrics):
        for idx, (m_key, m_name, color, marker, linestyle) in enumerate(models):
            vals = [by_prog[s][m_key][key] for s in stages]
            ax.plot(x, vals, marker=marker, linewidth=2.1, linestyle=linestyle, color=color, label=m_name)
            y_offset = (idx - 1) * 11
            for xi, v in enumerate(vals):
                ax.annotate(
                    f"{v:.3f}",
                    (xi, v),
                    textcoords="offset points",
                    xytext=(0, y_offset if abs(y_offset) > 0 else 6),
                    ha="center",
                    fontsize=7.2,
                    color=color,
                )

        ax.set_title(title, fontsize=11, fontweight="bold")
        ax.set_xticks(x)
        ax.set_xticklabels(stages, fontsize=9.5)
        ax.set_ylim(0.35, 1.03)
        _apply_clean_style(ax)

    dataset_label = results.get("dataset", "oviedo").upper()
    axes[0, 0].legend(frameon=False, fontsize=9.2, loc="lower right")
    fig.supxlabel("Course Progress Checkpoint", fontsize=11)
    fig.supylabel("Score", fontsize=11)
    fig.suptitle(f"Early Warning Model Performance by Course Progress ({dataset_label})", fontsize=13.5, fontweight="bold", y=0.98)

    fig.tight_layout()
    fig.savefig(output_path, bbox_inches="tight")
    plt.close(fig)


def plot_precision_recall_by_progress(results: dict[str, Any], output_path: Path) -> None:
    """Plot Precision and Recall side-by-side across course progress checkpoints."""
    by_prog = results["by_course_progress"]
    stages = list(by_prog.keys())
    models = _get_models(results["overall_holdout_30pct"])
    x = np.arange(len(stages))
    n_models = len(models)
    width = 0.78 / n_models

    fig, (ax_prec, ax_rec) = plt.subplots(1, 2, figsize=(12, 4.9), dpi=300, sharey=True)

    for ax, metric_key, title in (
        (ax_prec, "precision", "Precision (Fewer False Alarms)"),
        (ax_rec, "recall", "Recall (At-Risk Detection Rate)"),
    ):
        for idx, (m_key, m_name, color, _, _) in enumerate(models):
            vals = [by_prog[s][m_key][metric_key] for s in stages]
            offset = (idx - (n_models - 1) / 2.0) * width
            bars = ax.bar(x + offset, vals, width, label=m_name, color=color, edgecolor="white")
            for bar in bars:
                h = bar.get_height()
                ax.annotate(
                    f"{h:.2f}",
                    xy=(bar.get_x() + bar.get_width() / 2, h),
                    xytext=(0, 3),
                    textcoords="offset points",
                    ha="center",
                    va="bottom",
                    fontsize=7.2,
                )

        ax.set_title(title, fontsize=11, fontweight="bold")
        ax.set_xticks(x)
        ax.set_xticklabels(stages, fontsize=9.5)
        ax.set_xlabel("Course Progress", fontsize=10)
        ax.set_ylim(0.0, 1.08)
        _apply_clean_style(ax)

    dataset_label = results.get("dataset", "oviedo").upper()
    ax_prec.set_ylabel("Score", fontsize=10.5)
    ax_rec.legend(frameon=False, fontsize=9.5, loc="lower right")
    fig.suptitle(f"Precision vs. Recall Trade-off Across Course Progress ({dataset_label})", fontsize=13, fontweight="bold", y=1.02)

    fig.tight_layout()
    fig.savefig(output_path, bbox_inches="tight")
    plt.close(fig)


def generate_all_plots(benchmark_path: Path, output_dir: Path) -> list[Path]:
    """Read benchmark JSON and generate all comparison PNGs into output_dir."""
    results = json.loads(benchmark_path.read_text(encoding="utf-8"))
    output_dir.mkdir(parents=True, exist_ok=True)

    outputs = [
        output_dir / "overall_metrics_comparison.png",
        output_dir / "metrics_by_course_progress.png",
        output_dir / "precision_recall_by_progress.png",
    ]
    plot_overall_comparison(results, outputs[0])
    plot_by_course_progress(results, outputs[1])
    plot_precision_recall_by_progress(results, outputs[2])
    return outputs


def main() -> None:
    parser = argparse.ArgumentParser(description="Plot Early Warning CatBoost vs. MLP benchmark charts.")
    parser.add_argument("--input", type=Path, default=DEFAULT_BENCHMARK_PATH, help="Path to benchmark_results.json")
    parser.add_argument("--output-dir", type=Path, default=DEFAULT_OUTPUT_DIR, help="Directory to save PNG charts")
    args = parser.parse_args()

    generated = generate_all_plots(args.input, args.output_dir)
    for path in generated:
        print(f"Saved: {path}")


if __name__ == "__main__":
    main()
