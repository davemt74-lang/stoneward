# Live Streaming · Phase 1

Live Streaming is an on-demand music homepage for one artist. Open **Administration → Settings → Public Site**, choose **Live Streaming** in **Public landing page template** and save. The selection works independently of the legacy single-artist plugin checkbox. It affects Home, Music, Search, Releases and song / release links. Other pages keep their existing entry points.

## Access

- **Guest song previews** starts off. With it off, the public library plays in full. With it on, guests hear the first 60 seconds of published local MP3 and WAV songs. Shorter songs keep their actual duration. Enabling the switch applies the limit to those public songs across the site's shared media routes while this template is active.
- The player pauses at the preview boundary even with repeat on. Signing in or creating a free account loads the authorized full recording and seeks to 1:00 before continuing. A browser may still require a Play tap. No subscription, token balance or AI request is required to listen.
- VP3-only streams and other external recordings have no locally enforceable excerpt. With previews on, they require sign-in. Unrecognized encodings do not fall back to the full track. No private master is used to fill a missing public recording.
- Keep the supplied Apache .htaccess file. It sends legacy audio under assets and uploads through the public file controller. Equivalent routing is required on hosts that ignore .htaccess. Direct CDN copies and files downloaded before the change cannot be recalled. Toggle changes take effect on a fresh page and media request.
- Liked songs and custom playlists are saved in the current browser, separately for the guest and each listener. Approved artist playlists are read-only. No cross-device sync, chat or ORB in this release.

## Release checks

Run `python3 tests/live-streaming.py` with PHP 8.3+, SQLite, FFmpeg and Playwright Chromium. Set `SF_WEBKIT=1` to include WebKit. The fixture uses a temporary database, local silent recordings and a logged email outbox. Run the same checks on a clean unpacked ZIP with `SF_STREAM_ROOT` pointing to the unpacked root.

1. Confirm the template and preview switch persist, and both older templates remain available.
2. Check public catalog and release visibility, track order, artwork and search.
3. Create, edit and reopen a browser playlist. Confirm the audio keeps playing.
4. Scroll desktop and phone pages and use the pinned footer.
5. Exercise queue, shuffle, repeat and system controls on one audio element.
6. Confirm the MP3 and WAV excerpts, including partial and suffix requests, contain only the beginning of the recording.
7. Check the sign-in prompt at the limit and resume position after signing in.
8. Verify free registration, full account access and removal of the full source on logout.
9. Play past one minute as a guest with limits off. Verify the page makes no chat or billing calls.
10. Verify the deployment manifest, included runtime assets and host-data exclusions.

The package uses existing site metadata. No new schema migration is required. To switch back, select the prior homepage template and save. Keep a backup of the previous release and site data. For physical iPhone acceptance, check lock-screen transport and uninterrupted long-track listening on the deployed host with previews off and on.
