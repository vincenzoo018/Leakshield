"""Masking: every finding is masked by the Presidio Anonymizer before it leaves the engine."""

import json

from leakshield_engine.masking import Masker, keep_last_digits, mask_email, mask_words

masker = Masker()


def test_mobile_keeps_prefix_and_last_four():
    assert masker.mask("PH_MOBILE", "0917-123-4521") == "09XX-XXX-4521"


def test_ids_keep_at_most_last_four_digits():
    assert masker.mask("CREDIT_CARD", "4111 1111 1111 1111") == "XXXX XXXX XXXX 1111"
    assert masker.mask("PH_SSS", "34-1234567-8") == "XX-XXXX567-8"
    # Short numbers reveal less
    assert keep_last_digits("123-456-789") == "XXX-XXX-789"
    assert keep_last_digits("12345") == "XXXXX"


def test_names_emails_and_dates():
    assert mask_words("Juan Dela Cruz") == "J*** D*** C***"
    assert mask_email("juan.cruz@example.com") == "j***@e***.com"
    assert masker.mask("BIRTH_DATE", "1990-05-12") == "XXXX-XX-XX"


def test_secrets_are_fully_hidden():
    assert masker.mask("PASSWORD_ASSIGNMENT", "db_password = Hunter2Secret!") == "db_password = ********"
    assert masker.mask("PRIVATE_KEY_BLOCK", "-----BEGIN RSA PRIVATE KEY-----") == "[PRIVATE KEY BLOCK REDACTED]"
    assert masker.mask("AWS_ACCESS_KEY", "AKIAIOSFODNN7EXAMPLE").startswith("AKIA****")


def test_masked_value_never_equals_original():
    for entity, value in [("PH_TIN", "1234"), ("UNKNOWN", "abc"), ("PERSON", "Al")]:
        assert masker.mask(entity, value) != value


def test_scan_output_never_contains_raw_values(scan_text):
    secrets = ["0917-123-4521", "juan.cruz@example.com", "34-1234567-8", "4111 1111 1111 1111", "Hunter2Secret"]
    result = scan_text(
        "Name: Juan Cruz | Mobile: 0917-123-4521 | Email: juan.cruz@example.com\n"
        "SSS No: 34-1234567-8 | Card: 4111 1111 1111 1111\n"
        "db_password = Hunter2Secret!\n"
    )
    dumped = json.dumps(result)
    assert result["findings_total"] >= 5
    for value in secrets:
        assert value not in dumped
