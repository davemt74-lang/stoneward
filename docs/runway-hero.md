# Runway hero video

## Produce and keep videos in DDD

Press **D** three times in Admin outside a text field or open **Video production** in the profile menu. The dashboard shows completed and in-progress Admin renders, a private catalog, actual Runway API credits, local reservations and a redacted activity log. **Connection** opens provider status and server checks.

- Choose **Save to catalog** on a completed sample or your own private test. **Auto-save** starts off. Turning it on keeps new samples you create and your own completed tests. Each Admin has a separate catalog. Listener deliveries are excluded.
- Saving keeps the reference image, video, narration, prompt and script, including the first name on personal tests, beyond the temporary test’s 24-hour lifetime. The private copy remains after you remove a test. It is never used as a public sample or another listener’s message.
- **Remix** lets you edit the title, motion prompt, voice and script. Confirming starts a separate five-second render from the same published banner. It reserves an estimated 26 credits and saves a new version on completion. The banner must still be published and unchanged. You can still play a saved copy after replacing the banner.
- Rename, archive and restore take effect without generation. Deleting a catalog entry permanently removes its private copy. Other versions and the original render cache are independent. Archiving keeps the files and does not reclaim space.

## Choose a voice or clone your own

1. In **Video production → Voiceover**, select one of Runway’s 49 ElevenLabs presets and choose **Use voice**. The site uses the saved Runway ML developer key. A personal ElevenLabs account library is separate.
2. To add your own voice, choose **Clone my voice**. Name the voice and choose a recording of only yourself speaking without music or background voices. Use 10 seconds to 5 minutes of clear speech. An MP3 under 3.7 MB is recommended. A lower PHP upload limit can apply. PCM WAV also works. M4A, AAC and FLAC require server support for ffprobe.
3. Preview the recording locally. Confirm consent and choose **Create voice** to send it to Runway. Charges for voice creation are outside Stoneward’s local render estimates. Stoneward discards the temporary recording. Runway hosts the resulting clone. Check your project before resubmitting after an interrupted request.
4. Wait for **Ready**, then preview it and choose it under **My voices**. **Use voice** changes the default for new samples, personal tests and eligible automatic listener messages. It leaves existing recordings unchanged. A remix can use a different ready voice for just one version.
5. To remove a clone, first select another default and wait for active renders to finish. **Remove** asks for confirmation before deletion from the Runway project. Existing video audio remains. Clones are managed by their creator and tied to the saved developer key. A key change hides prior clones. Select an available voice before rendering.

