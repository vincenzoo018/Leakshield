import os
import sys

import pytest

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))

from leakshield_engine.engine import LeakShieldEngine  # noqa: E402

ALL_ENTITIES = {
    entity: 0.5
    for entity in [
        "PERSON", "LOCATION", "DATE_TIME", "EMAIL_ADDRESS", "CREDIT_CARD", "PH_MOBILE", "PH_TIN", "PH_SSS",
        "PH_PHILHEALTH", "PH_PAGIBIG", "PH_PHILSYS", "STUDENT_ID", "BIRTH_DATE", "PRIVATE_KEY_BLOCK",
        "PASSWORD_ASSIGNMENT", "AWS_ACCESS_KEY", "IP_ADDRESS", "BANK_ACCOUNT", "PHONE_NUMBER",
    ]
}


@pytest.fixture(scope="session")
def engine() -> LeakShieldEngine:
    return LeakShieldEngine(model=os.environ.get("LEAKSHIELD_SPACY_MODEL", "en_core_web_sm"))


@pytest.fixture
def scan_text(engine, tmp_path):
    """Scans one text file with every entity enabled; returns the engine result."""

    def run(text: str, name: str = "sample.txt", entities: dict | None = None) -> dict:
        path = tmp_path / name
        path.write_text(text, encoding="utf-8")
        return engine.scan_file(str(path), path.suffix.lstrip("."), entities or ALL_ENTITIES)

    return run


def types_found(result: dict) -> set[str]:
    return set(result["entity_counts"])
