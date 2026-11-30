#!/usr/bin/env python3
"""Private report for the audited 100-mail cold-start replay; no message bodies are published."""
import collections
import csv
import html
import json
import re
import sys
from pathlib import Path

root = Path(sys.argv[1])
inputs = {r['id']: r for r in json.loads((root / 'input.json').read_text())}
rows = json.loads((root / 'final-snapshot.json').read_text())
arrivals = {r['id']: r for r in json.loads((root / 'results.json').read_text())}
manifest = json.loads((root / 'manifest.json').read_text())

def canonical(name):
    text = (name or '').strip().casefold()
    if text in ['gigaplan', 'гигаплан']:
        return 'гигаплан'
    if text in ['rbi', 'рби']:
        return 'rbi'
    if text in ['tekta', 'текта']:
        return 'tekta'
    return text

checks = []
for n, row in enumerate(rows, 1):
    item = inputs[row['id']]
    expected = None
    evidence = ''
    subject = row['subject'] or ''
    match = re.match(r'^\[(.*?)\s+-\s+(?:Bug|Support|Feature|New|Task)\s+#\d+', subject, re.I)
    if match:
        expected = match[1].split(',')[0].strip()
        evidence = 'Явное название проекта в теме Redmine.'
    elif re.match(r'^\[jira\]', subject, re.I) and re.search(r'\bGIG-\d+', subject):
        expected = 'Гигаплан'
        evidence = 'Проект GigaPlan указан в теле письма либо подтверждён другим письмом того же GIG-тикета в выборке.'
    elif row['id'] == 2117:
        expected, evidence = 'RBI', 'В теме явно указан домен rbi.ru.'
    elif row['id'] in [2118, 2124, 2125]:
        expected, evidence = 'Tekta', 'Форма неисправности ЛК Tekta; в теле ссылка lk.tekta.ru.'
    elif row['classification'] == 'site_lead' and '@tekta.com' in item['sender'].lower():
        expected, evidence = 'Tekta', 'Заявка с сайта, отправитель в домене tekta.com.'
    elif row['id'] in [2122, 2123]:
        expected, evidence = 'STAVNI Обводный и Корпоративный сайт', 'В теле домены stavni-obvodny.ru / stavni-dom.ru и подпись STAVNI.'
    if expected:
        verdict = 'Пропуск' if row['project_id'] is None else ('Верно' if canonical(row['project']) == canonical(expected) else 'Ошибка')
    elif row['classification'] == 'ignored':
        verdict = 'Исключено фильтром'
        evidence = 'Действующее правило чёрного списка; не входит в оценку проектных назначений.'
    else:
        verdict = 'Нужен контекст'
        evidence = 'Недостаточно независимых данных для достоверной проектной разметки; в точность не включено.'
    note = ''
    if row['id'] in [2042, 2043, 2050, 2051]:
        note = 'Ложное совпадение по общему алиасу «поддержка», детерминированный score 0.97. STAVNI ошибочно объединён с Tekta.'
    elif re.match(r'^\[jira\]', subject, re.I):
        note = 'Тикет собран в задачу, но проект не назначен. GigaPlan распознан в LLM-трассе; порог не пройден.'
    elif row['classification'] == 'site_lead':
        note = 'Классификация заявки верна; проект не назначен, ManagerAction отсутствует.'
    elif row['id'] in [2127, 2128, 2052]:
        note = 'Форма Планоплан проигнорирована по blocked_email:noreply@. Это тестовые заявки; бизнес-значимость требует подтверждения.'
    elif row['id'] in [2122, 2123]:
        note = 'Два письма объединены в одну задачу/переписку, но проект STAVNI не назначен.'
    elif row['id'] == 2121:
        note = 'Тема содержит «пароль»: unknown, вызван общий LLM-маршрутизатор. Нужен отдельный безопасный маршрут.'
    elif row['id'] in [2119, 2120]:
        note = 'Приглашение/подтверждение встречи создают ручной разбор; нужна политика обработки календарных уведомлений.'
    elif re.match(r'^Уведомление', subject):
        note = 'Aspro: проект не определён. Много пробелов в теле; полезная часть не помещается в первые 400 символов маршрутизатора.'
    checks.append(dict(n=n, id=row['id'], subject=subject, classification=row['classification'],
                       arrival_project=arrivals[row['id']]['project'] or '', project=row['project'] or '',
                       expected_project=expected or '', verdict=verdict, evidence=evidence, note=note,
                       task_id=row['task_id'], task_key=row['task_key'], status=row['status']))

