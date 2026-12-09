"""Detection: custom Philippine recognizers, context-aware scoring, the Luhn check and spaCy NER."""

from conftest import types_found


def test_tin_needs_context_but_branch_format_does_not(scan_text):
    assert "PH_TIN" in types_found(scan_text("Applicant TIN: 123-456-789"))
    # A bare 3-3-3 number in a report is not reported: no context word raises its score
    assert "PH_TIN" not in types_found(scan_text("Reference 123-456-789 was printed on the receipt."))
    assert "PH_TIN" in types_found(scan_text("Supplier 123-456-789-000 registered."))


def test_sss_and_philhealth_are_told_apart(scan_text):
    result = scan_text("SSS No: 34-1234567-8\nPhilHealth No: 12-345678901-2\n")
    assert {"PH_SSS", "PH_PHILHEALTH"} <= types_found(result)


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


def test_disabled_entities_are_not_reported(scan_text):
    result = scan_text("Contact: 0917-123-4567, email juan@example.com", entities={"EMAIL_ADDRESS": 0.5})
    assert types_found(result) == {"EMAIL_ADDRESS"}


def test_minimum_score_per_entity(scan_text):
    # PH_TIN in dashed form scores 0.75 with context: a DPO threshold of 0.8 hides it
    result = scan_text("TIN: 123-456-789", entities={"PH_TIN": 0.8})
    assert result["findings_total"] == 0


def test_card_number_with_the_papers_account_no_context(scan_text):
    # "account no." is the PDF's own example of a context word
    finding = next(
        f for f in scan_text("Account No.: 4111 1111 1111 1111")["findings"] if f["entity_type"] == "CREDIT_CARD"
    )
    assert finding["masked"] == "XXXX XXXX XXXX 1111"


def test_clean_text_raises_no_identifiers(scan_text):
    result = scan_text("The receiving counter opens at 8:00 AM. Please keep the queue numbers in order.")
    assert not types_found(result) - {"DATE_TIME"}