The current workflow combines Gen-4 Turbo video with Eleven Multilingual v2 voiceover. It does not animate lips to the script. See [Runway custom voices](https://docs.dev.runwayml.com/characters/custom-voice/).

## Test a personal message without playing a song

Open **Admin → Agent & Knowledge → AI Providers → Runway ML → Hero video**. You can leave **Streaming hero** on **Admin previews only**. Use the same Admin account you use for listening, with a first name in your display name and both listening history and personalization enabled.

1. Under **Personalized video test**, choose a song and a published hero banner. The first choice is the most recent playable song from your account's last 24 listening events. If none is available, the panel offers a published song and labels that choice. The test never adds listening events, alters playback progress or unlocks a listener's pending message.
2. Review the **Reference image** and select **Test personalized video** to see the banner description, **Video prompt** and **Voice script**. The panel shows the writer, voice, scene and available sources. When the writer finds a shared theme or a contrast, **Song connection** explains the link privately. Select a take to review its exact wording with your name. Switching takes saves your choice without another AI or Runway request. Your configured chat provider may charge for the initial analysis and writing.
3. For a fresh five-second video, enable the Runway ML key, save the voice and limits, then choose **Generate private video** and confirm. Stoneward checks the saved key and Runway API balance before reserving an estimated 26 credits. A failed balance check leaves the draft intact. Runway receives the selected image, the reviewed camera prompt and the spoken line with your first name. Changing the saved voice or banner before confirmation requires a new draft.
4. Follow video and voice progress, then choose **Play with voice**. Returning to the same Admin page resumes a confirmed test. Replay is free of additional generation charges. **Remove test** deletes the temporary test copy. Saved catalog versions remain available. Submitted work can still incur charges.

Only the Admin account that made the test can review its script and media. Each account can keep one test at a time. Drafting again replaces a draft. Remove a started test before making another one. Tests expire after 24 hours and are cleaned up on a subsequent cache update. They stay out of public samples, reusable silent shots and the background worker.

## How the artist’s message is written

At the halfway trigger or during an Admin test, the writer looks for a reason to talk about the music. A shared image can become a question. A published song story can supply a recording detail. A related title can suggest a next listen without changing the playback queue. The writer is instructed to avoid guesses about a listener’s personal life.

- With history and personalization enabled, Stoneward checks up to 24 recent events on the signed-in account. It looks for other songs marked complete or paused at 30 seconds or later. A start alone does not qualify for lyric comparison.
- The writing provider can receive public lyrics for the selected song and excerpts from up to three other distinct, playable songs. Stoneward uses the published Songbook or approved timed lyrics for the current recording. The selected song is limited to 4,000 characters and each comparison to 1,500. Long texts include opening, middle and closing passages. Excerpts are sent without play order, account names, track IDs or timestamps. Published lyric text may identify the song.
- The writing brief can include a short published story about this song and a playable recommendation from the same release or with a shared genre or mood. Missing lyrics or stories do not block a message. Removing a history entry or withdrawing a publication affects future drafts.
- One writing response can supply up to three short takes. Stoneward checks each one for length, formatting and repeated lyric fragments. A bad camera direction does not discard a usable line. The voice keeps the listener’s first name and fits a total of 50 characters. Automatic playback favors a fresh line when it can choose among multiple takes and the same listener recently finished a song with one of them.
- Only the chosen line goes to speech synthesis. The source lyrics, story and private explanation stay out of the Runway request and DDD report. DDD records the types of sources used and the reason a draft failed validation. A confirmed test cannot silently switch to a different take from another tab.

## Diagnose a failed generation

In Admin, press **D** three times outside a text field. You can also select **Video production** in your profile menu or the Runway ML panel. Press **Esc** or **Close** to return. The full-page view shows recent jobs, the latest error, HTTP status and timing when available, local budget reservations and server checks. Open **Connection** for provider and server details. Live refresh reads local activity every five seconds. With a saved and enabled key, opening DDD also checks the Runway API balance if the last reading is missing or stale. This never starts a render.

1. Save and enable your [Runway developer key](https://docs.dev.runwayml.com/). A complete key starts with `key_` followed by 128 lowercase hexadecimal characters. Invalid pastes are rejected before replacing the stored key.
2. Select **Connection → Check connection** to read the API credit balance without creating a video. For HTTP 401, verify that the developer key is active and belongs to the intended organization. For HTTP 403, check project access and request history. A non-JSON denial may come from a gateway or firewall. A successful balance check verifies access to the organization endpoint only.
3. Use **Errors and warnings** or **Errors only** to find the failed step. Use the short code to match a render with its events. Review Runway request history before resubmitting a timed-out render.
4. **Copy report** copies up to 120 local events from the past 24 hours, job summaries, the balance reading and configuration checks. The report excludes account names, secret keys, images, prompts and scripts. Diagnostics cannot recover HTTP codes from before v1.3.364.

## How the banner guides the prompt

The preview serves the same verified image bytes used for analysis and video generation, including resizing when needed. Opening the panel or changing a selection makes no paid request. On a new personalized draft, an enabled OpenAI or Anthropic vision model can describe the banner before the writer chooses a camera movement. The image request carries no listener details. Stoneward saves the description by image content for reuse across accounts. A changed image needs its own description. If vision is unavailable, writing continues from the listening context. If the writer is also unavailable, Stoneward writes locally.

## Set up a public sample

1. Open **Admin → Agent & Knowledge → AI Providers → Runway ML**. Enter the Runway developer API key, enable the provider and save it. **Check connection** reads the organization's API balance. The key uses the existing encrypted provider store.
2. Leave **Streaming hero** on **Admin previews only**. Choose a ready voice, a daily limit and an overall credit budget. Save the hero settings before previewing.
3. Choose a published banner and scene. Select **Preview 5-second clip**. Confirm the estimate for new clips. A previously saved match opens without a new charge.
4. Review the clip and **Play with voice**. The player uses the selected synthetic voice. The script also appears as a caption.
5. Set **Streaming hero** to **Reuse saved clips only** to make matching saved clips public. Choose **Personal messages after songs** to enable automatic private renders for eligible signed-in listeners. Set **New shots per scene before reuse** to control how many new shots to make for each image and scene. Save, then reload the streaming homepage. Review which images are published before enabling automatic generation.

## How it works

Use **Open stage** and **Close stage** on desktop or mobile. On desktop the first downward wheel or trackpad gesture from the top of Home also opens the stage. On mobile, scrolling never opens or closes it. With reduced motion, expansion and playback are manual. A new clip plays muted once. Opening the stage looks up saved public samples and never starts a paid render. The song keeps playing independently. No paid requests are made just by loading the homepage.

## Personal messages after songs

This mode uses a full signed-in listen with both listening history and personalization enabled. The server checks the playback record and the signed-in session. Seeking past the middle cannot substitute for time listened. Skips, previews, anonymous plays and early exits never receive a private message.

1. Around halfway through a song, the player reports listening progress. Once the server sees the midpoint and at least 45% of the duration in measured listening time, it can reserve one job for that play. Progress appears above the player.
2. Stoneward selects a scene from public mood and genre tags, recent listening, favorites and the last song or album page. Along with the published sources described above, the writing model receives the song and album, scene, favorites and replay signals, recent activity count, account locale and local time of day. It receives no listener name, account ID, email, exact location, raw history or page URL.
3. The existing chat provider in **AI Providers** writes a new camera or lighting direction and short voice line. Select OpenAI as the preferred provider to use ChatGPT. When the model is unavailable or produces unusable output, Stoneward composes a short message locally from the song and context.
4. The current published image is the reference. The built-in sunset is used when no banners are published. Gen-4 Turbo renders five seconds. After three matching shots by default, Stoneward can reuse a silent visual from the same scene and image. Only the visual can cross accounts. The writing step and voiceover remain personal.
5. Stoneward adds the first part of the account display name to the spoken line. Runway receives that line for speech synthesis. Accounts without a usable name, including email-only names, are skipped. The private voice file stays separate from the reusable video.
6. The server releases the caption and media only to the original signed-in playback session after natural completion, with at least 90% measured listening time and a position within two seconds of the end. A slow render appears when ready. The next song continues normally. A message appears in the open stage or above the player. **Play with voice** is optional. **Dismiss** closes the message.

The public Admin preview library contains only shared clips. Private deliveries expire after 24 hours. Expired voice files and job entries are removed on a subsequent cache update. Account or session changes and disabling personalization or history prevent private playback.

## Reading the balances in DDD

**Runway API balance** shows the organization's credit balance and the time Runway reported it. The app reuses a reading for up to one minute and marks it stale when a paid submission is accepted or a render ends. While DDD is live, it can check again as rendering progresses. **Last known** means the reading may be out of date. **Unavailable** means there is no usable reading for this key. **Check connection** always requests a fresh reading. Replacing the key hides the previous reading.

**Stoneward budget** shows the remaining local allowance. The default limits are two renders per UTC day and 1,000 credits in total, including Admin previews. A fresh video and voice reserve an estimated 26 credits. A new voice on a reused shot reserves one. The configured writing provider bills separately. These limits persist across key changes. Actual charges can differ from local estimates.

| Outcome | Local accounting |
| --- | --- |
| Runway rejects a new video submission before acceptance | Release 26 credits and return the slot if it is still the original UTC day. |
| Runway accepts the video and rejects the speech submission | Release one credit. Keep 25 and the daily slot for the video. |
| Runway rejects speech for a reused shot | Release its single credit and same-day slot. |
| A request times out, returns a server error or lacks a usable task ID | Keep the reservation. Check Runway request history before trying again. |
| A status check fails after acceptance, or saved media is deleted | Keep the reservation. Neither action proves that the provider rejected the submission. |

### Reviewing older attempts

The first upgrade from an older build recognizes documented submission rejections on saved jobs without an accepted task ID. A retained task ID protects a failed status check from being treated as a rejected submission. Stoneward applies each release once.

An older deleted job may have left a reservation without a matching record. If **Review reservation** appears, check Runway request history first. Use **Confirm rejected request** only for a deleted full video request that was refused before acceptance. Each confirmation releases 26 credits from the remaining unmatched amount. The same correction cannot be applied twice from an outdated screen. The app returns a daily slot only when it can attribute one to the current UTC day. Removing more jobs cannot add to this allowance. A local correction never issues a provider refund or changes the Runway balance.

## Maintenance

A skip after the halfway trigger can still incur costs. Check the Runway API balance before increasing the total. No automatic resubmission occurs after an uncertain paid request. Removing local media does not cancel submitted work.

No database upgrade is required. PHP cURL handles HTTPS. For best results use a JPEG, PNG or WebP under 3.7 MB. Larger files require GD and must fit the encoded upload limit after resizing. Protect the existing storage directory from direct web access. Back up the private cache and its budget index together under `storage/runway`. Admin previews can combine video and speech with FFmpeg. Personal messages always keep speech separate.

The player follows an in-progress message across the streaming pages. Admin previews follow their own task. Closing the page can pause retrieval. Reopen the same scene or select **Resume** in Admin to continue before the remote output expires. For unattended recovery, the optional CLI command `php api/runway-worker.php` can be run from the site root by an existing maintenance scheduler. Each pass checks up to eight due tasks. It can finish the reserved voiceover and cache results. It never selects a new scene or creates a new reservation.

For local offline coverage, run the `tests/runway-*.py` scripts with Python 3 and the same PHP and Playwright dependencies as the streaming tests. The disposable test installation intercepts provider traffic and uses silent fixtures.
