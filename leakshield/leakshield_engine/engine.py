"""The scanning engine: Presidio AnalyzerEngine (spaCy NER + built-in and custom recognizers) and the Masker.

scan_file() extracts a file's records, analyzes them in chunks, keeps the findings that clear each entity's minimum
confidence (set by the DPO under Detection Rules), resolves overlapping findings, masks every value and returns only
masked values, counts and the records each entity was found in. Raw values never leave this module.
"""

from __future__ import annotations

import bisect
import hashlib
import os
from collections import Counter, defaultdict

from presidio_analyzer import AnalyzerEngine, RecognizerRegistry, RecognizerResult
from presidio_analyzer.nlp_engine import NlpEngineProvider

from .extract import extract
from .masking import Masker
from .recognizers import (
    GENERIC_ENTITIES,
    NER_ENTITIES,
    build_custom_recognizers,
    build_custom_rules,
    build_phone_recognizer,
)

CHUNK_CHARS = 4000
DEFAULT_MIN_SCORE = 0.5

# Field labels that spaCy's small model sometimes tags as a PERSON or LOCATION ("Birth Date", "Email").
# They are passed to Presidio as an exact-match allow list, together with the column headers of the file itself.
FIELD_LABELS = {
    "Name", "Full Name", "First Name", "Last Name", "Middle Name", "Applicant", "Applicant Name", "Client Name",
    "Email", "Email Address", "E-mail", "Mobile", "Mobile Number", "Mobile No", "Contact", "Contact Number",
    "Contact No", "Phone", "Telephone", "Address", "Home Address", "Birth Date", "Date of Birth", "Birthday", "DOB",
    "Position", "Designation", "Department", "Office", "Remarks", "Signature", "Date", "Status", "School",
}
FIELD_LABELS |= {label.lower() for label in FIELD_LABELS} | {label.upper() for label in FIELD_LABELS}


class LeakShieldEngine:
    def __init__(
        self,
        model: str = "en_core_web_sm",
        context_overrides: dict[str, list[str]] | None = None,
        custom_rules: list[dict] | None = None,
    ) -> None:
        self.model = model
        provider = NlpEngineProvider(
            nlp_configuration={"nlp_engine_name": "spacy", "models": [{"lang_code": "en", "model_name": model}]}
        )
        self.nlp_engine = provider.create_engine()

        registry = RecognizerRegistry(supported_languages=["en"])
        registry.load_predefined_recognizers(languages=["en"], nlp_engine=self.nlp_engine)
        for recognizer in build_custom_recognizers(context_overrides):
            registry.add_recognizer(recognizer)
        # Phone numbers: Presidio's default regions (US, UK, ...) replaced by the Philippines
        registry.remove_recognizer("PhoneRecognizer")
        registry.add_recognizer(build_phone_recognizer())
        # The DPO's custom pattern rules, configured in LeakShield without changing this code
        custom, self.warnings = build_custom_rules(custom_rules or [])
        for recognizer in custom:
            registry.add_recognizer(recognizer)
        self.mask_styles = {str(r.get("entity")): str(r.get("mask") or "full") for r in custom_rules or []}
        # Built-in pattern recognizers (email, credit card) take the DPO's context words too
        for recognizer in registry.recognizers:
            entity = recognizer.supported_entities[0] if recognizer.supported_entities else None
            if context_overrides and entity in context_overrides and hasattr(recognizer, "context"):
                if recognizer.name not in {"SpacyRecognizer"}:
                    recognizer.context = [w.strip().lower() for w in context_overrides[entity] if w and w.strip()]

        self.analyzer = AnalyzerEngine(registry=registry, nlp_engine=self.nlp_engine, supported_languages=["en"])
        self.masker = Masker()

    def supported_entities(self) -> list[str]:
        return sorted(self.analyzer.get_supported_entities(language="en"))

    # ── scanning ──────────────────────────────────────────────────────────────────────────────────────────────────

    def scan_file(
        self,
        path: str,
        ext: str,
        min_scores: dict[str, float],
        max_chars: int = 2_000_000,
        max_findings: int = 500,
    ) -> dict:
        """Scans one file. `min_scores` maps each enabled entity type to its minimum confidence."""
        result = {
            "sha256": sha256_of(path),
            "size": os.path.getsize(path),
            "records": 0,
            "chars": 0,
            "truncated": False,
            "note": None,
            "findings": [],
            "findings_total": 0,
            "entity_counts": {},
            "entity_records": {},
            "max_scores": {},
        }

        extracted = extract(path, ext, max_chars)
        result.update(records=len(extracted.records), chars=extracted.chars, truncated=extracted.truncated, note=extracted.note)
        if not extracted.records or not min_scores:
            return result

        entities = sorted(min_scores)
        floor = min(min_scores.values()) if min_scores else DEFAULT_MIN_SCORE
        counts: Counter[str] = Counter()
        records_by_entity: dict[str, set[int]] = defaultdict(set)
        max_scores: dict[str, float] = {}
        findings: list[dict] = []

        allow_list = sorted(FIELD_LABELS | extracted.labels)

        for text, starts, first_index in _chunks(extracted.records):
            analyzed = self.analyzer.analyze(
                text=text,
                language="en",
                entities=entities,
                score_threshold=floor,
                allow_list=allow_list,
                # Keeps the explanation, which says whether a context word raised the score
                return_decision_process=True,
            )
            kept = [r for r in analyzed if r.score >= min_scores.get(r.entity_type, DEFAULT_MIN_SCORE)]
            for found in resolve_overlaps(kept):
                record_index = first_index + bisect.bisect_right(starts, found.start) - 1
                entity = found.entity_type
                counts[entity] += 1
                records_by_entity[entity].add(record_index)
                max_scores[entity] = max(max_scores.get(entity, 0.0), round(found.score, 2))
                if len(findings) < max_findings:
                    findings.append(
                        {
                            "entity_type": entity,
                            "masked": self.masker.mask(entity, text[found.start:found.end], self.mask_styles.get(entity)),
                            "score": round(found.score, 2),
                            "record": record_index,
                            "location": extracted.records[record_index][0],
                            "method": detection_method(found),
                            "context": context_boosted(found),
                        }
                    )

        result.update(
            findings=findings,
            findings_total=sum(counts.values()),
            entity_counts=dict(sorted(counts.items())),
            entity_records={entity: sorted(indexes) for entity, indexes in sorted(records_by_entity.items())},
            max_scores=max_scores,
        )
        return result


