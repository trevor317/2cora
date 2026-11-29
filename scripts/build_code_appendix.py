#!/usr/bin/env python3
"""Build a paste-ready Word appendix of the CORA source files.

Generates:
  docs/submission/CORA-Code-Appendix.docx  (open in Word, print, or keep)
  docs/submission/CORA-Code-Appendix.txt    (copy/paste fallback)

No third-party packages: a .docx is a zip of OOXML parts.
"""
import os
import sys
import zipfile
from xml.sax.saxutils import escape

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
OUT_DIR = os.path.join(ROOT, "docs", "submission")

FILES = [
    ("includes/auth.php", "Authentication, roles, sessions and the paused-company guard"),
    ("includes/phone.php", "Ugandan phone-number rules and E.164 normalisation"),
    ("includes/activity_actions.php", "Audit action registry: labels, categories, severity"),
    ("public/activity_log.php", "Activity log: platform-wide for super admin, company-scoped for staff"),
    ("includes/messaging.php", "SMS normalisation (now delegates to includes/phone.php)"),
    ("public/switch_org.php", "Platform owner opening a company (writes the company_viewed trail)"),
    ("public/customer_add.php", "Customer creation with server-side phone validation"),
    ("includes/customer_modal.php", "Quick-add customer dialog"),
    ("includes/cora_navigation.php", "Side navigation, incl. the super-admin System log entry"),
    ("public/login.php", "Sign-in page: teal design and inline SVG field icons"),
    ("includes/theme.php", "Design system: teal/mint palette shared by every role"),
    ("tests/phone_test.php", "Automated tests for the phone rules"),
]

# Authentication + database connection only (as requested for the report section).
AUTH_DB = [
    ("config/database.php", "Database connection: PDO, DSN, options, schema bootstrap"),
    ("includes/uuid.php", "UUID helper (database.php requires it, so the listing is self-contained)"),
    ("includes/auth.php", "Authentication: roles, login, session guards, password change"),
]

PRESETS = {
    "full": (FILES, "CORA-Code-Appendix",
             "CORA — Source Code Appendix",
             "Final source listing of the key files."),
    "auth-db": (AUTH_DB, "CORA-Auth-Database-Appendix",
                "CORA — Authentication and Database Connection",
                "Source listing of the authentication layer and the database connection."),
}


def read(path):
    with open(os.path.join(ROOT, path), "r", encoding="utf-8", errors="replace") as fh:
        return fh.read()


def doc_paragraph(text, *, font="Consolas", size=16, bold=False, mono=True, after=0, before=0, color=None):
    """One w:p. size is in half-points (16 = 8pt)."""
    props = [f'<w:spacing w:before="{before}" w:after="{after}" w:line="240" w:lineRule="auto"/>']
    rpr = []
    if mono:
        rpr.append(f'<w:rFonts w:ascii="{font}" w:hAnsi="{font}" w:cs="{font}"/>')
    if bold:
        rpr.append("<w:b/>")
    rpr.append(f'<w:sz w:val="{size}"/><w:szCs w:val="{size}"/>')
    if color:
        rpr.append(f'<w:color w:val="{color}"/>')
    clean = text.replace("\t", "    ")
    run = (
        "<w:r><w:rPr>" + "".join(rpr) + "</w:rPr>"
        f'<w:t xml:space="preserve">{escape(clean)}</w:t></w:r>'
    )
    return "<w:p><w:pPr>" + "".join(props) + "</w:pPr>" + run + "</w:p>"


def page_break():
    return '<w:p><w:r><w:br w:type="page"/></w:r></w:p>'


