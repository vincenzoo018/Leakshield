"""Synthetic test files for LeakShield's approved folders (Faker, en_PH). No real personal records are used.

    python generate_samples.py --out <dir> [--seed 2026] [--force]

Creates the four demo folders registered by the LeakShield seeder, shaped after TrackNGo Mati's offices:

    intake/    Receiving Office intake (internal)   applicant masterlist, assistance letter, a clean memo
    hr/        City HRMO records (internal)          employee 201 masterlist (gov IDs), payroll PDF with card numbers
    shared/    Shared drive (shared)                 scholarship list, a renamed copy of the masterlist, IT notes with secrets
    outgoing/  For release (outgoing)                release batch export, a clean public advisory

Prints a JSON summary (file names and sizes only) on stdout.
"""

from __future__ import annotations

import argparse
import csv
import json
import os
import random
import shutil
import sys

from faker import Faker

MONTHS = ["Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"]


class Synthetic:
    def __init__(self, seed: int) -> None:
        self.fake = Faker("en_PH")
        Faker.seed(seed)
        self.rng = random.Random(seed)

    def digits(self, n: int) -> str:
        return "".join(str(self.rng.randint(0, 9)) for _ in range(n))

    def mobile(self) -> str:
        return f"09{self.rng.choice(['17', '18', '19', '20', '27', '28', '38', '55', '66', '77', '95', '98'])}-{self.digits(3)}-{self.digits(4)}"

    def tin(self) -> str:
        return f"{self.digits(3)}-{self.digits(3)}-{self.digits(3)}-000"

    def sss(self) -> str:
        return f"{self.rng.randint(1, 9)}{self.digits(1)}-{self.digits(7)}-{self.digits(1)}"

    def philhealth(self) -> str:
        return f"{self.rng.randint(1, 9)}{self.digits(1)}-{self.digits(9)}-{self.digits(1)}"

    def pagibig(self) -> str:
        return f"{self.rng.randint(1, 9)}{self.digits(3)}-{self.digits(4)}-{self.digits(4)}"

    def philsys(self) -> str:
        # Never a valid card number, so the Luhn check keeps it out of CREDIT_CARD
        while True:
            number = str(self.rng.randint(1, 9)) + self.digits(15)
            if not luhn_valid(number):
                return "-".join(number[i:i + 4] for i in range(0, 16, 4))

    def student_id(self) -> str:
        return f"{self.rng.choice([2022, 2023, 2024, 2025])}-{self.digits(5)}"

    def email(self, first: str, last: str) -> str:
        user = f"{first}.{last}".lower().replace(" ", "").replace("ñ", "n")
        return f"{user}{self.rng.randint(1, 99)}@{self.rng.choice(['example.com', 'example.net', 'example.org'])}"

    def birth_date(self, minimum_age: int = 18, maximum_age: int = 65) -> str:
        return self.fake.date_of_birth(minimum_age=minimum_age, maximum_age=maximum_age).isoformat()

    def address(self) -> str:
        barangay = self.rng.choice(["Central", "Dahican", "Madang", "Sainz", "Matiao", "Badas", "Dawan", "Tamisan"])
        return f"{self.rng.randint(1, 250)} {self.fake.street_name()}, Brgy. {barangay}, Mati City, Davao Oriental"

    def person(self) -> tuple[str, str]:
        return self.fake.first_name(), self.fake.last_name()


def luhn_valid(number: str) -> bool:
    total = 0
    for i, ch in enumerate(reversed(number)):
        d = int(ch)
        if i % 2 == 1:
            d = d * 2 - 9 if d * 2 > 9 else d * 2
        total += d
    return total % 10 == 0


# ── intake (Receiving Office) ─────────────────────────────────────────────────────────────────────────────────────


def applicant_masterlist(s: Synthetic, path: str, rows: int = 60) -> None:
    requests = ["Mayor's Clearance", "Certificate of Indigency", "Financial Assistance", "Burial Assistance",
                "Medical Assistance", "Business Permit Endorsement"]
    with open(path, "w", newline="", encoding="utf-8") as handle:
        writer = csv.writer(handle)
        writer.writerow(["Tracking No", "Applicant Name", "Address", "Mobile Number", "Email", "Date of Birth", "Request"])
        for i in range(1, rows + 1):
            first, last = s.person()
            writer.writerow([f"TNG-2026-{4000 + i:04d}", f"{first} {last}", s.address(), s.mobile(),
                             s.email(first, last), s.birth_date(), s.rng.choice(requests)])


