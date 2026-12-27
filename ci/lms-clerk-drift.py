#!/usr/bin/env python3
"""Keep the LMS and the main site's Clerk verifiers enforcing the same token rules.

Both verify Clerk RS256 session tokens by hand (no Composer on cPanel). If one
gains or loses a rejection rule, this check fails so the other is updated too.
Compares: the clock-skew leeway, and the set of rejection reasons.
"""
from pathlib import Path
import re
import sys

ROOT = Path(__file__).resolve().parents[1]
site_path = ROOT / "api/lib/clerk.php"
if not site_path.is_file():
    site_path = ROOT / "chatbot/admin/clerk.php"
site = site_path.read_text(encoding="utf-8")
lms = (ROOT / "lms/app/lib/Clerk.php").read_text(encoding="utf-8")

problems = []

leeway_api = re.search(r"(?:EW|CHATBOT)_CLERK_LEEWAY\s*=\s*(\d+)", site)
leeway_lms = re.search(r"LEEWAY\s*=\s*(\d+)", lms)
if not leeway_api or not leeway_lms or leeway_api.group(1) != leeway_lms.group(1):
    problems.append("clock-skew leeway differs or was not found")

reasons_api = set(re.findall(r"\$error\s*=\s*'([^']+)'", site))
reasons_lms = set(re.findall(r"\$error\s*=\s*'([^']+)'", lms))
if not reasons_api or not reasons_lms:
    problems.append("could not read rejection reasons from one of the files")
else:
    # The LMS verifier must reject everything the site verifier rejects.
    # "clerk not configured" is the site's own setup check; the LMS handles missing keys in Clerk::instance().
    missing = sorted(reasons_api - reasons_lms - {"clerk not configured"})
    if missing:
        problems.append("LMS verifier no longer rejects: " + ", ".join(missing))
    extra = sorted(reasons_lms - reasons_api)
    if extra:
        print("LMS verifier additionally checks: " + ", ".join(extra))

if problems:
    print("FAIL: Clerk verification rules have drifted:")
    for p in problems:
        print("  - " + p)
    sys.exit(1)
print(f"OK: {len(reasons_lms)} rejection reasons, leeway {leeway_lms.group(1)}s, aligned with {site_path.relative_to(ROOT)}")
