#!/usr/bin/env python3
"""Compare a repeat replay to the original independent project audit, without mail bodies."""
import collections
import csv
import html
import json
import sys
from pathlib import Path

before, after = map(Path, sys.argv[1:3])
audit = json.loads((before / 'quality-audit.json').read_text())
old = {r['id']: r for r in audit}
new = json.loads((after / 'results.json').read_text())
manifest = json.loads((after / 'manifest.json').read_text())
assert set(old) == {r['id'] for r in new}, 'Samples differ'
assert manifest['original_content_preserved'], 'Original content changed'

def canonical(value):
    v = (value or '').strip().casefold()
    return {'gigaplan': 'гигаплан', 'рби': 'rbi', 'текта': 'tekta'}.get(v, v)

checks = []
for row in new:
    gold = old[row['id']]
    expected = gold['expected_project']
    verdict = ('Пропуск' if not row['project_id'] else 'Верно' if canonical(row['project']) == canonical(expected) else 'Ошибка') if expected else 'Нет независимой разметки'
    checks.append({'id': row['id'], 'subject': row['subject'], 'expected_project': expected,
                   'before_project': gold['project'], 'project': row['project'], 'verdict': verdict,
                   'status': row['status'], 'classification': row['classification'], 'evidence': gold['evidence']})
baseline = collections.Counter(r['verdict'] for r in audit)
baseline_labeled = sum(bool(r['expected_project']) for r in audit)
counts = collections.Counter(r['verdict'] for r in checks)
metrics = {'sample': len(new), 'labeled': sum(bool(r['expected_project']) for r in checks),
           'correct': counts['Верно'], 'wrong': counts['Ошибка'], 'missed': counts['Пропуск'],
           'assigned': sum(r['project_id'] is not None for r in new),
           'ignored': sum(r['classification'] == 'ignored' for r in new),
           'needs_manual': sum(r['status'] == 'needs_manual' for r in new),
           'errors': sum(bool(r['error']) for r in new),
           'backfilled': [r['id'] for r in new if r['arrival_project_id'] is None and r['project_id'] is not None],
           'content_preserved': manifest['original_content_preserved']}
(after / 'quality-metrics.json').write_text(json.dumps(metrics, ensure_ascii=False, indent=2))
(after / 'quality-audit.json').write_text(json.dumps(checks, ensure_ascii=False, indent=2))
with (after / 'quality-audit.csv').open('w', newline='') as f:
    writer = csv.DictWriter(f, fieldnames=list(checks[0])); writer.writeheader(); writer.writerows(checks)
esc = lambda v: html.escape(str(v or '—'))
rows = ''.join('<tr>' + ''.join(f'<td>{esc(r[k])}</td>' for k in ['id','subject','expected_project','before_project','project','verdict','status']) + '</tr>' for r in checks)
page = f'''<!doctype html><html lang="ru"><meta charset="utf-8"><title>Повторная проверка распределения почты</title>
<style>body{{font:16px system-ui;margin:32px;color:#172433}}table{{border-collapse:collapse;width:100%}}td,th{{padding:9px;border:1px solid #ddd;text-align:left}}th{{background:#eef3f8;position:sticky;top:0}}small{{color:#526171}}</style>
<h1>Повторная проверка 100 писем</h1><p>Та же выборка, тот же порядок поступления, сброс проектов перед каждым прогоном. Исходная разметка не изменена.</p>
<p>До: {baseline['Верно']} верных назначений из {baseline_labeled} размеченных писем, {baseline['Ошибка']} ошибочных, {baseline['Пропуск']} пропущенных.<br>
После: {metrics['correct']} верных из {metrics['labeled']}, {metrics['wrong']} ошибочных, {metrics['missed']} пропущенных.</p>
<p>Всего назначено: {metrics['assigned']}. Игнорируется: {metrics['ignored']}. Ручной разбор: {metrics['needs_manual']}. Ошибок обработки: {metrics['errors']}. Исходные письма и MIME сохранены: {metrics['content_preserved']}.</p>
<p>Ограничения: проверка выполнена на той же выборке после исправления обнаруженных ошибок. В конфигурацию добавлены подтверждённые клиентские домены и ключ Jira. Это регрессионная проверка, а не оценка качества на новой почте. Письма без независимой разметки не включаются в точность; совпадение названий Aspro и Redmine требует проверки менеджером.</p>
<table><thead><tr><th>ID</th><th>Тема</th><th>Ожидается</th><th>До</th><th>После</th><th>Оценка</th><th>Статус</th></tr></thead><tbody>{rows}</tbody></table></html>'''
(after / 'quality-report.html').write_text(page)
for name in ['quality-metrics.json','quality-audit.json','quality-audit.csv','quality-report.html']:
    (after / name).chmod(0o600)
print(json.dumps(metrics, ensure_ascii=False, indent=2))