def assistance_letter(s: Synthetic, path: str) -> None:
    from docx import Document

    first, last = s.person()
    doc = Document()
    doc.add_paragraph("December 1, 2026")
    doc.add_paragraph("HON. CITY MAYOR\nCity Government of Mati\nMati City, Davao Oriental")
    doc.add_paragraph("Dear Honorable Mayor,")
    doc.add_paragraph(
        f"I, {first} {last}, of legal age and a resident of {s.address()}, respectfully request financial "
        "assistance for the hospitalization of my mother."
    )
    doc.add_paragraph(f"For verification, my PhilSys number is {s.philsys()} and my TIN is {s.tin()}.")
    doc.add_paragraph(
        f"I may be reached at my mobile number {s.mobile()}, at our home telephone (087) 388-{s.digits(4)}, "
        f"or by email at {s.email(first, last)}."
    )
    doc.add_paragraph("Thank you very much for your kind consideration.")
    doc.add_paragraph(f"Respectfully yours,\n{first} {last}")
    doc.save(path)


def office_memo(path: str) -> None:
    lines = [
        "OFFICE MEMORANDUM - RECEIVING OFFICE",
        "Subject: Counter schedule for the holiday season",
        "",
        "The receiving counter will open from 8:00 AM to 5:00 PM on regular working days.",
        "Walk-in requests received after 4:30 PM are logged and processed on the next working day.",
        "Please keep the queue numbers in order and update the tracking board every hour.",
        "Supplies for the counter are requested through the General Services Office.",
        "This memorandum takes effect immediately.",
    ]
    with open(path, "w", encoding="utf-8") as handle:
        handle.write("\n".join(lines) + "\n")


# ── hr (City HRMO) ────────────────────────────────────────────────────────────────────────────────────────────────


def employee_masterlist(s: Synthetic, path: str, rows: int = 40) -> None:
    from openpyxl import Workbook

    positions = ["Administrative Aide IV", "Administrative Officer II", "Clerk III", "Engineer II", "Nurse I",
                 "Social Welfare Officer I", "Driver II", "Records Officer I"]
    book = Workbook()
    sheet = book.active
    sheet.title = "201 Masterlist"
    sheet.append(["Employee No", "Full Name", "Position", "TIN", "SSS No", "PhilHealth No", "Pag-IBIG MID",
                  "Mobile", "Email", "Birth Date"])
    for i in range(1, rows + 1):
        first, last = s.person()
        sheet.append([f"EMP-{1000 + i}", f"{first} {last}", s.rng.choice(positions), s.tin(), s.sss(),
                      s.philhealth(), s.pagibig(), s.mobile(), s.email(first, last), s.birth_date(22, 60)])
    book.save(path)


def payroll_pdf(s: Synthetic, path: str, rows: int = 12) -> None:
    from fpdf import FPDF

    pdf = FPDF()
    pdf.add_page()
    pdf.set_font("Helvetica", "B", 13)
    pdf.cell(0, 8, "CITY GOVERNMENT OF MATI - PAYROLL SUMMARY (NOVEMBER 2026)", new_x="LMARGIN", new_y="NEXT")
    pdf.set_font("Helvetica", size=9)
    pdf.cell(0, 6, "Prepared by the City Human Resource Management Office. For internal use only.",
             new_x="LMARGIN", new_y="NEXT")
    pdf.ln(3)
    for i in range(1, rows + 1):
        first, last = s.person()
        net = s.rng.randint(14000, 48000)
        # Half are paid to a payroll card, half to a savings account (the bank rule needs "Account No." before it)
        pay_to = (
            f"Payroll card {s.fake.credit_card_number('visa16')}"
            if i % 2
            else f"Savings Account No. {s.digits(4)}-{s.digits(4)}-{s.digits(4)}"
        )
        line = f"{i:02d}. {first} {last} - Net pay PHP {net:,}.00 - {pay_to}"
        pdf.cell(0, 6, line.encode("latin-1", "replace").decode("latin-1"), new_x="LMARGIN", new_y="NEXT")
    pdf.output(path)


# ── shared (Shared drive) ─────────────────────────────────────────────────────────────────────────────────────────


def scholarship_list(s: Synthetic, path: str, rows: int = 25) -> None:
    from openpyxl import Workbook

    schools = ["Davao Oriental State University", "Mati Doctors College", "Mati National Comprehensive High School"]
    book = Workbook()
    sheet = book.active
    sheet.title = "Beneficiaries"
    sheet.append(["Student ID", "Scholar Name", "School", "Mobile", "Email", "Date of Birth"])
    for _ in range(rows):
        first, last = s.person()
        sheet.append([s.student_id(), f"{first} {last}", s.rng.choice(schools), s.mobile(), s.email(first, last),
                      s.birth_date(16, 24)])
    book.save(path)


