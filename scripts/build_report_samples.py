#!/usr/bin/env python3
"""Build the hand-written report sample sections (code excerpts) as .docx + .txt.

Code is read from the live files by line range so the excerpts can never drift
from the real source.
"""
import os
import sys
import zipfile

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from build_code_appendix import doc_paragraph, page_break, DOC, CONTENT_TYPES, RELS, ROOT, OUT_DIR, read  # noqa: E402


def lines(path, start, end):
    src = read(path).replace("\r\n", "\n").split("\n")
    return src[start - 1:end]


def heading(text):
    return doc_paragraph(text, size=26, bold=True, mono=False, before=200, after=120)


def prose(text):
    return doc_paragraph(text, size=21, mono=False, after=140)


def caption(text):
    return doc_paragraph(text, size=16, mono=False, after=60, color="666666")


def code(path, start, end):
    parts = [caption(f"{path}  (lines {start}\u2013{end})")]
    parts += [doc_paragraph(l, size=15) for l in lines(path, start, end)]
    return "".join(parts)


SECTIONS = []

SECTIONS.append((
    "A. Database connection (config/database.php)",
    [
        "The connection file below is included by every page. It opens one PDO connection to the "
        "cora_db schema using the utf8mb4 character set, switches PDO to exception mode so that SQL "
        "errors are reported during development, and sets associative arrays as the default fetch "
        "mode. Host, port, database name and credentials are read from environment variables with "
        "local defaults, so a deployed copy never carries a password in source control.",
    ],
    [("config/database.php", 1, 30)],
    "Centralising the connection supports the data tier of the architecture and avoids repeating "
    "credentials on every page.",
))

SECTIONS.append((
    "B. Role-based redirection on the login page",
    [
        "When a user who is already logged in opens the login page, the system sends them straight to "
        "the landing page for their role instead of showing the form again. After a successful sign-in "
        "the role is read from the USER row and passed to landingPageForRole(), which returns the "
        "platform owner the company portfolio, an officer their task list, and every other staff "
        "member the dashboard.",
    ],
    [("public/login.php", 26, 30),
     ("public/login.php", 40, 53),
     ("includes/auth.php", 328, 335)],
    "Because the redirect is derived from the stored role rather than a field posted by the browser, "
    "a user cannot choose their own landing page, and an existing session never sees the login form "
    "again.",
))

SECTIONS.append((
    "C. Risk score calculation in the collections engine",
    [
        "When an account is scored, the engine normalises every risk factor onto a common 0\u2013100 scale, "
        "multiplies each normalised value by its configured weight, and sums the contributions to give "
        "the account a score between 0 and 100. The caps below mean 90 days overdue, 6 missed "
        "instalments, 5 failed contact attempts and 3 broken promises each count as a full 100 for "
        "their factor. Weights are validated to total exactly 100, and three broken promises escalate "
        "the account to High regardless of the arithmetic score.",
    ],
    [("includes/risk_engine.php", 11, 20),
     ("includes/risk_engine.php", 42, 123),
     ("includes/risk_engine.php", 128, 140)],
    "Normalising before weighting keeps factors measured in different units \u2014 days, shillings and "
    "counts \u2014 comparable, while returning the per-factor breakdown lets an officer explain any score "
    "to a supervisor.",
))

OTHER_AREAS = (
    "Other areas of the full codebase include company and staff administration for the platform owner, "
    "customer and loan-account registration with Ugandan mobile-number validation, the activity log "
    "that records every step so the platform owner can see what happened, payment recording and "
    "voiding, promise-to-pay handling, the SMS notification helpers, the ranked collection queue, "
    "officer availability tracking, and the reporting queries behind the dashboard."
)


def build():
    parts = []
    parts.append(doc_paragraph("CORA \u2014 Sample Code Sections", size=36, bold=True, mono=False, after=160))
    parts.append(doc_paragraph(
        "Extracts from the final source, in the same format as the other project sections.",
        size=21, mono=False, after=240))

    for title, paras, ranges, closing in SECTIONS:
        parts.append(heading(title))
        for p in paras:
            parts.append(prose(p))
        for path, s, e in ranges:
            parts.append(code(path, s, e))
        parts.append(prose(closing))

    parts.append(heading("D. Other implemented areas"))
    parts.append(prose(OTHER_AREAS))

    sect = ('<w:sectPr><w:pgSz w:w="11906" w:h="16838"/>'
            '<w:pgMar w:top="1134" w:right="1134" w:bottom="1134" w:left="1134" '
            'w:header="708" w:footer="708" w:gutter="0"/></w:sectPr>')
    return "".join(parts) + sect


def build_txt():
    out = ["CORA - SAMPLE CODE SECTIONS", "=" * 78, ""]
    for title, paras, ranges, closing in SECTIONS:
        out.append(title)
        out.append("-" * len(title))
        for p in paras:
            out.append(p)
            out.append("")
        for path, s, e in ranges:
            out.append(f"[{path} - lines {s}-{e}]")
            out.extend(lines(path, s, e))
            out.append("")
        out.append(closing)
        out.append("")
    out.append("D. Other implemented areas")
    out.append("-" * 26)
    out.append(OTHER_AREAS)
    return "\n".join(out) + "\n"


def main():
    os.makedirs(OUT_DIR, exist_ok=True)
    docx_path = os.path.join(OUT_DIR, "CORA-Report-Samples.docx")
    with zipfile.ZipFile(docx_path, "w", zipfile.ZIP_DEFLATED) as z:
        z.writestr("[Content_Types].xml", CONTENT_TYPES)
        z.writestr("_rels/.rels", RELS)
        z.writestr("word/document.xml", DOC.format(body=build()))
    txt_path = os.path.join(OUT_DIR, "CORA-Report-Samples.txt")
    with open(txt_path, "w", encoding="utf-8", newline="\r\n") as fh:
        fh.write(build_txt())
    print(f"docx: {docx_path} ({os.path.getsize(docx_path)/1024:.0f} KB)")
    print(f"txt : {txt_path} ({os.path.getsize(txt_path)/1024:.0f} KB)")


if __name__ == "__main__":
    main()