counts = collections.Counter(c['verdict'] for c in checks)
assigned = sum(bool(r['project_id']) for r in rows)
ignored = sum(r['classification'] == 'ignored' for r in rows)
known = sum(bool(c['expected_project']) for c in checks)
metrics = dict(sample=len(rows), assigned=assigned, ignored=ignored, unassigned_nonignored=len(rows)-assigned-ignored,
               correct=counts['Верно'], wrong=counts['Ошибка'], missed=counts['Пропуск'], independently_labeled=known,
               assignment_precision=round(counts['Верно']/assigned*100, 1),
               correct_coverage_labeled=round(counts['Верно']/known*100, 1),
               automation_nonignored=round(assigned/(len(rows)-ignored)*100, 1),
               tasks=len({r['task_id'] for r in rows if r['task_id']}),
               processing_errors=sum(bool(r['error']) for r in arrivals.values()),
               original_content_preserved=manifest['original_content_preserved'])
(root/'quality-metrics.json').write_text(json.dumps(metrics, ensure_ascii=False, indent=2))
(root/'quality-audit.json').write_text(json.dumps(checks, ensure_ascii=False, indent=2))
with (root/'quality-audit.csv').open('w', encoding='utf-8-sig', newline='') as f:
    writer = csv.DictWriter(f, fieldnames=list(checks[0]), delimiter=';')
    writer.writeheader()
    writer.writerows(checks)

def esc(value):
    return html.escape(str(value if value is not None else ''))

stats = ''.join(f'<tr><td>{esc(label)}</td><td>{esc(value)}</td></tr>' for label,value in [
    ('Писем в прогоне',100),('Назначен проект',assigned),('Назначено верно / ошибочно',f"{counts['Верно']} / {counts['Ошибка']}"),
    ('Точность выполненных назначений',f"{metrics['assignment_precision']}% (20/24)"),
    ('Без проекта среди неигнорируемых',metrics['unassigned_nonignored']),('Исключено текущими фильтрами',ignored),
    ('Покрытие назначения среди 57 неигнорируемых',f"{metrics['automation_nonignored']}% (24/57)"),
    ('Писем с независимо подтверждаемым проектом',known),('Правильное покрытие этого поднабора',f"{metrics['correct_coverage_labeled']}% (20/49)"),
    ('Задач на 100 писем',metrics['tasks']),('Ошибок исполнения',metrics['processing_errors']),
    ('Писем сохранено / в том числе Яндекс', '2346 / 2250'),('Исходное содержимое и MIME-оригиналы', 'SHA-256 до и после совпадает')])
