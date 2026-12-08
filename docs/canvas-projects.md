# Canvas ideas and project approval

The user menu places **Canvas ideas** and **Auto-approve agent projects** beside the Coding Model selector. Both preferences are saved per account. Ideas default on; auto-approval defaults off. **Suggest a canvas** requests one fresh concept using the account’s own recent canvas history and published artist context. There is no paid planning on page load or a timer.

By default, a new canvas or revision presents a short concept in chat before code or image generation. **Approve project** starts that exact project; **Revise** prepares a replacement for review, and **Cancel** ends the proposal. `/approve` and `/cancel-project` act on the current review. Turning off ideas stops idea suggestions and makes user-directed planning use the submitted brief without a model call; it does not turn off project approval. Turning on auto-approval allows the account’s future proposals to proceed directly. Turning it off revokes unconsumed automatic approvals.

Planning uses the selected enabled coding model and the existing Active Tokens reservation and settlement system. Idempotent planning request IDs reuse an in-progress or completed result without another charge. Code and image generation retain their own existing accounting after approval. Existing deliberate image-edit and saved-image replacement confirmations remain independent.

New canvases save the actual submitted `design_brief`. Earlier canvases without one supply their real saved code and metadata as reference material; the agent never invents an original prompt. An idea may reinterpret, integrate or combine owned source canvases, or propose a new experience. The model selects from the supplied history; there are no required visual templates or generated widgets. The planning context has a byte budget and uses up to twelve recent owned canvases. Build context reloads and validates all selected owned sources, with explicit truncation metadata when code exceeds its context budget.

`api/canvas-projects.php` requires authentication and CSRF for writes. GET returns private preferences and pending proposals. POST supports `preferences`, `propose`, `suggest`, `approve` and `cancel`. Responses expose the reviewed build snapshot as `proposal.project`. Account changes abort client requests and remove private proposal cards. Privacy exports include proposals and settings; history clearing invalidates pending work and account closure removes it.

The public UI sends code builds with `project_managed: true` and `proposal_id`. The server verifies ownership, current approval and the exact brief, model, music/image inputs, source canvases and song context before paid execution. The first build request binds its request ID, allowing safe replay but preventing a second build from the same approval. A changed scope requires a new proposal. Legacy direct API callers remain compatible; their explicit execution requests retain their existing behavior.

Validation: `tests/canvas-projects.php`, `tests/canvas-project-ideas.php`, `tests/canvas-project-privacy.php`, `tests/canvas-projects-http.py` and `tests/canvas-projects-browser.py` cover approval, snapshots, settings, owner separation, token idempotency, privacy resets and the mobile/desktop chat controls.

## My Canvas Projects

Open **My Canvas Projects** from the user menu or enter `/projects` in chat. Saved versions and approval queues have independent search and pagination. Build activity can reopen the original review using the saved request. Planning shows interrupted requests, their last update and a Recover project action after 15 minutes without progress. Recovery closes an abandoned attempt and releases any linked hold atomically; starting another planning request is an explicit user action.

Open Version details to follow parent and child revisions, compare their saved inputs, restore a copy, preview a submitted version without personal grants, or withdraw a submission. Private deletion and public withdrawal are independent. A committed private remix belongs to its owner. Copy project report includes recorded usage, aggregate resource counts and the last workflow step. Full source and private prompts are excluded.

In the editor, type an `/edit` instruction and tap **Save edit draft**. Open **My Canvas Projects → Resume draft** on either device to restore that exact text. Saving and reopening use zero Active Tokens. **Send** uses the account’s usual project approval and planning settings.

Typing a Canvas edit also saves a pending copy on this device immediately and syncs it after a short pause. **Saved on this device** means the server has yet to confirm. **Edit draft saved** confirms that the draft is available on your other devices. An interrupted tab can recover pending edits in the installed offline shell and reconnect automatically. Signing out removes pending local copies for that account.

Each saved version keeps its own private draft. If a newer version exists, **Continue on original** keeps the original parent. **Copy draft to latest** leaves the original in place. When devices save different text from the same starting revision, both copies remain available for review. **Keep this text** selects the version to continue with.

## Independent publication review

Admin → Canvas Gallery offers **Download verification input** for the exact submission. On a separate nonprivileged review machine, check out the deployed revision, install Python Playwright, Chromium and OpenSSL, and run:

```sh
python -m playwright install chromium
openssl genpkey -algorithm RSA -pkeyopt rsa_keygen_bits:3072 -out verifier-private.pem
openssl pkey -in verifier-private.pem -pubout -out canvas-verifier-public.pem
python scripts/verify-canvas-publication.py submission.json --key verifier-private.pem --output result.json
```

Generate the key pair once. Keep the private key on the review machine. Configure `STONEWARD_CANVAS_VERIFIER_PUBLIC_KEY` on the PHP host with the path to the public PEM file, or install that public file as `config/canvas-verifier-public.pem`. In Admin, select the signed output under **Import signed verification report**. The public key enables the approval gate. With it configured, Admin approval requires evidence for the current snapshot and renderer policy. A failed or missing check blocks approval. A signed manual outcome requires the reviewer to check the listed items and record their findings before publishing. Without a configured verifier, existing manual moderation continues and shows the missing result.

For submissions with images, download each verifier image beside the input JSON, retaining its suggested filename. The runner verifies those bytes and resolves reviewed library locks from the local checkout. The runner verifies the local renderer files against the export and observes startup at phone and desktop widths in separate, offline Chromium contexts. The signature covers the input digest, timestamp, result and check count. Source changes, a renderer update, policy changes and key rotation invalidate earlier evidence. Check playback, live resources and interactive behavior separately in moderation. A worker without the required Chromium sandbox fails before signing.

The Projects tab groups versions by their saved edit lineage. Selecting another canvas as source material leaves it in its own project. Continue editing opens the saved version with the edit composer ready. The project remembers a version selected with Edit this version. A newer saved revision becomes the default. An outstanding build review or approval takes priority and opens the original request. Opening an approval leaves it pending until the owner acts.

Use Version history to edit an earlier branch or name a checkpoint. A checkpoint labels an existing private version without making a copy or spending tokens. Search for the name in Projects, or open Named checkpoints on its card. Version details supports renaming, removing the label, comparing related revisions and restoring a separate copy.

Use **Organize project** on a project card to rename, pin, or archive it. Archived projects keep their versions, checkpoints, drafts, and approvals. Open **Archived → Return to projects** to bring the card back.

**Test playback** opens the most recent music version in the project. Choose a song, check its stream, replay it, or play the selection as a playlist. The panel reports the published duration, observed position, and recent completion and playlist advancement events. Copy playback report keeps the diagnostic tied to the selected song.

Open **Version details → Copy checkpoint review link** on a named checkpoint. Anyone with the link can preview the version and send timestamped comments. Comments stay with their original version and appear under **Checkpoint feedback** on the project card. Closing the link ends guest access and preserves feedback. The isolated preview has no owner account data. Space EQ reviewers see a still view of the saved scene and can listen to the selected music.

Use **Checkpoint feedback → Version details → Create edit draft** to turn a comment into a private edit. Choose the checkpoint or the latest saved version, review the combined instruction, then save it. Saving keeps the comment open and uses zero Active Tokens. After reviewing a newer result of that edit, choose **Review result → Mark resolved in this version**. The original comment keeps its checkpoint, song and timestamp. Open feedback counts refresh on visible project cards and when you return to the page.
