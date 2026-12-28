# Canvas HTML attribute repair

When a custom Canvas build returns `invalid_scene_output` with reason
`invalid_markup`, check the static HTML first. Each allowed opening tag may
have one optional double-quoted `class` value of 1–160 ASCII letters, digits,
spaces, underscores or hyphens. Omit empty classes. For example, replace
`<div id="launch" style="color:teal">` with `<div class="launch">` and put
`.launch { color: teal }` in `css`. Set any required IDs, data or accessibility
attributes in `js` and keep selectors and event handlers consistent.

## What the Coding Agent receives

[The validator](../api/agent-scene-core.php) checks normalized, trimmed HTML.
If its first failure is an invalid attribute on an allowed opening tag, it
passes that tag and its offset directly to the [repair helper](../api/agent-scene-repair.php).
An earlier failure such as invalid CSS or mismatched closing tags produces
no attribute feedback.

The model gets at most one retry per generation call. When the budget permits,
the retry adds `validation_feedback` as untrusted data in the user JSON.
The one-based line and column locate the opening tag in normalized HTML.
The UTF-8 excerpt is limited to 1,024 bytes, with a `truncated` flag. The
entire JSON addition fits within 1,536 bytes. The approved brief and resource
permissions stay unchanged. When the extra input cannot be funded, the
ordinary retry can still run without reducing output or image allowances.

## Privacy and recovery

The signed-in builder can receive draft source in streaming deltas before
validation. Retry notices, error responses, logs and saved history omit the
feedback object. For support, record the request ID and reason instead of
copying the source.

Repeated rejection releases the coding hold, preserves the previous canvas
and adds no charge or history entry. A successful repair saves and charges
once. Managed candidates still follow the [testing and approval workflow](canvas-build-workflow.md).

## Regression checks

Run from the repository root with PHP CLI, PDO SQLite, Python 3 and Node.
The HTTP fixture uses local accounts and simulated provider responses.

```sh
php tests/section91b23a-agent-scene.php
python3 tests/section91b23a-agent-scene-http.py
php tests/agent-scene-javascript.php
php tests/agent-scene-stream.php
php tests/pwa-splash-code.php
node --test tests/section91b23a-listening-room-commands.cjs
```
