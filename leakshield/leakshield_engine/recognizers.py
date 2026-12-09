"""Custom Presidio recognizers for the local formats in the project paper: TIN, SSS, PhilHealth and student ID
numbers, Philippine mobile numbers, and birth dates.

Formats that also look like ordinary numbers get a low base score. Presidio's context-aware enhancer adds to it when
a supporting word ("TIN", "SSS", "contact", "birth") appears just before the match, so a bare number in a report stays
below the reporting threshold while "TIN: 123-456-789" is reported (Detection Technique 3: context-aware scoring).
Email addresses and credit card numbers (with the Luhn check) come from Presidio's built-in recognizers; names,
locations and dates from spaCy named-entity recognition.
"""

from __future__ import annotations

from presidio_analyzer import Pattern, PatternRecognizer

# Separator-aware boundaries: a match may not sit inside a longer run of digits or dashes
_NB = r"(?<![\d-])"
_NA = r"(?![\d-])"

_MONTHS = (
    r"(?:Jan(?:uary)?|Feb(?:ruary)?|Mar(?:ch)?|Apr(?:il)?|May|June?|July?|Aug(?:ust)?|"
    r"Sep(?:t(?:ember)?)?|Oct(?:ober)?|Nov(?:ember)?|Dec(?:ember)?)"
)

# entity -> recognizer name, patterns (name, regex, base score) and context words.
# Context words are matched by Presidio as substrings of the lemmatized words just before a match.
DEFINITIONS: dict[str, dict] = {
    "PH_TIN": {
        "name": "PhilippineTinRecognizer",
        "patterns": [
            ("TIN with branch code", _NB + r"\d{3}-\d{3}-\d{3}-\d{3,5}" + _NA, 0.6),
            ("TIN (dashed)", _NB + r"\d{3}-\d{3}-\d{3}" + _NA, 0.4),
            ("TIN (digits only)", r"(?<!\d)\d{9}(?:\d{3})?(?!\d)", 0.2),
        ],
        "context": ["tin", "tax", "taxpayer", "bir"],
    },
    "PH_SSS": {
        "name": "PhilippineSssRecognizer",
        "patterns": [
            ("SSS (dashed)", _NB + r"\d{2}-\d{7}-\d" + _NA, 0.55),
            ("SSS (digits only)", r"(?<!\d)\d{10}(?!\d)", 0.2),
        ],
        "context": ["sss", "social", "security"],
    },
    "PH_PHILHEALTH": {
        "name": "PhilippinePhilHealthRecognizer",
        "patterns": [
            ("PhilHealth (dashed)", _NB + r"\d{2}-\d{9}-\d" + _NA, 0.55),
            ("PhilHealth (digits only)", r"(?<!\d)\d{12}(?!\d)", 0.2),
        ],
        "context": ["philhealth", "phic", "health", "insurance"],
    },
    "PH_MOBILE": {
        "name": "PhilippineMobileRecognizer",
        "patterns": [
            ("PH mobile number", r"(?<![\d+])(?:\+?63[\s-]?|0)9\d{2}[\s-]?\d{3}[\s-]?\d{4}(?!\d)", 0.7),
        ],
        "context": ["mobile", "cell", "contact", "phone", "tel", "sms", "viber"],
    },
    "STUDENT_ID": {
        "name": "StudentIdRecognizer",
        "patterns": [
            ("Student number (year-sequence)", _NB + r"(?:19|20)\d{2}-\d{4,6}" + _NA, 0.2),
        ],
        "context": ["student", "scholar", "learner", "enrollee"],
    },
    "BIRTH_DATE": {
        "name": "BirthDateRecognizer",
        "patterns": [
            ("ISO date", r"\b(?:19|20)\d{2}-(?:0[1-9]|1[0-2])-(?:0[1-9]|[12]\d|3[01])\b", 0.2),
            ("Numeric date", r"\b(?:0?[1-9]|1[0-2])/(?:0?[1-9]|[12]\d|3[01])/(?:19|20)\d{2}\b", 0.2),
            ("Written date", r"\b" + _MONTHS + r"\.? \d{1,2}, (?:19|20)\d{2}\b", 0.2),
        ],
        "context": ["birth", "birthday", "dob", "born", "bday"],
    },
}

# Entities found by spaCy named-entity recognition through Presidio's SpacyRecognizer
NER_ENTITIES = {"PERSON", "LOCATION", "DATE_TIME", "NRP"}

# Broad entities that give way to a specific one covering the same text (e.g. DATE_TIME vs BIRTH_DATE)
GENERIC_ENTITIES = {"DATE_TIME", "LOCATION", "NRP", "ORGANIZATION"}


def build_custom_recognizers(context_overrides: dict[str, list[str]] | None = None) -> list[PatternRecognizer]:
    """One PatternRecognizer per custom entity; the DPO's context words (Detection Rules) replace the defaults."""
    overrides = context_overrides or {}
    recognizers = []
    for entity, spec in DEFINITIONS.items():
        context = overrides.get(entity, spec["context"])
        recognizers.append(
            PatternRecognizer(
                supported_entity=entity,
                name=spec["name"],
                patterns=[Pattern(name=name, regex=regex, score=score) for name, regex, score in spec["patterns"]],
                context=[word.strip().lower() for word in context if word and word.strip()],
            )
        )
    return recognizers