# ── helpers ───────────────────────────────────────────────────────────────────────────────────────────────────────


def sha256_of(path: str) -> str:
    """SHA-256 fingerprint (hashlib): identifies a file, and its renamed copies, without keeping its contents."""
    digest = hashlib.sha256()
    with open(path, "rb") as handle:
        for block in iter(lambda: handle.read(1024 * 1024), b""):
            digest.update(block)
    return digest.hexdigest()


def _chunks(records: list[tuple[str, str]]):
    """Groups consecutive records into texts of about CHUNK_CHARS; yields (text, record start offsets, first index)."""
    text_parts: list[str] = []
    starts: list[int] = []
    first = 0
    length = 0
    for index, (_, record) in enumerate(records):
        if text_parts and length + len(record) > CHUNK_CHARS:
            yield "\n".join(text_parts), starts, first
            text_parts, starts, first, length = [], [], index, 0
        starts.append(length)
        text_parts.append(record)
        length += len(record) + 1
    if text_parts:
        yield "\n".join(text_parts), starts, first


def detection_method(found: RecognizerResult) -> str:
    name = (found.recognition_metadata or {}).get(RecognizerResult.RECOGNIZER_NAME_KEY, "")
    if name == "SpacyRecognizer" or (found.entity_type in NER_ENTITIES and "Spacy" in name):
        return "ner"
    if found.entity_type == "CREDIT_CARD":
        return "checksum"
    return "pattern"


def context_boosted(found: RecognizerResult) -> bool:
    """True when a context word near the match raised its confidence (Detection Technique 3)."""
    explanation = found.analysis_explanation
    if explanation is not None and getattr(explanation, "supportive_context_word", ""):
        return True
    return bool((found.recognition_metadata or {}).get(RecognizerResult.IS_SCORE_ENHANCED_BY_CONTEXT_KEY, False))


def resolve_overlaps(results: list[RecognizerResult]) -> list[RecognizerResult]:
    """Where findings overlap, one wins: a specific entity over a generic one, then the higher score, then the longer."""

    def priority(r: RecognizerResult):
        return (r.entity_type not in GENERIC_ENTITIES, r.score, r.end - r.start)

    chosen: list[RecognizerResult] = []
    for candidate in sorted(results, key=priority, reverse=True):
        if all(candidate.end <= kept.start or candidate.start >= kept.end for kept in chosen):
            chosen.append(candidate)
    return sorted(chosen, key=lambda r: r.start)
