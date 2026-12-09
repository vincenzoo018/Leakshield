"""Masking of findings with the Presidio Anonymizer, before anything is displayed, stored or reported.

Each entity type has its own masking operator (a Presidio "custom" operator). Identifiers keep at most their last
four digits so a reviewer can tell findings apart ("09XX-XXX-4521"); names and places keep only their initials.
A masked value is never equal to the original: if an operator would leave it unchanged it is masked completely.
"""

from __future__ import annotations

import re
from typing import Callable

from presidio_anonymizer import AnonymizerEngine
from presidio_anonymizer.entities import OperatorConfig, RecognizerResult

DIGIT_MASK = "X"
CHAR_MASK = "*"

ID_ENTITIES = {
    "PH_TIN",
    "PH_SSS",
    "PH_PHILHEALTH",
    "STUDENT_ID",
    "CREDIT_CARD",
}


def keep_last_digits(value: str, keep: int = 4, keep_first: int = 0) -> str:
    """Replace digits with X except the first `keep_first` and the last `keep`.

    Short numbers reveal less: under 7 digits nothing is kept, under 10 digits at most the last 3, and at least
    5 digits are always hidden.
    """
    digits = sum(ch.isdigit() for ch in value)
    if digits < 7:
        keep, keep_first = 0, 0
    elif digits < 10:
        keep, keep_first = min(keep, 3), 0
    keep_first = min(keep_first, max(0, digits - keep - 5))
    out, seen = [], 0
    for ch in value:
        if ch.isdigit():
            seen += 1
            visible = seen <= keep_first or seen > digits - keep
            out.append(ch if visible else DIGIT_MASK)
        else:
            out.append(ch)
    return "".join(out)


def mask_mobile(value: str) -> str:
    # The network prefix "09" stays, as in 09XX-XXX-4521
    return keep_last_digits(value, keep=4, keep_first=2)


def mask_words(value: str) -> str:
    """Juan Dela Cruz -> J*** D*** C***"""
    words = [w for w in re.split(r"\s+", value.strip()) if w]
    return " ".join((w[0] + CHAR_MASK * 3) if w[0].isalnum() else CHAR_MASK * 3 for w in words) or CHAR_MASK * 3


def mask_email(value: str) -> str:
    """juan.cruz@example.com -> j***@e***.com"""
    local, _, domain = value.partition("@")
    parts = domain.split(".")
    tld = parts[-1] if len(parts) > 1 else ""
    host = parts[0] if parts else ""
    masked_domain = (host[:1] + CHAR_MASK * 3) + (("." + tld) if tld else "")
    return (local[:1] + CHAR_MASK * 3) + "@" + masked_domain


def mask_all_alnum(value: str) -> str:
    """Dates and other values: every letter and digit hidden, punctuation kept (1990-05-12 -> XXXX-XX-XX)."""
    return "".join(DIGIT_MASK if ch.isdigit() else (CHAR_MASK if ch.isalpha() else ch) for ch in value)


def mask_default(value: str) -> str:
    return mask_all_alnum(value)


MASKERS: dict[str, Callable[[str], str]] = {
    "PH_MOBILE": mask_mobile,
    "PERSON": mask_words,
    "LOCATION": mask_words,
    "NRP": mask_words,
    "EMAIL_ADDRESS": mask_email,
    "DATE_TIME": mask_all_alnum,
    "BIRTH_DATE": mask_all_alnum,
    **{entity: keep_last_digits for entity in ID_ENTITIES},
}


class Masker:
    """Masks one detected value with the Presidio AnonymizerEngine and the entity's operator."""

    def __init__(self) -> None:
        self.engine = AnonymizerEngine()

    def mask(self, entity_type: str, value: str) -> str:
        operator = MASKERS.get(entity_type, mask_default)
        result = self.engine.anonymize(
            text=value,
            analyzer_results=[RecognizerResult(entity_type=entity_type, start=0, end=len(value), score=1.0)],
            operators={entity_type: OperatorConfig("custom", {"lambda": operator})},
        )
        masked = result.text
        if masked == value or not masked:
            masked = CHAR_MASK * max(3, min(len(value), 12))
        # One line, bounded length: a masked value is a label, not a copy of the text
        return re.sub(r"\s+", " ", masked).strip()[:80]
