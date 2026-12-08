"""LeakShield engine entry point, run by Laravel (App\\Services\\LeakShield\\PresidioEngine).

    python scan.py            one JSON request on stdin, one JSON response on stdout
    python scan.py --health   engine status (versions, spaCy model, supported entities)

Request:  {"model": "en_core_web_sm", "files": [{"key": "1", "path": "...", "ext": "csv"}],
           "entities": {"PERSON": 0.6, ...}, "context": {"PH_TIN": ["tin", ...]},
           "custom": [{"entity": "EMPLOYEE_NUMBER", "regex": "EMP-\\d{4}", "score": 0.6, "context": [], "mask": "full"}],
           "max_chars": 2000000, "max_findings": 500}
Response: {"engine": {...}, "files": [{"key": "1", "ok": true, "error": null, "sha256": "...", "findings": [...],
           "entity_counts": {...}, "entity_records": {...}, ...}]}

Nothing but masked values, counts and file metadata is written to stdout; errors never quote file contents.
"""

from __future__ import annotations

import contextlib
import json
import os
import platform
import sys
import time

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))


def _write(payload: dict, stream) -> None:
    stream.write(json.dumps(payload, ensure_ascii=True).encode("ascii"))
    stream.flush()


def _versions(model: str) -> dict:
    from importlib.metadata import PackageNotFoundError, version

    def v(name: str) -> str | None:
        try:
            return version(name)
        except PackageNotFoundError:
            return None

    return {
        "name": "Microsoft Presidio",
        "python": platform.python_version(),
        "presidio_analyzer": v("presidio-analyzer"),
        "presidio_anonymizer": v("presidio-anonymizer"),
        "spacy": v("spacy"),
        "model": model,
        "model_version": v(model.replace("_", "-")) or v(model),
    }


def _safe_error(error: Exception) -> str:
    """A short reason that cannot quote file contents (parser messages sometimes do)."""
    if isinstance(error, FileNotFoundError):
        return "File not found (moved or deleted after it was listed)."
    if isinstance(error, PermissionError):
        return "Permission denied while reading the file."
    if isinstance(error, ValueError) and str(error).startswith("Unsupported file type"):
        return str(error)
    name = type(error).__name__
    if name in {"BadZipFile", "InvalidFileException", "PackageNotFoundError", "PDFSyntaxError", "PdfminerException"}:
        return f"The file could not be opened as its type ({name}); it may be damaged or mislabelled."
    return f"The file could not be read ({name})."


def main() -> int:
    out = sys.stdout.buffer
    model = os.environ.get("LEAKSHIELD_SPACY_MODEL", "en_core_web_sm")

    # Libraries may print to stdout; only the final JSON may go there
    with contextlib.redirect_stdout(sys.stderr):
        try:
            if "--health" in sys.argv:
                from leakshield_engine.engine import LeakShieldEngine

                started = time.perf_counter()
                engine = LeakShieldEngine(model=model)
                payload = {
                    "ok": True,
                    "engine": _versions(model),
                    "entities": engine.supported_entities(),
                    "load_seconds": round(time.perf_counter() - started, 2),
                }
            else:
                request = json.loads(sys.stdin.buffer.read().decode("utf-8") or "{}")
                model = request.get("model") or model
                from leakshield_engine.engine import LeakShieldEngine

                engine = LeakShieldEngine(
                    model=model,
                    context_overrides=request.get("context") or {},
                    custom_rules=request.get("custom") or [],
                )
                min_scores = {str(k): float(v) for k, v in (request.get("entities") or {}).items()}
                files = []
                for item in request.get("files") or []:
                    started = time.perf_counter()
                    try:
                        result = engine.scan_file(
                            item["path"],
                            item.get("ext") or os.path.splitext(item["path"])[1],
                            min_scores,
                            max_chars=int(request.get("max_chars") or 2_000_000),
                            max_findings=int(request.get("max_findings") or 500),
                        )
                        files.append({"key": item.get("key"), "ok": True, "error": None, **result,
                                      "seconds": round(time.perf_counter() - started, 3)})
                    except Exception as error:  # one bad file must not stop the scan
                        files.append({"key": item.get("key"), "ok": False, "error": _safe_error(error),
                                      "seconds": round(time.perf_counter() - started, 3)})
                payload = {"ok": True, "engine": {**_versions(model), "warnings": engine.warnings}, "files": files}
        except Exception as error:
            payload = {"ok": False, "error": f"Engine failed to start: {type(error).__name__}: {str(error)[:300]}",
                       "engine": {"python": platform.python_version(), "model": model}}
            _write(payload, out)
            return 1

    _write(payload, out)
    return 0


if __name__ == "__main__":
    sys.exit(main())
