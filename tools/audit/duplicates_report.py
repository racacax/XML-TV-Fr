#!/usr/bin/env python3
"""Channel audit: group the pairs found by duplicates.php and write var/audit/duplicates.md (run from the repo root)."""
import collections
import datetime
import glob
import json
import os
import re
from zoneinfo import ZoneInfo

pairs = json.load(open('var/audit/duplicates.json'))
grids = json.load(open('var/audit/grids.json'))
lists = {os.path.basename(f)[9:-5]: json.load(open(f)) for f in glob.glob('resources/channel_config/*.json')}
selected = json.load(open('resources/config/default_channels.json'))


def key(channel):
    """Id without the country suffix and the quality marks: ids with the same key are technical variants"""
    name = re.sub(r'\.(fr|be|ch|frdrom)$', '', channel)
    return re.sub(r'(?<=.)(UHD|FHD|HD|SD|4[Kk]|Alt)$', '', name).lower()


def clusters(threshold):
    """Groups of keys, a key only joins a group when it matches all its members (no chaining)"""
    scores = {}
    for p in pairs:
        a, b = key(p['a']), key(p['b'])
        if a != b and p['score'] >= threshold:
            scores[frozenset((a, b))] = max(p['score'], scores.get(frozenset((a, b)), 0))
    groups = []
    for link, score in sorted(scores.items(), key=lambda t: (-t[1], sorted(t[0]))):
        found = [g for g in groups if g & link]
        merged = set(link).union(*found)
        if all(frozenset((x, y)) in scores for x in merged for y in merged if x < y):
            groups = [g for g in groups if g not in found] + [merged]
    return groups, scores


ids = collections.defaultdict(list)
for channel in sorted({c for p in pairs for c in (p['a'], p['b'])}):
    ids[key(channel)].append(channel)


def sources(channel):
    return {(p, json.dumps(d[channel])) for p, d in lists.items() if channel in d}


def describe(name):
    out = []
    for channel in ids[name]:
        providers = sorted(p for p, d in lists.items() if channel in d)
        out.append(f"`{channel}`{' ★' if channel in selected else ''} ({', '.join(providers)})")
    return ' ; '.join(out)


def sample(group):
    """Programs of the first day side by side, for one id of each key"""
    chosen = [max((c for c in ids[n] if grids[c]['programs']), key=lambda c: len(grids[c]['programs'])) for n in sorted(group)][:4]
    paris = ZoneInfo('Europe/Paris')
    rows = collections.defaultdict(dict)
    for channel in chosen:
        for start, title in grids[channel]['programs']:
            time = datetime.datetime.fromtimestamp(start, paris)
            rows[time][channel] = title.replace('|', '/')
    times = [t for t in sorted(rows) if t.hour >= 18][:6]
    lines = ['| Heure | ' + ' | '.join(f"{c} ({grids[c]['provider']})" for c in chosen) + ' |', '|---' * (len(chosen) + 1) + '|']
    lines += [f"| {t:%d/%m %H:%M} | " + ' | '.join(rows[t].get(c, '') for c in chosen) + ' |' for t in times]
    return '\n'.join(lines)


groups, scores = clusters(80)
same_source, different = [], []
for group in groups:
    channels = [c for n in group for c in ids[n]]
    names = sorted(group)
    linked = all(any(sources(a) & sources(b) for a in ids[x] for b in ids[y]) for x in names for y in names if x < y)
    (same_source if linked else different).append(group)


def score(group):
    return min(scores[frozenset((x, y))] for x in group for y in group if x < y)


def rank(group):
    return (not any(c in selected for n in group for c in ids[n]), -score(group), sorted(group))


report = ['# Doublons probables entre ID XMLTV', '', '★ = chaîne de la sélection par défaut. Rien n\'a été modifié.', '',
          f'## A. Même identifiant source chez un provider ({len(same_source)} groupes)', '',
          'Deux ID XMLTV pointent sur le même flux : doublon certain dans la configuration.', '']
for n, group in enumerate(sorted(same_source, key=rank), 1):
    report.append(f"- **A{n}** — " + ' **=** '.join(describe(x) for x in sorted(group)))
report += ['', f'## B. Programmes identiques à 80 % ou plus, sources différentes ({len(different)} groupes)', '']
for n, group in enumerate(sorted(different, key=rank), 1):
    report += [f"### B{n} — {score(group)} %", ''] + [f'- {describe(x)}' for x in sorted(group)] + ['', sample(group), '']
open('var/audit/duplicates.md', 'w').write('\n'.join(report) + '\n')

print('A', len(same_source), 'B', len(different))
for title, items in (('A', same_source), ('B', different)):
    print('=====', title)
    for n, group in enumerate(sorted(items, key=rank), 1):
        star = '★' if not rank(group)[0] else ''
        print(f"{title}{n}{star} {score(group)} " + ' = '.join(ids[x][0] + (f'(+{len(ids[x]) - 1})' if len(ids[x]) > 1 else '') for x in sorted(group)))
