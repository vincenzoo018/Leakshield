"""Custom Presidio recognizers: Philippine government IDs, mobile numbers, student IDs, birth dates and secrets.

Formats that also look like ordinary numbers get a low base score. Presidio's context-aware enhancer adds to it when
a supporting word ("TIN", "SSS", "mobile", "birth") appears just before the match, so a bare number in a report stays
below the reporting threshold while "TIN: 123-456-789" is reported (Detection Technique 3: context-aware scoring).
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
    "PH_PAGIBIG": {
        "name": "PhilippinePagIbigRecognizer",
        "patterns": [
            ("Pag-IBIG MID (dashed)", _NB + r"\d{4}-\d{4}-\d{4}" + _NA, 0.35),
        ],
        "context": ["ibig", "pagibig", "hdmf", "mid"],
    },
    "PH_PHILSYS": {
        "name": "PhilippinePhilSysRecognizer",
        "patterns": [
            ("PhilSys PSN (dashed)", _NB + r"\d{4}-\d{4}-\d{4}-\d{4}" + _NA, 0.35),
            ("PhilSys PSN (spaced)", r"(?<!\d)\d{4} \d{4} \d{4} \d{4}(?!\d)", 0.3),
        ],
        "context": ["philsys", "psn", "national", "philid", "pcn"],
    },
    "PH_MOBILE": {
        "name": "PhilippineMobileRecognizer",
        "patterns": [
            ("PH mobile number", r"(?<![\d+])(?:\+?63[\s-]?|0)9\d{2}[\s-]?\d{3}[\s-]?\d{4}(?!\d)", 0.7),
        ],
        "context": ["mobile", "cell", "contact", "phone", "tel", "sms", "viber"],
    },
    "BANK_ACCOUNT": {
        "name": "BankAccountRecognizer",
        "patterns": [
            # 10-16 digits, plain or grouped; only reported with a context word ("Account No.", "bank", "savings")
            ("Account number (grouped)", _NB + r"\d{4}[- ]\d{4}[- ]\d{2,8}" + _NA, 0.2),
            ("Account number (digits only)", r"(?<!\d)\d{10,16}(?!\d)", 0.2),
        ],
        "context": ["account", "acct", "bank", "savings", "deposit", "atm"],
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
    "PRIVATE_KEY_BLOCK": {
        "name": "PrivateKeyRecognizer",
        "patterns": [
            (
                "PEM private key header",
                r"-----BEGIN (?:RSA |EC |DSA |OPENSSH |ENCRYPTED |PGP )?PRIVATE KEY(?: BLOCK)?-----",
                0.95,
            ),
        ],
        "context": [],
    },
    "PASSWORD_ASSIGNMENT": {
        "name": "PasswordAssignmentRecognizer",
        "patterns": [
            (
                "Password assignment",
                # The value must not be a placeholder such as "********" or "xxxx"
                r"\b(?:password|passwd|pwd|passphrase|db_password|secret_key|client_secret)\b\s*[:=]\s*[\"']?"
                r"(?![*xX•]{4,})[^\s\"']{4,}",
                0.75,
            ),
        ],
        "context": [],
    },
    "AWS_ACCESS_KEY": {
        "name": "AwsAccessKeyRecognizer",
        "patterns": [
            ("AWS access key id", r"\b(?:AKIA|ASIA)[0-9A-Z]{16}\b", 0.85),
        ],
        "context": ["aws", "access", "key"],
    },
}

# Entities found by spaCy named-entity recognition through Presidio's SpacyRecognizer
NER_ENTITIES = {"PERSON", "LOCATION", "DATE_TIME", "NRP"}

# Broad entities that give way to a specific one covering the same text (e.g. DATE_TIME vs BIRTH_DATE,
# PHONE_NUMBER vs PH_MOBILE)
GENERIC_ENTITIES = {"DATE_TIME", "LOCATION", "NRP", "ORGANIZATION", "PHONE_NUMBER"}


def build_phone_recognizer():
    """Presidio's PhoneRecognizer (Google's phonenumbers library) for Philippine numbers, landlines included."""
    from presidio_analyzer.predefined_recognizers import PhoneRecognizer

    return PhoneRecognizer(
        supported_regions=("PH",),
        context=["phone", "tel", "telephone", "landline", "contact", "fax"],
    )


def build_custom_rules(rules: list[dict]) -> tuple[list[PatternRecognizer], list[str]]:
    """The DPO's own pattern rules (Detection Rules → New custom rule): one recognizer each, built for this scan.

    Returns the recognizers and a warning for every rule that could not be used (e.g. an invalid expression).
    """
    import regex

    recognizers, warnings = [], []
    for rule in rules or []:
        entity = str(rule.get("entity") or "").strip()
        expression = str(rule.get("regex") or "")
        if not entity or not expression:
            continue
        try:
            regex.compile(expression)
        except regex.error as error:
            warnings.append(f"{entity}: the pattern is not a valid regular expression ({error}).")
            continue
        score = min(1.0, max(0.01, float(rule.get("score") or 0.6)))
        recognizers.append(
            PatternRecognizer(
                supported_entity=entity,
                name=f"Custom_{entity}",
                patterns=[Pattern(name=f"{entity} (custom)", regex=expression, score=score)],
                context=[w.strip().lower() for w in rule.get("context") or [] if w and w.strip()],
            )
        )
    return recognizers, warnings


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
