#!/usr/bin/env python3
"""Report an independently labelled mail batch. Private outputs contain no mail bodies."""
import collections
import csv
import html
import json
import sys
from pathlib import Path

root = Path(sys.argv[1])
labels = {r['id']: r for r in json.loads((root/'independent-labels.json').read_text())}
results = json.loads((root/'results.json').read_text())
snapshot = {r['id']: r for r in json.loads((root/'final-snapshot.json').read_text())}
manifest = json.loads((root/'manifest.json').read_text())
assert set(labels) == {r['id'] for r in results}, 'Label/sample mismatch'
checks = []
for row in results:
    label = labels[row['id']]
    expected = label['expected_project']
    verdict = ('Верно' if row['project'] == expected else 'Ошибочно проигнорировано' if row['classification'] == 'ignored' else 'Нет проекта' if row['project_id'] is None else 'Другой проект') if expected else 'Без проектной разметки'
    checks.append({'id':row['id'], 'subject':row['subject'], 'expected_project':expected, 'project':row['project'],
                   'classification':row['classification'], 'status':row['status'], 'verdict':verdict,
                   'evidence':label['evidence'], 'review_note':label['review_note'],
                   'task_id':row['task_id'], 'conversation_id':row['conversation_id'],
                   'actions':snapshot[row['id']]['actions']})
verdicts = collections.Counter(r['verdict'] for r in checks)
labeled = sum(bool(r['expected_project']) for r in checks)
assigned_labeled = sum(bool(r['project']) and bool(r['expected_project']) for r in checks)
metrics = {'sample':len(results), 'labeled':labeled, 'correct':verdicts['Верно'],
           'wrong_project':verdicts['Другой проект'], 'false_ignored':verdicts['Ошибочно проигнорировано'],
           'missed':verdicts['Нет проекта'], 'coverage_on_labeled':round(verdicts['Верно']/labeled,4) if labeled else None,
           'precision_on_labeled_assigned':round(verdicts['Верно']/assigned_labeled,4) if assigned_labeled else None,
           'assigned':sum(r['project_id'] is not None for r in results),
           'classification':dict(collections.Counter(r['classification'] for r in results)),
           'status':dict(collections.Counter(r['status'] for r in results)),
           'unassigned_nonignored':[r['id'] for r in results if r['project_id'] is None and r['classification'] != 'ignored'],
           'errors':[r['id'] for r in results if r['error']],
           'original_content_preserved':manifest['original_content_preserved'],
           'backfilled':[r['id'] for r in results if r['arrival_project_id'] is None and r['project_id'] is not None]}
chains = []
default_chains = [('STAVNI: условия труда',[2081,2082,2083,2084,2085,2086,2087]),
                  ('PEAK: планы VILLA AB',[2088,2092]),('STAVNI: тестовая копия',[2095,2096]),
                  ('Испанский сайт',[2089,2090]),('Сбер2В: технические вопросы',[2093,2091,2115,2116])]
chain_spec = json.loads((root/'chain-checks.json').read_text()) if (root/'chain-checks.json').exists() else [{'name': name, 'ids': ids} for name, ids in default_chains]
for spec in chain_spec:
    name, ids = spec['name'], spec['ids']
    entries = [snapshot[i] for i in ids if i in snapshot]
    chains.append({'name':name, 'ids':[r['id'] for r in entries], 'tasks':sorted({r['task_id'] for r in entries if r['task_id']}),
                   'conversations':sorted({r['conversation_id'] for r in entries if r['conversation_id']}),
                   'projects':sorted({r['project'] for r in entries if r['project']})})
