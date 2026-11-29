# Canvas HTML attribute recovery

## Reported failure

`LET'S BUILD` can reach the Coding Agent successfully and still fail before a
candidate is saved. The reported error is:

> The Coding Agent returned a design Stonefellow could not display. HTML line 1,
> column 94. Use at most one double-quoted class attribute with letters, digits,
> spaces, underscores or hyphens.

The saved canvas format permits semantic HTML and an optional `class` attribute.
An otherwise ordinary opening tag containing `id`, `style`, `data-*`, or ARIA
attributes does not fit that format. Duplicate classes and unsupported class
characters can trigger the same failure. The reported column identifies the
opening tag; it does not identify which individual attribute was invalid.

The original generation instructions described a supported class attribute
without explicitly saying it was the only static HTML attribute. A retry saw
the approved brief and a failure description, but not the rejected tag. A
line/column diagnostic cannot identify that tag to a model that never received
the source.

## Recovery behavior

- State the static HTML attribute contract explicitly in the initial prompt.
- Preserve the existing validator, sandbox, saved-code grammar, and single-retry
  limit.
- When an invalid opening tag is found, provide a bounded `validation_feedback`
  object in the retry's user-message JSON. It is rejected source data, not a new
  design instruction.
- Extract the tag from the same normalized HTML used for validation. Comments
  and harmless class formatting must not move the feedback to a different tag.
- Keep the approved brief, source selection, permissions, and previous canvas
  unchanged. Necessary DOM attributes and native controls can be authored in
  JavaScript, with matching selectors; static styling belongs in the CSS field.
- Fund the extra input allowance without reducing the original output budget.
  If that allowance is unavailable, retain the existing bounded retry behavior.
- Keep the rejected tag out of public error payloads, stream diagnostics,
  application logs, saved canvas history, and successful response metadata.
- Continue charging only for a successfully saved result. Repeated rejection
  preserves the prior canvas and releases the failed build's token hold.

## Regression coverage

The scene-generation and HTTP fixtures exercise a provider that keeps returning
the same unsupported attributes until the retry receives the actual rejected
tag. They check the repaired source, approved-input preservation, one retry,
one accepted charge, failed-repair recovery, and diagnostic privacy.

The shared model-result helper is also used by the PWA splash editor. Its
existing callers retain their default behavior unless they explicitly enable
and fund the additional repair context.

Relevant verification commands:

```sh
php tests/section91b23a-agent-scene.php
python3 tests/section91b23a-agent-scene-http.py
php tests/agent-scene-javascript.php
php tests/agent-scene-stream.php
php tests/pwa-splash-code.php
node --test tests/section91b23a-listening-room-commands.cjs
```

## Deployment source compatibility

GitHub `main` at `a15a0505627a18e0ead2310c9ac3915b044711d6` is v1.3.333.
The detailed diagnostic above also appears in previously delivered v1.3.341 and
v1.3.344 archives whose source commits are not reachable from the current remote
branches. Those packages contain additional application changes and must not
be replaced wholesale with the older main build to apply this fix.

The following files are byte-identical in the two inspected packages:

| File | SHA-256 before this repair |
| --- | --- |
| `api/agent-scene-core.php` | `6dd6300f89fc8c9313b3ea0d6da1b08f2a30ad2c6d671da1381d2d9ab2d37e84` |
| `api/agent-scene-validation.php` | `ea76e18795ba4254f40d4e6fd37bceb6980bb20adfad6086f84642308444b190` |
| `api/agent-scene-stream.php` | `85ed0980054c973ea4d3b501f6bff1ed5bb3cc0699ea2a73d264bdf96fdfa9cb` |
| `api/agent-scene.php` | `885f048890a95acec236ffa4de131b28f04b8d9aa6851bad001afbab2e7e5b0e` |

A compatibility package must apply only the focused core/helper changes to
that source, preserve its existing diagnostic and phase-budget behavior, and
state the expected original core hash. Do not substitute the main-branch core
file for the deployment-specific core.
