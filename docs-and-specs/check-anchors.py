import re, sys

def slug(t):
    t = t.replace('`', '')
    t = re.sub(r'\[([^\]]*)\]\([^)]*\)', r'\1', t)      # [text](url) -> text
    t = t.strip().lower()
    t = re.sub(r'[^\w\s\-]', '', t, flags=re.UNICODE)   # drop punctuation, keep accents
    return re.sub(r'\s', '-', t)                        # EACH space -> one hyphen (GitHub does not collapse)

def scan(path):
    src = open(path, encoding='utf-8').read().split('\n')
    heads, links, in_code = [], [], False
    for i, l in enumerate(src, 1):
        if l.lstrip().startswith('```'): in_code = not in_code; continue
        if in_code: continue
        m = re.match(r'^(#{1,6})\s+(.*)$', l)
        if m: heads.append((i, m.group(2).rstrip(), slug(m.group(2))))
        for a in re.findall(r'\]\(#([^)]*)\)', l): links.append((i, a))
    return heads, links

ok = True
for path in sys.argv[1:]:
    heads, links = scan(path)
    have = {}
    for ln, txt, s in heads: have.setdefault(s, []).append(ln)
    bad = [(ln, a) for ln, a in links if a not in have]
    dup = {s: v for s, v in have.items() if len(v) > 1}
    print(f"{path}: {len(heads)} headings, {len(links)} anchor links")
    print(f"  broken   : {len(bad)}")
    for ln, a in bad: print(f"    {path}:{ln} -> #{a}")
    print(f"  duplicate: {len(dup)}")
    for s, v in dup.items(): print(f"    #{s} at {v}")
    if bad or dup: ok = False
sys.exit(0 if ok else 1)
