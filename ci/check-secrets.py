#!/usr/bin/env python3
"""Fail without echoing credential values. Includes staged/untracked implementation files."""
from pathlib import Path
import re,sys
patterns=[re.compile(r'SetEnv\s+(?:JWT_SECRET|\w*SECRET_KEY|\w*API_KEY)\s+\S+',re.I),re.compile(r'\bsk_(?:live|test)_[A-Za-z0-9]{12,}'),re.compile(r'-----BEGIN (?:OPENSSH |RSA |EC )?PRIVATE KEY-----')]
bad=[]
for p in Path('.').rglob('*'):
 if not p.is_file() or any(x in p.parts for x in ('.git','node_modules')) or p.name in ('config.php','check-secrets.py') or p.suffix in ('.md','.webp','.png','.jpg','.pdf','.mp4','.gif','.jpeg','.woff','.woff2'): continue
 try: source=p.read_text()
 except (UnicodeError,OSError): continue
 if any(pat.search(source) for pat in patterns): bad.append(str(p))
if bad: print('Credential pattern found; remove and rotate. Files:',', '.join(bad))
else: print('No credential patterns found')
sys.exit(bool(bad))
