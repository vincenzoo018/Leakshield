"""Turns an approved file into plain-text records for scanning (System Flow step 2: Extract File Text).

A record is one unit a reviewer can point to: a CSV / spreadsheet row, a Word paragraph or table row, a PDF line or
a text line. Tabular rows are written as "Header: value | Header: value", so column headers act as context words for
Presidio ("TIN: 123-456-789") and a row with personal data counts as one personal record.

Parsers: csv (CSV), python-docx (DOCX), pdfplumber (PDF), openpyxl (XLSX); everything else is read as text.
"""

from __future__ import annotations

import csv
import datetime as dt
import io
from dataclasses import dataclass, field

TEXT_EXTENSIONS = {
    "txt", "log", "md", "json", "xml", "yml", "yaml", "env", "ini", "conf", "cfg", "pem", "key", "sql", "htm", "html",
}
SUPPORTED_EXTENSIONS = TEXT_EXTENSIONS | {"csv", "docx", "pdf", "xlsx"}


@dataclass
class Extracted:
    records: list[tuple[str, str]] = field(default_factory=list)  # (location label, text)
    chars: int = 0
    truncated: bool = False
    note: str | None = None
    # Column headers: field names, never personal data (passed to Presidio as its allow list)
    labels: set[str] = field(default_factory=set)

    def add(self, location: str, text: str, max_chars: int) -> bool:
        """Adds a record; returns False once the character budget is used up."""
        text = (text or "").strip()
        if not text:
            return True
        if self.chars + len(text) > max_chars:
            self.truncated = True
            return False
        self.records.append((location, text))
        self.chars += len(text) + 1
        return True


def extract(path: str, ext: str, max_chars: int = 2_000_000) -> Extracted:
    ext = ext.lower().lstrip(".")
    if ext == "csv":
        return _csv(path, max_chars)
    if ext == "xlsx":
        return _xlsx(path, max_chars)
    if ext == "docx":
        return _docx(path, max_chars)
    if ext == "pdf":
        return _pdf(path, max_chars)
    if ext in TEXT_EXTENSIONS:
        return _text(path, max_chars)
    raise ValueError(f"Unsupported file type: .{ext}")


# ── helpers ───────────────────────────────────────────────────────────────────────────────────────────────────────


def _decode(raw: bytes) -> str:
    for encoding in ("utf-8-sig", "cp1252"):
        try:
            return raw.decode(encoding)
        except UnicodeDecodeError:
            continue
    return raw.decode("utf-8", errors="replace")


def _cell(value) -> str:
    if value is None:
        return ""
    if isinstance(value, float) and value.is_integer():
        return str(int(value))
    if isinstance(value, dt.datetime):
        return value.date().isoformat() if value.time() == dt.time() else value.isoformat(sep=" ")
    if isinstance(value, dt.date):
        return value.isoformat()
    return str(value).strip()


def _looks_like_header(cells: list[str]) -> bool:
    """A header row: every filled cell has letters, no '@' and few digits (so a data row is never taken as one)."""
    filled = [c for c in cells if c]
    if len(filled) < 2:
        return False
    for cell in filled:
        digits = sum(ch.isdigit() for ch in cell)
        if "@" in cell or not any(ch.isalpha() for ch in cell) or digits > len(cell) / 3:
            return False
    return True


def _row_text(cells: list[str], header: list[str] | None) -> str:
    if header:
        parts = []
        for i, value in enumerate(cells):
            if not value:
                continue
            name = header[i] if i < len(header) and header[i] else f"Column {i + 1}"
            parts.append(f"{name}: {value}")
        return " | ".join(parts)
    return " | ".join(c for c in cells if c)


def _rows(out: Extracted, rows, location, max_chars: int) -> None:
    header: list[str] | None = None
    for number, raw in enumerate(rows, start=1):
        cells = [_cell(v) for v in raw]
        if not any(cells):
            continue
        if header is None and _looks_like_header(cells):
            header = cells
            out.labels.update(c for c in cells if c)
            # Still scanned: a first data row that only looks like a header must not escape detection
            if not out.add(location(number), " | ".join(c for c in cells if c), max_chars):
                return
            continue
        if not out.add(location(number), _row_text(cells, header), max_chars):
            return


# ── parsers ───────────────────────────────────────────────────────────────────────────────────────────────────────


def _text(path: str, max_chars: int) -> Extracted:
    out = Extracted()
    with open(path, "rb") as handle:
        text = _decode(handle.read(max_chars * 4 + 4))
    for number, line in enumerate(text.splitlines(), start=1):
        if not out.add(f"Line {number}", line, max_chars):
            break
    return out


def _csv(path: str, max_chars: int) -> Extracted:
    out = Extracted()
    with open(path, "rb") as handle:
        text = _decode(handle.read(max_chars * 4 + 4))
    sample = text[:8192]
    try:
        dialect = csv.Sniffer().sniff(sample, delimiters=",;\t|")
    except csv.Error:
        dialect = csv.excel
    _rows(out, csv.reader(io.StringIO(text), dialect), lambda n: f"Row {n}", max_chars)
    return out


def _xlsx(path: str, max_chars: int) -> Extracted:
    from openpyxl import load_workbook

    out = Extracted()
    workbook = load_workbook(path, read_only=True, data_only=True)
    try:
        for sheet in workbook.worksheets:
            _rows(out, sheet.iter_rows(values_only=True), lambda n, s=sheet.title: f"{s} · Row {n}", max_chars)
            if out.truncated:
                break
    finally:
        workbook.close()
    return out


def _docx(path: str, max_chars: int) -> Extracted:
    from docx import Document

    out = Extracted()
    document = Document(path)
    for number, paragraph in enumerate(document.paragraphs, start=1):
        if not out.add(f"Paragraph {number}", paragraph.text, max_chars):
            return out
    for t_number, table in enumerate(document.tables, start=1):
        rows = ([cell.text for cell in row.cells] for row in table.rows)
        _rows(out, rows, lambda n, t=t_number: f"Table {t} · Row {n}", max_chars)
        if out.truncated:
            return out
    for s_number, section in enumerate(document.sections, start=1):
        for part, label in ((section.header, "Header"), (section.footer, "Footer")):
            for paragraph in part.paragraphs:
                if not out.add(f"{label} (section {s_number})", paragraph.text, max_chars):
                    return out
    return out


def _pdf(path: str, max_chars: int) -> Extracted:
    import pdfplumber

    out = Extracted()
    with pdfplumber.open(path) as pdf:
        for p_number, page in enumerate(pdf.pages, start=1):
            text = page.extract_text() or ""
            for l_number, line in enumerate(text.splitlines(), start=1):
                if not out.add(f"Page {p_number} · Line {l_number}", line, max_chars):
                    return out
    if not out.records:
        out.note = "No text layer: the PDF may be a scanned image, which LeakShield does not OCR."
    return out
