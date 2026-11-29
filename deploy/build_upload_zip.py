"""Build the InfinityFree / shared-host upload zip.

    python deploy/build_upload_zip.py

Produces deploy/cora-infinityfree.zip containing only what the server needs:
public/, includes/, config/, models/, scripts/, the schema, and the flat-root
.htaccess that serves public/ from an htdocs web root.

Left out on purpose: .git, node_modules, vendor, docs, the dev prompt sources
(components/, src/), and any real credentials file.

The layout it produces was tested against Apache: / serves the sign-in page,
/config/database.php and the .sql dump return 403, and a real login reaches the
dashboard.
"""

import os
import shutil
import zipfile

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
STAGE = os.path.join(ROOT, "deploy", "_stage")
OUT = os.path.join(ROOT, "deploy", "cora-infinityfree.zip")

RUNTIME_DIRS = ["public", "includes", "config", "models", "scripts"]
RUNTIME_FILES = ["cora_schema_mysql.sql"]
SKIP_NAMES = {"node_modules", ".git", "vendor", "__pycache__", "_shots"}
SKIP_FILES = {"database.local.php"}

UPLOAD_NOTES = """CORA - InfinityFree upload package
==================================

1. In the control panel (or over FTP), open the folder that is your web root:
   htdocs/
2. Upload EVERYTHING in this zip INTO htdocs/ (not into a sub-folder).
   The result must be: htdocs/.htaccess, htdocs/public/, htdocs/includes/, ...
3. Create a MySQL database in the panel and note the host, database name,
   user and password.
4. Copy config/database.local.example.php to config/database.local.php and fill
   in those four values. This file is never committed to git.
5. phpMyAdmin > your database > Import > choose cora_schema_mysql.sql
6. Create the first administrator. From any machine with PHP and the DB_*
   variables set:
       php scripts/create_super_admin.php you@company.com 'a-strong-password'
7. Open https://<your-subdomain>/login.php

Checks
- .htaccess is what keeps config/, includes/, models/ and the .sql private.
  Do not delete it. Verify: https://<subdomain>/config/database.php must be 403.
- InfinityFree has no cron, so the nightly rescore and backups do not run there.
"""


def build_stage() -> None:
    if os.path.isdir(STAGE):
        shutil.rmtree(STAGE)
    os.makedirs(STAGE)

    for name in RUNTIME_DIRS:
        src = os.path.join(ROOT, name)
        if not os.path.isdir(src):
            raise SystemExit(f"missing folder: {name}")
        shutil.copytree(
            src,
            os.path.join(STAGE, name),
            ignore=shutil.ignore_patterns(*SKIP_NAMES, *SKIP_FILES),
        )

    for name in RUNTIME_FILES:
        shutil.copy2(os.path.join(ROOT, name), os.path.join(STAGE, name))

    shutil.copy2(os.path.join(ROOT, "deploy", "flat-root.htaccess"), os.path.join(STAGE, ".htaccess"))

    with open(os.path.join(STAGE, "UPLOAD-README.txt"), "w", encoding="utf-8") as fh:
        fh.write(UPLOAD_NOTES)


def zip_stage() -> list[str]:
    if os.path.exists(OUT):
        os.remove(OUT)

    with zipfile.ZipFile(OUT, "w", zipfile.ZIP_DEFLATED, compresslevel=9) as z:
        for dirpath, dirnames, filenames in os.walk(STAGE):
            dirnames[:] = [d for d in dirnames if d not in SKIP_NAMES]
            for name in filenames:
                full = os.path.join(dirpath, name)
                rel = os.path.relpath(full, STAGE).replace(os.sep, "/")
                z.write(full, rel)
        return z.namelist()


if __name__ == "__main__":
    build_stage()
    names = zip_stage()
    shutil.rmtree(STAGE)

    assert ".htaccess" in names, "the .htaccess must be at the zip root"
    assert "public/login.php" in names, "public/login.php missing"
    assert "cora_schema_mysql.sql" in names, "schema missing"
    assert not any("database.local.php" == os.path.basename(n) for n in names), "credentials leaked into the zip"

    print(f"wrote {OUT}")
    print(f"  {len(names)} files, {os.path.getsize(OUT) / 1048576:.1f} MB")