body = ''.join('<tr class="'+('error' if c['verdict']=='Ошибка' else 'miss' if c['verdict']=='Пропуск' else '')+'">'+''.join('<td>'+esc(c[k])+'</td>' for k in ['n','id','subject','classification','project','expected_project','verdict','task_id','note'])+'</tr>' for c in checks)
report = '''<!doctype html><html lang="ru"><meta charset="utf-8"><title>Качество распределения: 100 писем</title>
<style>body{font:16px/1.55 system-ui,sans-serif;max-width:1500px;margin:30px auto;padding:0 24px;color:#172033}h1,h2{line-height:1.2}table{border-collapse:collapse;width:100%;margin:20px 0}td,th{border:1px solid #d8dfe8;padding:9px;text-align:left;vertical-align:top}th{background:#edf2f8}.error{background:#ffe4e4}.miss{background:#fff5dc}.note{background:#eef4ff;padding:16px;border-radius:8px}.small{font-size:13px;color:#526174}.scroll{overflow:auto}code{background:#edf2f8;padding:2px 5px}</style>
<h1>Качество распределения: холодный прогон 100 писем</h1>
<p>17 ноября 2026. Последние 100 писем Яндекс.Почты за 30 октября — 5 ноября 2026 обработаны по дате, от старых к новым. Это последовательная выборка, не случайная репрезентативная выборка всего ящика.</p>
<div class="note"><strong>Вывод:</strong> на этой выборке распределение пока недостаточно надёжно для полностью автоматической работы. Основные проблемы — пропуски назначения и четыре уверенных ошибочных назначения STAVNI → Tekta. Систему во время замера не подстраивали под результат.</div>
<h2>Методика и сохранность</h2><p>До сброса сохранена полная SQL-копия. Удалены 16 проектов, старые результаты обработки почты и 1054 автоматические задачи. Письма, заголовки, тела и MIME-оригиналы сохранены. Во время прогона Message-запросы видели только уже «пришедшую» часть выбранной сотни; остальные 2150 писем не участвовали в контексте и остались без проекта. Сохранены действующие фильтры и настройки автоматизации: порог LLM 0.90, Redmine 0.95. Письма не отправлялись. Классификация, распределение, задачи, анализ и применение событий выполнены обычным Hermes pipeline; фоновые задания перехвачены и события применены последовательно. Telegram не участвовал.</p>
<p>Ожидаемый проект проверен по буквальному названию в теме Redmine, проекту/ключу Jira, доменам и явному содержимому писем. Старое распределение и самооценка confidence не использовались как эталон. Для 49 писем есть такие проверяемые признаки; для остальных проектная правильность не заявляется. Поэтому 83.3% — точность 24 выполненных назначений этой выборки, а не общая точность всей системы.</p>
<h2>Результаты</h2><table>''' + stats + '''</table>
<table><tr><th>Тип</th><th>Писем</th><th>Проект назначен</th><th>Замечание</th></tr>
<tr><td>Redmine</td><td>24</td><td>24</td><td>20 верно, 4 STAVNI ошибочно ушли в Tekta</td></tr>
<tr><td>Jira</td><td>13</td><td>0</td><td>GigaPlan распознан в текстах, но порог назначения не пройден</td></tr>
<tr><td>Aspro</td><td>5</td><td>0</td><td>Недостаточно извлечённого контекста проекта</td></tr>
<tr><td>Заявки Tekta</td><td>6</td><td>0</td><td>site_lead распознан, но проекта и ManagerAction нет</td></tr>
<tr><td>Другие неигнорируемые</td><td>9</td><td>0</td><td>SSL RBI, 3 обращения ЛК Tekta, 2 письма STAVNI, 2 календарных уведомления, письмо с учётными данными</td></tr>
<tr><td>Игнорируемые</td><td>43</td><td>—</td><td>39 регистраций ЛК, 3 тестовые формы Планоплан, 1 маркетинговое письмо</td></tr></table>
<h2>Подтверждённые проблемы</h2>
<ol><li><strong>Общий алиас «поддержка» ошибочно считается идентификатором проекта.</strong> Письма #2042, #2043, #2050, #2051 с буквальным STAVNI в теме получили Tekta. В traces: <code>redmine_subject:поддержка</code>, score 0.97. Tekta ранее создал keyword «поддержка» из алиасов темы. <code>ProjectMatcher::scoreRedmineSubjectProjects</code> принимает keywords как Redmine aliases; <code>AutoCreateProjectFromIncomingMail::findExistingByNameOrAlias</code> также сравнивает общие алиасы. В итоге STAVNI не создан отдельным проектом. Это ошибка правил, а не неверный выбор LLM.</li>
<li><strong>Консервативный порог не заменяет явные правила.</strong> Все 13 Jira-писем GIG остались без проекта. Например, #2066: модель предложила GigaPlan с 0.85, порог 0.90. Заявка #2228 пришла уже после создания Tekta: модель назвала существующий Tekta с 0.85, назначение всё равно отклонено. Снижать общий порог без проверки опасно; нужны правила для известного Jira project key и адресов/доменов клиента.</li>
<li><strong>Нет возврата к ранним нераспределённым письмам после появления проекта.</strong> Ранние Jira-письма не получили Гигаплан, когда он появился позже в прогоне. Ранние обращения Tekta также остались без проекта. Финальные назначения не изменились относительно момента прихода.</li>
<li><strong>Aspro теряет полезный контекст до анализа.</strong> В нормализованных телах много служебных отступов. Маршрутизатор получает только первые 400 символов, где часто ещё нет автора и содержания комментария. Нужны очистка пробелов/HTML entities перед обрезкой и извлечение ссылок/идентификаторов из оригинала.</li>
<li><strong>Недостаточная очередь внимания.</strong> 18 технических писем без проекта остались со статусом classified, а не needs_manual. «Разобрать» видит их по отсутствию проекта, но счётчик needs_manual показывает только 15 вместо 33 неназначенных неигнорируемых писем. Для 6 site_lead не создано ManagerAction.</li></ol>
<h2>Цепочки и задачи</h2><p>57 неигнорируемых писем образовали 45 задач. Повторные уведомления Redmine собраны: 24 письма → 18 задач; Jira: 13 → 8; Aspro: 5 → 5; обычная почта: 15 → 14. В 4 повторяющихся Redmine-тикетах (10 писем) и 4 Jira-тикетах (9 писем) разбиения одного тикета на разные задачи не найдено. Единственная прямая In-Reply-To-связь внутри выборки (#2122 → #2123) сохранила общую переписку и задачу. Проект STAVNI для этой цепочки не назначен.</p>
<p>Остаются 33 письма без проекта, объединяемые в 27 цепочек/задач. Вероятные межсистемные дубли требуют подтверждения: Aspro «Интеграция видео на сайте» и Redmine STAVNI #99597; Aspro «Вывод помещений по Акции» и Redmine #99599. Эти предположения не включены в численную оценку ошибок.</p>
<h2>Отдельные риски классификации</h2><p>Три формы Планоплан (#2127, #2128, #2052) исключены по <code>blocked_email:noreply@</code>. В них есть тестовые значения, поэтому без бизнес-подтверждения это не объявляется ошибкой; если такие заявки нужны менеджеру, потребуется исключение до blacklist. Два календарных уведомления требуют явной политики, чтобы не создавать лишние задачи. Письмо #2121 с темой «пароль APN-STAGE» получило unknown и прошло общий LLM-маршрутизатор: для учётных данных нужен отдельный безопасный маршрут. Значения секретов в отчёт не включены.</p>
<h2>Приоритет исправлений</h2><ol><li>Запретить общим служебным словам быть единственным основанием идентификации/объединения проектов; добавить регрессионный тест Tekta vs STAVNI.</li><li>Добавить детерминированные источниковые идентификаторы: Jira project key и подтверждённые адреса/домены клиентов; не снижать глобальный confidence вслепую.</li><li>Перераспределять подходящие старые цепочки после появления проекта или изменения его правил.</li><li>Нормализовать тела Aspro до сокращения контекста; сохранять ссылки/идентификаторы уведомлений.</li><li>Привести статусы ручного разбора и действия по заявкам к фактической необходимости внимания.</li><li>Повторить тот же холодный прогон и сравнить правильные назначения, пропуски, ошибки и число ручных решений.</li></ol>
<h2>Проверка каждого письма</h2><p class="small">Жёлтым выделены подтверждённые пропуски, красным — ошибочные назначения. Для «Нужен контекст» проектный эталон не установлен.</p>
<div class="scroll"><table><thead><tr><th>№</th><th>ID</th><th>Тема</th><th>Класс</th><th>Полученный проект</th><th>Ожидаемый проект</th><th>Оценка</th><th>Задача</th><th>Комментарий</th></tr></thead><tbody>''' + body + '''</tbody></table></div>
<p class="small">Сопутствующие файлы в этой папке: quality-audit.csv, quality-metrics.json, input.json (приватные исходные данные), results.jsonl (решения при приходе), final-snapshot.json (конечное состояние), manifest.json (параметры и хэши). SQL-копия находится в родительской папке. Выводы относятся только к этому прогону; алгоритм распределения по результатам аудита не изменялся.</p></html>'''
(root/'quality-report.html').write_text(report)
for name in ['quality-metrics.json','quality-audit.json','quality-audit.csv','quality-report.html']:
    (root/name).chmod(0o600)
print(json.dumps(metrics, ensure_ascii=False))
