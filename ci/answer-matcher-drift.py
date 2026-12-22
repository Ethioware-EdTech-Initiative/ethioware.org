#!/usr/bin/env python3
"""The website and the LMS each carry a copy of AnswerMatcher.php. Fail when the copies differ."""
from pathlib import Path
import sys

ROOT = Path(__file__).resolve().parents[1]
site = (ROOT / 'chatbot/api/AnswerMatcher.php').read_text(encoding='utf-8')
lms = (ROOT / 'lms/app/lib/AnswerMatcher.php').read_text(encoding='utf-8')
if lms.replace('\nnamespace Lms;\n', '', 1) != site:
    sys.exit('FAIL: chatbot/api/AnswerMatcher.php and lms/app/lib/AnswerMatcher.php differ. '
             'Change both; only the namespace line may be different.')
print('OK: both AnswerMatcher copies match')
