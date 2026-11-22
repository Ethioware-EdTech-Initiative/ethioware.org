#!/usr/bin/env python3
"""Parse all first-party executable JS, including scripts embedded in HTML."""
from pathlib import Path
from html.parser import HTMLParser
import subprocess, tempfile, sys
class Scripts(HTMLParser):
    def __init__(self): super().__init__(); self.active=False; self.parts=[]; self.scripts=[]
    def handle_starttag(self, tag, attrs):
        if tag=='script':
            a=dict(attrs); self.active=not a.get('src') and a.get('type','') in ('','text/javascript','module'); self.parts=[]
    def handle_data(self, data):
        if self.active: self.parts.append(data)
    def handle_endtag(self, tag):
        if tag=='script' and self.active: self.scripts.append(''.join(self.parts)); self.active=False
failures=[]; count=0
paths=[p for p in Path('.').rglob('*') if p.suffix in ('.js','.html') and not any(x in p.parts for x in ('node_modules','.git','.agents','.claude'))]
for p in paths:
    if p.suffix=='.js': units=[p.read_text()]
    else:
        parser=Scripts(); parser.feed(p.read_text()); units=parser.scripts
    for source in units:
        if not source.strip(): continue
        with tempfile.NamedTemporaryFile(mode='w',suffix='.js') as f:
            f.write(source); f.flush(); r=subprocess.run(['node','--check',f.name],capture_output=True,text=True)
            count+=1
            if r.returncode: failures.append((str(p),r.stderr))
for p,error in failures: print(p,error)
print(f'{count} JavaScript units checked; {len(failures)} failures')
sys.exit(bool(failures))