def it_handover_notes(s: Synthetic, path: str) -> None:
    body = "".join(s.rng.choice("ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/") for _ in range(256))
    lines = [
        "ICT Office - server handover notes (DRAFT, delete after turnover)",
        "",
        "Tracking server: trackngo-app-01 (internal)",
        f"db_password = Mati#{s.digits(4)}Secure!",
        f"AWS access key for the backup bucket: AKIA{''.join(s.rng.choice('ABCDEFGHIJKLMNOPQRSTUVWXYZ234567') for _ in range(16))}",
        "",
        "Deploy key:",
        "-----BEGIN RSA PRIVATE KEY-----",
        *[body[i:i + 64] for i in range(0, len(body), 64)],
        "-----END RSA PRIVATE KEY-----",
    ]
    with open(path, "w", encoding="utf-8") as handle:
        handle.write("\n".join(lines) + "\n")


# ── outgoing (For release) ────────────────────────────────────────────────────────────────────────────────────────


def release_batch(s: Synthetic, path: str, rows: int = 15) -> None:
    with open(path, "w", newline="", encoding="utf-8") as handle:
        writer = csv.writer(handle)
        writer.writerow(["Tracking No", "Released To", "Contact Number", "Email", "Released On"])
        for i in range(1, rows + 1):
            first, last = s.person()
            writer.writerow([f"TNG-2026-{5000 + i:04d}", f"{first} {last}", s.mobile(), s.email(first, last),
                             f"2026-11-{s.rng.randint(10, 28)}"])


def public_advisory(path: str) -> None:
    from docx import Document

    doc = Document()
    doc.add_heading("PUBLIC ADVISORY", level=1)
    doc.add_paragraph(
        "The Office of the City Mayor informs the public that the online document tracking service remains "
        "available during the holiday season. Requests may be filed at the Receiving Office on regular working days."
    )
    doc.add_paragraph("Clients may follow up using their tracking number on the public tracking page.")
    doc.add_paragraph("For inquiries, please call the city hall trunk line during office hours.")
    doc.save(path)


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--out", required=True)
    parser.add_argument("--seed", type=int, default=2026)
    parser.add_argument("--force", action="store_true", help="overwrite existing sample files")
    args = parser.parse_args()

    s = Synthetic(args.seed)
    root = os.path.abspath(args.out)
    folders = {name: os.path.join(root, name) for name in ("intake", "hr", "shared", "outgoing")}
    for folder in folders.values():
        os.makedirs(folder, exist_ok=True)

    plan = [
        (folders["intake"], "applicant_masterlist_2026.csv", lambda p: applicant_masterlist(s, p)),
        (folders["intake"], "assistance_request_letter.docx", lambda p: assistance_letter(s, p)),
        (folders["intake"], "office_memo_schedule.txt", office_memo),
        (folders["hr"], "employee_201_masterlist.xlsx", lambda p: employee_masterlist(s, p)),
        (folders["hr"], "payroll_summary_nov2026.pdf", lambda p: payroll_pdf(s, p)),
        (folders["shared"], "scholarship_beneficiaries_2026.xlsx", lambda p: scholarship_list(s, p)),
        (folders["shared"], "it_handover_notes.txt", lambda p: it_handover_notes(s, p)),
        (folders["outgoing"], "release_batch_export.csv", lambda p: release_batch(s, p)),
        (folders["outgoing"], "city_public_advisory.docx", public_advisory),
    ]

    written, skipped = [], []
    for folder, name, build in plan:
        path = os.path.join(folder, name)
        if os.path.exists(path) and not args.force:
            skipped.append(os.path.relpath(path, root))
            continue
        build(path)
        written.append(os.path.relpath(path, root))

    # A renamed copy of the masterlist on the shared drive: same SHA-256, different name and place
    copy = os.path.join(folders["shared"], "for_review_final.csv")
    if args.force or not os.path.exists(copy):
        shutil.copyfile(os.path.join(folders["intake"], "applicant_masterlist_2026.csv"), copy)
        written.append(os.path.relpath(copy, root))
    else:
        skipped.append(os.path.relpath(copy, root))

    files = []
    for folder in folders.values():
        for name in sorted(os.listdir(folder)):
            full = os.path.join(folder, name)
            if os.path.isfile(full):
                files.append({"path": os.path.relpath(full, root).replace(os.sep, "/"), "bytes": os.path.getsize(full)})

    sys.stdout.write(json.dumps({"ok": True, "root": root, "written": written, "skipped": skipped, "files": files}))
    return 0


if __name__ == "__main__":
    sys.exit(main())
