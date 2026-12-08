"""Detection: custom Philippine recognizers, context-aware scoring, the Luhn check and secrets."""

from conftest import types_found


def test_tin_needs_context_but_branch_format_does_not(scan_text):
    assert "PH_TIN" in types_found(scan_text("Applicant TIN: 123-456-789"))
    # A bare 3-3-3 number in a report is not reported: no context word raises its score
    assert "PH_TIN" not in types_found(scan_text("Reference 123-456-789 was printed on the receipt."))
    assert "PH_TIN" in types_found(scan_text("Supplier 123-456-789-000 registered."))


def test_sss_philhealth_and_pagibig_are_told_apart(scan_text):
    result = scan_text(
        "SSS No: 34-1234567-8\nPhilHealth No: 12-345678901-2\nPag-IBIG MID: 1234-5678-9012\n"
    )
    assert {"PH_SSS", "PH_PHILHEALTH", "PH_PAGIBIG"} <= types_found(result)


def test_philsys_number_with_context(scan_text):
    result = scan_text("PhilSys PSN: 4821-5530-1276-0938")
    assert "PH_PHILSYS" in types_found(result)


def test_context_boost_is_recorded(scan_text):
    finding = next(f for f in scan_text("TIN: 123-456-789")["findings"] if f["entity_type"] == "PH_TIN")
    assert finding["context"] is True
    assert finding["score"] >= 0.7


def test_philippine_mobile_numbers(scan_text):
    for number in ["0917-123-4567", "09171234567", "+63 917 123 4567", "+639171234567"]:
        assert "PH_MOBILE" in types_found(scan_text(f"Contact: {number}")), number


def test_credit_cards_must_pass_luhn(scan_text):
    assert "CREDIT_CARD" in types_found(scan_text("Card: 4111 1111 1111 1111"))
    # Same shape, wrong check digit: not a card
    assert "CREDIT_CARD" not in types_found(scan_text("Card: 4111 1111 1111 1112"))


def test_student_id_and_birth_date_need_context(scan_text):
    assert "STUDENT_ID" in types_found(scan_text("Student ID: 2023-00123"))
    assert "STUDENT_ID" not in types_found(scan_text("Invoice 2023-00123 was paid."))
    assert "BIRTH_DATE" in types_found(scan_text("Date of birth: 1990-05-12"))
    assert "BIRTH_DATE" not in types_found(scan_text("Released on 1990-05-12."))


def test_names_and_emails(scan_text):
    found = types_found(scan_text("The request was filed by Maria Clara Santos (maria.santos@example.com)."))
    assert {"PERSON", "EMAIL_ADDRESS"} <= found


def test_secrets(scan_text):
    result = scan_text(
        "db_password = Hunter2Secret!\n"
        "key AKIAIOSFODNN7EXAMPLE\n"
        "-----BEGIN RSA PRIVATE KEY-----\nMIIEowIBAAKCAQEA\n-----END RSA PRIVATE KEY-----\n"
    )
    assert {"PASSWORD_ASSIGNMENT", "AWS_ACCESS_KEY", "PRIVATE_KEY_BLOCK"} <= types_found(result)


def test_password_placeholders_are_not_secrets(scan_text):
    assert "PASSWORD_ASSIGNMENT" not in types_found(scan_text("password: ********"))


def test_disabled_entities_are_not_reported(scan_text):
    result = scan_text("Contact: 0917-123-4567, email juan@example.com", entities={"EMAIL_ADDRESS": 0.5})
    assert types_found(result) == {"EMAIL_ADDRESS"}


def test_minimum_score_per_entity(scan_text):
    # PH_TIN in dashed form scores 0.75 with context: a DPO threshold of 0.8 hides it
    result = scan_text("TIN: 123-456-789", entities={"PH_TIN": 0.8})
    assert result["findings_total"] == 0


def test_bank_account_needs_an_account_word(scan_text):
    # "account no." is the PDF's own example of a context word
    assert "BANK_ACCOUNT" in types_found(scan_text("Savings Account No.: 0123-4567-8901"))
    assert "BANK_ACCOUNT" in types_found(scan_text("Bank account 001234567890"))
    assert "BANK_ACCOUNT" not in types_found(scan_text("Batch 0123-4567-8901 was printed."))


def test_landline_numbers_and_mobiles_stay_distinct(scan_text):
    assert "PHONE_NUMBER" in types_found(scan_text("Office telephone: (087) 388-1234"))
    found = types_found(scan_text("Mobile: 0917-123-4567"))
    assert "PH_MOBILE" in found and "PHONE_NUMBER" not in found


def test_custom_rules_from_the_dpo(tmp_path):
    from leakshield_engine.engine import LeakShieldEngine

    engine = LeakShieldEngine(
        custom_rules=[
            {"entity": "EMPLOYEE_NUMBER", "regex": r"\bEMP-\d{4}\b", "score": 0.7, "context": ["employee"], "mask": "last4"},
            {"entity": "BROKEN_RULE", "regex": r"([unclosed", "score": 0.7, "context": [], "mask": "full"},
        ]
    )
    path = tmp_path / "staff.txt"
    path.write_text("Employee no: EMP-1042\nEmployee no: EMP-2210\n", encoding="utf-8")
    result = engine.scan_file(str(path), "txt", {"EMPLOYEE_NUMBER": 0.5})

    assert result["entity_counts"] == {"EMPLOYEE_NUMBER": 2}
    # A 4-digit number is too short to keep any digits visible
    assert result["findings"][0]["masked"] == "EMP-XXXX"
    assert all("1042" not in f["masked"] and "2210" not in f["masked"] for f in result["findings"])
    assert any("BROKEN_RULE" in w for w in engine.warnings)


def test_clean_text_raises_no_identifiers(scan_text):
    result = scan_text("The receiving counter opens at 8:00 AM. Please keep the queue numbers in order.")
    assert not types_found(result) - {"DATE_TIME"}