def build_body(files, title, subtitle):
    parts = []

    # ---- cover / index -------------------------------------------------
    parts.append(doc_paragraph(title, size=36, bold=True, mono=False, after=160))
    parts.append(doc_paragraph(subtitle, size=22, mono=False, after=160))
    parts.append(doc_paragraph(
        "Files are listed in reading order. Each file starts on a new page and shows its full "
        "path and line count above the listing.", size=20, mono=False, after=240))
    parts.append(doc_paragraph("Index", size=24, bold=True, mono=False, before=80, after=120))

    total = 0
    for path, purpose in files:
        src = read(path)
        lines = src.count("\n") + (0 if src.endswith("\n") else 1)
        total += lines
        parts.append(doc_paragraph(f"{path}  ({lines} lines)", size=18, bold=True, after=0))
        parts.append(doc_paragraph(f"    {purpose}", size=18, after=120))
    parts.append(doc_paragraph(f"Total lines listed: {total}", size=18, bold=True, mono=False, before=120))

    # ---- the files -----------------------------------------------------
    for path, purpose in files:
        src = read(path)
        lines = src.count("\n") + (0 if src.endswith("\n") else 1)
        parts.append(page_break())
        parts.append(doc_paragraph(path, size=28, bold=True, mono=False, after=40))
        parts.append(doc_paragraph(f"{lines} lines · {purpose}", size=18, mono=False, after=160,
                                   color="555555"))
        for line in src.replace("\r\n", "\n").replace("\r", "\n").split("\n"):
            parts.append(doc_paragraph(line, size=15))

    sect = (
        '<w:sectPr><w:pgSz w:w="11906" w:h="16838"/>'
        '<w:pgMar w:top="850" w:right="850" w:bottom="850" w:left="850" '
        'w:header="708" w:footer="708" w:gutter="0"/></w:sectPr>'
    )
    return "".join(parts) + sect, total


DOC = ('<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
       '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
       "<w:body>{body}</w:body></w:document>")

CONTENT_TYPES = ('<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                 '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                 '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                 '<Default Extension="xml" ContentType="application/xml"/>'
                 '<Override PartName="/word/document.xml" '
                 'ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
                 "</Types>")

RELS = ('<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        '<Relationship Id="rId1" '
        'Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" '
        'Target="word/document.xml"/></Relationships>')


def main():
    preset = sys.argv[1] if len(sys.argv) > 1 else "full"
    if preset not in PRESETS:
        sys.exit(f"unknown preset '{preset}' (choose from: {', '.join(PRESETS)})")

    files, base_name, title, subtitle = PRESETS[preset]
    os.makedirs(OUT_DIR, exist_ok=True)
    body, total = build_body(files, title, subtitle)
    document = DOC.format(body=body)

    docx_path = os.path.join(OUT_DIR, base_name + ".docx")
    with zipfile.ZipFile(docx_path, "w", zipfile.ZIP_DEFLATED) as z:
        z.writestr("[Content_Types].xml", CONTENT_TYPES)
        z.writestr("_rels/.rels", RELS)
        z.writestr("word/document.xml", document)

    txt_path = os.path.join(OUT_DIR, base_name + ".txt")
    with open(txt_path, "w", encoding="utf-8", newline="\r\n") as fh:
        fh.write(title.upper() + "\n")
        fh.write(subtitle + "\n")
        fh.write("=" * 78 + "\n\nINDEX\n")
        for path, purpose in files:
            src = read(path)
            n = src.count("\n") + (0 if src.endswith("\n") else 1)
            fh.write(f"  {path}  ({n} lines)\n      {purpose}\n")
        fh.write(f"\nTotal lines listed: {total}\n")
        for path, purpose in files:
            src = read(path).replace("\r\n", "\n").replace("\r", "\n")
            n = src.count("\n") + (0 if src.endswith("\n") else 1)
            fh.write("\n" + "=" * 78 + "\n")
            fh.write(f"FILE: {path}\n{n} lines - {purpose}\n")
            fh.write("=" * 78 + "\n\n")
            fh.write(src if src.endswith("\n") else src + "\n")

    print(f"preset: {preset}")
    print(f"docx: {docx_path} ({os.path.getsize(docx_path) / 1024:.0f} KB)")
    print(f"txt : {txt_path} ({os.path.getsize(txt_path) / 1024:.0f} KB)")
    print(f"lines listed: {total}")


if __name__ == "__main__":
    main()