review_messages = [r for r in snapshot.values() if r.get('needs_review', r['status'] == 'needs_manual')]
metrics['review_messages'] = len(review_messages)
metrics['review_chains'] = len({r.get('chain_key', f"conversation:{r['conversation_id']}") for r in review_messages})
metrics['site_leads_with_actions'] = sum(r['classification'] == 'site_lead' and bool(r['actions']) for r in snapshot.values())
metrics['chains'] = chains
findings = json.loads((root/'review-findings.json').read_text()) if (root/'review-findings.json').exists() else []
metrics['review_findings'] = findings
metrics['correct_project_but_newsletter'] = [r['id'] for r in checks if r['verdict'] == 'Верно' and r['classification'] == 'newsletter']
esc = lambda v: html.escape(str(v if v is not None else '—'))
table = ''.join('<tr>'+''.join('<td>'+esc(r[k])+'</td>' for k in ['id','subject','expected_project','project','classification','status','verdict','review_note'])+'</tr>' for r in checks)
issues = [r for r in checks if r['verdict'] not in ['Верно','Без проектной разметки']]
issue_html = ''.join(f'<li>#{r["id"]}: {esc(r["subject"])} — {esc(r["verdict"])}.</li>' for r in issues)
finding_html = ''.join(f'<li><b>{esc(r["priority"])}: {esc(r["problem"])}</b> Статус: {esc(r.get("status","Обнаружено"))}. Письма: {esc(r["ids"])}. {esc(r["reason"])} Исправление: {esc(r["recommendation"])}</li>' for r in findings)
chain_html = ''.join('<tr>'+''.join('<td>'+esc(r[k])+'</td>' for k in ['name','ids','tasks','conversations','projects'])+'</tr>' for r in chains)
page = f'''<!doctype html><html lang="ru"><meta charset="utf-8"><title>Следующие 100 писем: независимая проверка</title>
<style>body{{font:16px system-ui;margin:30px;color:#182738}}table{{border-collapse:collapse;width:100%;margin:22px 0}}td,th{{padding:8px;border:1px solid #dce1e8;text-align:left;vertical-align:top}}th{{background:#eef3f8}}code{{white-space:pre-wrap}}</style>
<h1>Следующие 100 писем: проверка распределения</h1>
<p>Выборка №{manifest.get('offset', 0)+1}–{manifest.get('offset', 0)+len(results)} по убыванию даты, обработана от старых писем к новым; пересечений с первой сотней нет. Проекты и память первой проверки сохранены. Это проверка новой исторической пачки с уже настроенными проектами, параметры сброса выбранной пачки сохранены в manifest. Для повторного прогона применяются исправления, указанные в разборе причин.</p>
<p>Правильно назначено {metrics['correct']} из {labeled} независимо размеченных писем ({100*metrics['coverage_on_labeled']:.1f}%). Другой проект: {metrics['wrong_project']}. Ошибочно проигнорировано: {metrics['false_ignored']}. Без проекта: {metrics['missed']}.</p>
<p>Всего назначено: {metrics['assigned']}/100. Классификации: {esc(metrics['classification'])}. Статусы: {esc(metrics['status'])}. Ошибки обработки: {esc(metrics['errors'])}. Исходные письма/MIME сохранены: {metrics['original_content_preserved']}.</p>
<p>Действия по заявкам: {metrics['site_leads_with_actions']}. В ручном разборе: {metrics['review_messages']} писем в {metrics['review_chains']} цепочках.</p><h2>Обнаруженные ошибки по разметке</h2><ul>{issue_html}</ul>
<p>Оценка дана по явным названиям, доменам и ключам тикетов, а не по confidence модели. Остальные письма не включены в проектную точность. Новые рабочие темы без подтверждённого проекта могут обоснованно требовать ручного разбора; статус needs_manual при известном проекте может относиться к неуверенному смысловому анализу.</p>
<h2>Проверка классификации и рекомендации</h2><ul>{finding_html}</ul><p>Верный проект при ошибочном классе newsletter: {esc(metrics['correct_project_but_newsletter'])}. Эти письма не следует считать успешно обработанными целиком.</p><h2>Цепочки</h2><table><tr><th>Переписка</th><th>Письма</th><th>Задачи</th><th>Conversation</th><th>Проекты</th></tr>{chain_html}</table>
<h2>Все результаты</h2><table><tr><th>ID</th><th>Тема</th><th>Ожидается</th><th>Назначено</th><th>Класс</th><th>Статус</th><th>Оценка</th><th>Примечание</th></tr>{table}</table></html>'''
for name, value in [('quality-metrics.json',metrics),('quality-audit.json',checks)]:
    (root/name).write_text(json.dumps(value,ensure_ascii=False,indent=2));(root/name).chmod(0o600)
(root/'quality-report.html').write_text(page);(root/'quality-report.html').chmod(0o600)
with (root/'quality-audit.csv').open('w',newline='') as f:
    writer=csv.DictWriter(f,fieldnames=list(checks[0]));writer.writeheader();writer.writerows(checks)
(root/'quality-audit.csv').chmod(0o600)
print(json.dumps(metrics,ensure_ascii=False,indent=2))
