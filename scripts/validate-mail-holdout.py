#!/usr/bin/env python3
"""Gate a mail replay on independent labels and independently chosen chain checks."""
import json
import sys
from pathlib import Path
root = Path(sys.argv[1])
rows = {r['id']:r for r in json.loads((root/'results.json').read_text())}
labels = json.loads((root/'independent-labels.json').read_text())
snapshot = {r['id']:r for r in json.loads((root/'final-snapshot.json').read_text())}
manifest = json.loads((root/'manifest.json').read_text())
problems=[]
if not manifest['original_content_preserved']:problems.append('Original content changed')
if set(rows) != {r['id'] for r in labels}:problems.append('Sample differs from labels')
for gold in labels:
    row=rows[gold['id']]
    if row['error']:problems.append(f"#{row['id']}: processing error {row['error']}")
    if gold['expected_project']:
        if row['project'] != gold['expected_project']:problems.append(f"#{row['id']}: expected {gold['expected_project']}, got {row['project']}")
        if row['classification'] in ['ignored','newsletter','personal']:problems.append(f"#{row['id']}: working mail excluded as {row['classification']}")
        if gold.get('requires_task',True) and row['task_id'] is None:problems.append(f"#{row['id']}: working mail has no task")
    if row['project'] in gold.get('forbidden_projects', []):
        problems.append(f"#{row['id']}: cited demonstration site became the project")
    if gold.get('expected_working') and row['classification'] in ['ignored','newsletter','personal']:
        problems.append(f"#{row['id']}: live working discussion excluded")
    if gold.get('expected_unassigned') and row['project_id'] is not None:
        problems.append(f"#{row['id']}: unsupported automatic project assignment")
    if gold.get('expected_task_source') and (row['task_source'] != gold['expected_task_source'] or row['task_key'] != gold['expected_task_key']):
        problems.append(f"#{row['id']}: wrong external task {row['task_source']}:{row['task_key']}")
    if 'expected_requires_manager' in gold and row['requires_manager'] is not gold['expected_requires_manager']:
        problems.append(f"#{row['id']}: manager participation mismatch")
    if gold.get('expected_manager_action') and not snapshot[row['id']]['actions']:
        problems.append(f"#{row['id']}: explicit manager request has no action")
    if gold.get('expected_task_workflow') and snapshot[row['id']].get('task_workflow_status') != gold['expected_task_workflow']:
        problems.append(f"#{row['id']}: wrong task workflow")
    if snapshot[row['id']].get('task_pending_actions',0) > 1:
        problems.append(f"#{row['id']}: multiple pending actions in task")
    if row['classification'] == 'site_lead' and row['project_id'] is not None:
        if row['requires_manager'] is not True or not snapshot[row['id']]['actions']:
            problems.append(f"#{row['id']}: assigned site lead has no manager action")
    if row['classification'] in ['newsletter','ignored'] and (row['task_id'] is not None or snapshot[row['id']]['actions']):
        problems.append(f"#{row['id']}: noise/newsletter created a task or manager action")
    if gold.get('context_only') and (row['task_id'] is not None or row['requires_manager'] is True or snapshot[row['id']]['actions'] or snapshot[row['id']].get('needs_review',False)):
        problems.append(f"#{row['id']}: informational context created work/action")
    if gold.get('expected_classification') and row['classification'] != gold['expected_classification']:
        problems.append(f"#{row['id']}: expected class {gold['expected_classification']}, got {row['classification']}")
if (root/'chain-checks.json').exists():
    for chain in json.loads((root/'chain-checks.json').read_text()):
        group=[rows[i] for i in chain['ids'] if rows[i]['classification'] != 'ignored']
        tasks={r['task_id'] for r in group}
        if len(tasks)!=1 or None in tasks:problems.append(f"{chain['name']}: split/missing tasks {tasks}")
report={'passed':not problems,'problems':problems,'sample':len(rows),'labelled':sum(bool(r['expected_project']) for r in labels)}
(root/'validation.json').write_text(json.dumps(report,ensure_ascii=False,indent=2));(root/'validation.json').chmod(0o600)
print(json.dumps(report,ensure_ascii=False,indent=2))
sys.exit(0 if not problems else 1)
