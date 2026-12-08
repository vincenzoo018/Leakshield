"""Extraction of TXT, CSV, DOCX, PDF and XLSX files into records, and per-record counting."""

import csv

import pytest

from conftest import ALL_ENTITIES
from leakshield_engine.extract import extract


def test_csv_rows_carry_their_headers(tmp_path):
    path = tmp_path / "list.csv"
    with open(path, "w", newline="", encoding="utf-8") as handle:
        writer = csv.writer(handle)
        writer.writerow(["Full Name", "Mobile Number"])
        writer.writerow(["Juan Cruz", "0917-123-4567"])
    result = extract(str(path), "csv")
    assert result.records[1] == ("Row 2", "Full Name: Juan Cruz | Mobile Number: 0917-123-4567")
    assert {"Full Name", "Mobile Number"} <= result.labels


def test_docx_paragraphs_and_tables(tmp_path):
    docx = pytest.importorskip("docx")
    document = docx.Document()
    document.add_paragraph("Request letter")
    table = document.add_table(rows=2, cols=2)
    table.rows[0].cells[0].text, table.rows[0].cells[1].text = "Name", "TIN"
    table.rows[1].cells[0].text, table.rows[1].cells[1].text = "Ana Reyes", "123-456-789"
    path = tmp_path / "letter.docx"
    document.save(path)
    texts = [text for _, text in extract(str(path), "docx").records]
    assert "Request letter" in texts
    assert "Name: Ana Reyes | TIN: 123-456-789" in texts


def test_xlsx_rows(tmp_path):
    openpyxl = pytest.importorskip("openpyxl")
    book = openpyxl.Workbook()
    book.active.append(["Student ID", "Email"])
    book.active.append(["2023-00123", "ana@example.com"])
    path = tmp_path / "list.xlsx"
    book.save(path)
    records = extract(str(path), "xlsx").records
    assert records[-1][1] == "Student ID: 2023-00123 | Email: ana@example.com"


def test_pdf_lines(tmp_path):
    fpdf = pytest.importorskip("fpdf")
    pdf = fpdf.FPDF()
    pdf.add_page()
    pdf.set_font("Helvetica", size=11)
    pdf.cell(0, 8, "Contact: 0917-123-4567")
    path = tmp_path / "notice.pdf"
    pdf.output(str(path))
    records = extract(str(path), "pdf").records
    assert records and records[0][0] == "Page 1 · Line 1"


def test_character_budget_truncates(tmp_path):
    path = tmp_path / "big.txt"
    path.write_text("\n".join(["x" * 50] * 100), encoding="utf-8")
    result = extract(str(path), "txt", max_chars=500)
    assert result.truncated and result.chars <= 500


def test_unsupported_type(tmp_path):
    path = tmp_path / "image.png"
    path.write_bytes(b"\x89PNG")
    with pytest.raises(ValueError):
        extract(str(path), "png")


def test_records_are_counted_per_row(engine, tmp_path):
    path = tmp_path / "masterlist.csv"
    with open(path, "w", newline="", encoding="utf-8") as handle:
        writer = csv.writer(handle)
        writer.writerow(["Name", "Mobile", "Email"])
        for i in range(12):
            writer.writerow([f"Person {i}", f"0917-123-{i:04d}", f"person{i}@example.com"])
    result = engine.scan_file(str(path), "csv", ALL_ENTITIES)
    assert result["entity_counts"]["PH_MOBILE"] == 12
    assert len(result["entity_records"]["PH_MOBILE"]) == 12
    assert len(result["sha256"]) == 64
