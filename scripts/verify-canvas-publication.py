"""Check an exported Canvas submission in a disposable offline Chromium context and sign the result.

Usage: python scripts/verify-canvas-publication.py submission.json --key private.pem --output result.json
Use a nonprivileged operator account on a machine with Python Playwright and Chromium installed.
"""
import argparse
import base64
from datetime import datetime, timezone
import hashlib
import json
import os
import re
from pathlib import Path
import subprocess

from playwright.sync_api import sync_playwright

ROOT = Path(__file__).resolve().parents[1]
SCRIPTS = ('public-agent-canvas.js', 'canvas-audio-sdk.js', 'vendor/acorn.js', 'canvas-preview-guard.js',
           'canvas-scene-tester.js', 'canvas-library-runtime.js')


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('bundle', type=Path)
    parser.add_argument('--assets-dir', type=Path, help='Directory holding the exported image files')
    parser.add_argument('--key', type=Path, required=True)
    parser.add_argument('--output', type=Path, required=True)
    args = parser.parse_args()
    raw = args.bundle.read_bytes()
    bundle = json.loads(raw)
    if bundle.get('policy') != 'canvas-publication-1':
        raise ValueError('Unsupported verification policy')
    scripts = {name: (ROOT / 'assets/js' / name).read_bytes() for name in SCRIPTS}
    if bundle.get('runtime') != {name: hashlib.sha256(code).hexdigest() for name, code in scripts.items()}:
        raise ValueError('Check out the matching Stoneward renderer before testing')
    assets = {}
    for asset in bundle.get('assets', []):
        if not re.fullmatch('[0-9a-f]{32}', asset['id']):
            raise ValueError('Invalid image identity')
        path = (args.assets_dir or args.bundle.parent) / (asset['id'] + '.bin')
        if path.stat().st_size != asset['size_bytes'] or path.stat().st_size > 16 * 1024 * 1024:
            raise ValueError('Image size mismatch')
        data = path.read_bytes()
        if hashlib.sha256(data).hexdigest() != asset['sha256']:
            raise ValueError('Image hash mismatch')
        assets[asset['id']] = {'mime': asset['mime'], 'data': base64.b64encode(data).decode()}
    libraries = bundle.get('libraries', [])
    files = {}
    for card in libraries:
        if not re.fullmatch('[a-z][a-z0-9-]{0,39}', card['id']):
            raise ValueError('Invalid library name')
        filename = 'assets/vendor/canvas/' + card['id'] + '.js'
        data = (ROOT / filename).read_bytes()
        if card['path'] != filename or base64.b64encode(hashlib.sha256(data).digest()).decode() != card['sha256']:
            raise ValueError('Library lock mismatch')
        files[filename] = data
    states = []
    count = 0
    follow_up = set()
    with sync_playwright() as pw:
        options = {'headless': True, 'chromium_sandbox': True}
        if os.environ.get('CHROMIUM_BIN'):
            options['executable_path'] = os.environ['CHROMIUM_BIN']
        browser = pw.chromium.launch(**options)
        for width in (375, 1440):
            context = browser.new_context(viewport={'width': width, 'height': 900}, has_touch=width == 375,
                                          service_workers='block', accept_downloads=False)
            context.set_default_timeout(15000)
            page = context.new_page()
            context.route('**/*', lambda route: route.abort())
            page.route('https://canvas.invalid/', lambda route: route.fulfill(
                content_type='text/html', body='<!doctype html><html><body></body></html>'))
            page.route('https://canvas.invalid/api/canvas-libraries.php', lambda route: route.fulfill(
                json={'ok': True, 'libraries': libraries}))
            for filename, data in files.items():
                page.route('https://canvas.invalid/' + filename,
                           lambda route, data=data: route.fulfill(content_type='application/javascript', body=data))
            page.goto('https://canvas.invalid/')
            context.set_offline(True)
            context.route_web_socket('**/*', lambda socket: socket.close())
            for code in scripts.values():
                page.add_script_tag(content=code.decode())
            page.evaluate("""({scene,assets}) => {
                window.result=null;
                SFCanvasSceneTester.test(scene,{getOwner:()=>'offline-review',canUse:()=>true,
                    loadCatalog:async()=>({tracks:[],releases:[]}),getState:()=>({playing:false,volume:0}),onSceneImage:async id=>{
                        const asset=assets[id];if(!asset)throw Error('Missing verified asset');
                        return new Blob([Uint8Array.from(atob(asset.data), c=>c.charCodeAt(0))],{type:asset.mime});
                    }}).then(r=>{
                    const offlineOnly=r.errors.length>0&&r.errors.every(e=>e.code==='audio_getAudio')&&
                        r.checks.filter(c=>c.status==='failed').every(c=>c.id==='runtime');
                    const issues=[...r.errors,...r.manual,...r.warnings].map(e=>e.code).filter(x=>/^[a-zA-Z0-9_]{1,64}$/.test(x));
                    window.result={issues,offlineOnly,state:r.state,complete:r.observed?.verification_complete===true,
                        checks:r.checks.length,failed:r.checks.some(c=>c.status==='failed')||r.errors.length>0,
                        manual:r.manual.some(m=>!['later_behavior','interactive_controls'].includes(m.code))}
                }).catch(()=>{window.result={state:'failed',failed:true,checks:0}});
            }""", {'scene': bundle['scene'], 'assets': assets})
            page.wait_for_function('window.result !== null', timeout=25000)
            result = page.evaluate('window.result')
            count += result['checks']
            follow_up.update(result.get('issues', []))
            states.append('manual' if result.get('offlineOnly') else 'failed' if result['failed'] else 'passed' if result['complete'] and
                          result['state'] == 'passed' and result['checks'] and not result['manual'] else 'manual')
            context.close()
        browser.close()
    outcome = 'failed' if 'failed' in states else 'manual' if 'manual' in states else 'passed'
    payload = json.dumps({'subject': hashlib.sha256(raw).hexdigest(), 'outcome': outcome, 'checks': count,
                          'follow_up': sorted(follow_up)[:24], 'tested_at': datetime.now(timezone.utc).isoformat()}, separators=(',', ':'))
    sig = subprocess.run(['openssl', 'dgst', '-sha256', '-sign', str(args.key)], input=payload.encode(),
                         capture_output=True, check=True).stdout
    args.output.write_text(json.dumps({'payload': payload, 'signature': base64.b64encode(sig).decode()}))
    print(f'{outcome}: {count} checks across 375px and 1440px Chromium')


if __name__ == '__main__':
    main()
