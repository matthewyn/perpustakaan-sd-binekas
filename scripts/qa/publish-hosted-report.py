"""Publish a credential-redacted JUnit/HTML summary, without raw login traces."""
import argparse
import html
import json
import os
from pathlib import Path
import sys
import urllib.parse
import xml.etree.ElementTree as ET


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--input', default='build/qa-hosted/junit-raw.xml')
    parser.add_argument('--output', default='build/qa-hosted/public')
    parser.add_argument('--expected-tests', type=int, default=71)
    parser.add_argument('--evidence')
    parser.add_argument('--cleanup', default='test-results/cleanup-summary.json')
    parser.add_argument('--require-release-proof', action='store_true')
    args = parser.parse_args()
    secrets = {os.environ.get(key) for key in (
        'QA_PASSWORD', 'QA_SUPABASE_SERVICE_ROLE_KEY', 'SUPABASE_SERVICE_ROLE_KEY', 'SUPABASE_API_KEY'
    )} - {None, ''}
    patterns = set(secrets)
    for secret in secrets:
        patterns.update([json.dumps(secret)[1:-1], json.dumps(secret, ensure_ascii=False)[1:-1],
                         urllib.parse.quote(secret, safe=''), urllib.parse.quote_plus(secret)])

    def redact(value):
        for pattern in sorted(patterns, key=len, reverse=True):
            value = value.replace(pattern, '[REDACTED]')
        return value

    output = Path(args.output)
    output.mkdir(parents=True, exist_ok=True)
    source = Path(args.input)
    root = ET.parse(source).getroot() if source.exists() else ET.Element('testsuites')
    for node in root.iter():
        node.text = redact(node.text or '')
        node.tail = redact(node.tail or '')
        for key, value in node.attrib.items():
            node.set(key, redact(value))
    # Raw attachment paths are unhelpful in this deliberately limited artifact.
    for case in root.iter('testcase'):
        for node in list(case):
            if node.tag in ('system-out', 'system-err'):
                case.remove(node)
    cases = list(root.iter('testcase'))
    failures = sum(case.find('failure') is not None or case.find('error') is not None for case in cases)
    skipped = sum(case.find('skipped') is not None for case in cases)
    passed = len(cases) - failures - skipped
    runner_errors = int(root.get('errors', '0'))
    reported_failures = int(root.get('failures', '0'))
    valid = (source.exists() and len(cases) == args.expected_tests and failures == 0
             and skipped == 0 and runner_errors == 0 and reported_failures == 0)
    summary = f'{passed} passed; {failures} failed; {skipped} skipped; {len(cases)}/{args.expected_tests} expected cases'
    if runner_errors:
        summary += f'; {runner_errors} runner errors'
    evidence = {}
    if args.evidence and Path(args.evidence).exists():
        evidence = json.loads(Path(args.evidence).read_text())
    verified = (evidence.get('deployedRevisionVerified') is True and evidence.get('postTestRevisionVerified') is True
                and evidence.get('releaseBefore') == evidence.get('releaseAfter')
                and isinstance(evidence.get('releaseAfter'), dict) and bool(evidence['releaseAfter'].get('commit')))
    if (args.require_release_proof or evidence.get('releaseVerificationRequired')) and not verified:
        valid = False
        summary += '; deployed release verification failed'
    revision_note = ('Verified deployed commit: ' + str(evidence.get('releaseAfter', {}).get('commit'))
                     if verified else 'Deployed application revision was not independently verified.')
    cleanup = {}
    if Path(args.cleanup).exists():
        raw_cleanup = json.loads(Path(args.cleanup).read_text())
        cleanup = {'checked': raw_cleanup.get('checked', 0), 'failed': len(raw_cleanup.get('failures', []))}
        if cleanup['failed']:
            valid = False
            summary += '; fixture recovery failed'
    # Publish only bounded public metadata and cleanup counts, never fixture IDs or raw errors.
    public_evidence = {'target': 'https://perpus-qa.sekolahbinekas.sch.id', 'tests': len(cases),
                       'passed': passed, 'failed': failures, 'skipped': skipped, 'valid': valid,
                       'deployedRevisionVerified': verified, 'cleanup': cleanup}
    if verified:
        allowed = ('commit', 'releaseId', 'archiveSha256', 'phpVersion', 'environment', 'supabaseProjectRef')
        public_evidence['release'] = {key: evidence['releaseAfter'].get(key) for key in allowed}
    (output / 'validation.json').write_text(redact(json.dumps(public_evidence, indent=2)) + '\n', encoding='utf-8')
    rows = []
    for case in cases:
        error = case.find('failure')
        if error is None:
            error = case.find('error')
        status = 'failed' if error is not None else ('skipped' if case.find('skipped') is not None else 'passed')
        details = '' if error is None else ET.tostring(error, encoding='unicode', method='text')
        name = case.get('classname', '') + ' — ' + case.get('name', '')
        rows.append('<tr><td>' + html.escape(name) + '</td><td>' + status + '</td><td>' +
                    html.escape(case.get('time', '')) + '</td><td><pre>' + html.escape(details) + '</pre></td></tr>')
    ET.ElementTree(root).write(output / 'junit.xml', encoding='utf-8', xml_declaration=True)
    (output / 'index.html').write_text(
        '<!doctype html><html lang="en"><meta charset="utf-8"><title>Hosted QA results</title>'
        '<style>body{font:16px system-ui;margin:2rem}table{border-collapse:collapse;width:100%}'
        'td,th{border:1px solid #ccc;padding:.5rem;text-align:left}pre{white-space:pre-wrap}</style>'
        '<h1>Hosted QA results</h1><p>' + html.escape(summary) + '</p>'
        '<p>Target: https://perpus-qa.sekolahbinekas.sch.id</p>'
        '<p>' + html.escape(revision_note) + ' The five controlled race cases remain in local CI.</p>'
        '<p><a href="junit.xml">Redacted JUnit report</a></p>'
        '<table><tr><th>Test</th><th>Status</th><th>Seconds</th><th>Failure details</th></tr>' +
        ''.join(rows) + '</table></html>', encoding='utf-8')
    if os.environ.get('GITHUB_STEP_SUMMARY'):
        with open(os.environ['GITHUB_STEP_SUMMARY'], 'a', encoding='utf-8') as stream:
            stream.write('## Hosted QA validation\n\n' + summary + '\n\n'
                         'Target: https://perpus-qa.sekolahbinekas.sch.id\n\n'
                         'Test-code revision: `' + os.environ.get('GITHUB_SHA', 'local') + '`\n\n'
                         + revision_note + '\n')
    print(summary)
    return 0 if valid else 1


if __name__ == '__main__':
    sys.exit(main())
