#!/usr/bin/env python3
"""Sanity checks for src/docs.html (a fragment injected into the admin panel)."""
import re, sys
d = open('src/docs.html', encoding='utf-8').read()
errors = []
if 'data-docs' not in d:
    errors.append('missing the data-docs marker (the panel uses it to detect a valid file)')
for tag in ['table', 'pre', 'div', 'ul', 'ol', 'p', 'li', 'h2', 'h3']:
    o = len(re.findall(r'<%s[\s>]' % tag, d)); c = len(re.findall(r'</%s>' % tag, d))
    if o != c:
        errors.append('unbalanced <%s>: %d open / %d close' % (tag, o, c))
ids = re.findall(r'<h2 id="([\w-]+)"', d)
if len(ids) != len(set(ids)):
    errors.append('duplicate h2 ids')
if errors:
    print('\n'.join('docs.html: ' + e for e in errors)); sys.exit(1)
print('docs.html: OK (%d sections)' % len(ids))
