# Runway hero video

## Set up a private preview

1. Open **Admin → Agent & Knowledge → AI Providers → Runway ML**. Enter the Runway developer API key, enable the provider and save it. **Check connection** reads the organization's API balance. The key uses the existing encrypted provider store.
2. Leave **Streaming hero** on **Admin previews only**. Choose a preset voice, a daily limit and an overall credit budget. Save the hero settings before previewing.
3. Choose a published banner and scene. Select **Preview 5-second clip**. Confirm the estimate for new clips. A previously saved match opens without a new charge.
4. Review the clip and **Play with voice**. The player uses synthetic narration. It does not clone the artist's voice. The script also appears as a caption.
5. Set **Streaming hero** to **Reuse saved clips only** to make matching saved clips public. Choose **Reuse or generate automatically** to also allow new renders for eligible signed-in listeners. Save, then reload the streaming homepage. Review which images are published before enabling automatic generation.

## How it works

Use **Open stage** and **Close stage** on desktop or mobile. On desktop the first downward wheel or trackpad gesture from the top of Home also opens the stage. On mobile, scrolling never opens or closes it. With reduced motion, expansion and playback are manual. A new clip plays muted once. The song keeps playing independently. No paid requests are made just by loading the homepage.

The original published banner is the first frame. When no banners are active, the input is the built-in streaming sunset. Runway receives the public image and a short motion prompt, then a voice preset and script. Gen-4 Turbo is configured for a five-second widescreen shot. The video and voice tasks report progress separately. The meter uses reported progress with 75% allocated to video, then narration and saving. Queue times vary.

Mood and genre tags are scored locally. When listening history and personalization are both on, current playback, recent listens, favorites and the last album or song page can affect that score. Each broad scene has a motion direction and a short narration. The provider receives no account details, track IDs, listening logs or page URLs. Only listeners with recorded activity or eligible favorites can trigger an automatic render. Guests can watch existing matches. A published image, a matching scene and the selected voice can be reused across accounts.

## Spending and maintenance

The initial budget reserves 26 estimated credits per new render, with a default of two new renders per UTC day and 1,000 credits total. These limits include Admin previews. Reservations count attempted jobs, even on failure or removal. They do not reconcile with Runway billing or reset when the API key changes. Check the actual Runway API balance before increasing the total. No automatic resubmission occurs after an uncertain paid request. Check Runway before removing a failed job. Removing local media does not cancel submitted work.

No database upgrade is required. PHP cURL handles HTTPS. For best results use a JPEG, PNG or WebP under 3.7 MB. Larger files require GD and must fit the encoded upload limit after resizing. Protect the existing storage directory from direct web access. Back up the private cache and its budget index together under `storage/runway`. If FFmpeg and subprocesses are available, the server combines video and speech. Other hosts keep a paired video and narration file.

The open stage or Admin preview advances a task while it is visible. Closing the page can pause retrieval. Reopen the same scene or select **Resume** in Admin to continue before the remote output expires. For unattended recovery, the optional CLI command `php api/runway-worker.php` can be run from the site root by an existing maintenance scheduler. Each pass checks up to eight due tasks. It can finish the reserved voiceover and cache results. It never selects a new scene or creates a new reservation.

For a local offline test, run `python3 tests/runway-hero.py` with the same PHP and Playwright dependencies as the streaming tests. The disposable test installation intercepts provider traffic and uses silent fixtures.
