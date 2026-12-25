# Live Streaming · Phase 3

Live Streaming is an on-demand music homepage for one artist. Open **Administration → Settings → Public Site**, choose **Live Streaming** in **Public landing page template** and save. The selection works independently of the legacy single-artist plugin checkbox. It affects Home, Music, Search, Releases and song / release links. Other pages keep their existing entry points.

## Access

- **Guest song previews** starts off. With it off, the public library plays in full. With it on, guests hear the first 60 seconds of published local MP3 and WAV songs. Shorter songs keep their actual duration. Enabling the switch applies the limit to those public songs across the site's shared media routes while this template is active.
- The player pauses at the preview boundary even with repeat on. Signing in or creating a free account loads the authorized full recording and seeks to 1:00 before continuing. A browser may still require a Play tap. No subscription, token balance or AI request is required to listen.
- VP3-only streams and other external recordings have no locally enforceable excerpt. With previews on, they require sign-in. Unrecognized encodings do not fall back to the full track. No private master is used to fill a missing public recording.
- Keep the supplied Apache .htaccess file. It sends legacy audio under assets and uploads through the public file controller. Equivalent routing is required on hosts that ignore .htaccess. Direct CDN copies and files downloaded before the change cannot be recalled. Toggle changes take effect on a fresh page and media request.
- Guests keep favorites and playlists on their device. Signed-in listeners use their existing Stonefellow account. The streaming page contains no agent or chat controls.

## Expandable hero

On phones and tablets, tap **Open stage** beside Play or Preview to expand the banner and zoom out. Tap **Close stage** to return to the compact view. Scrolling leaves the stage as you set it. On small phones the plus button adds the song to a playlist.

On desktop at 971 CSS pixels and wider, the first downward wheel or trackpad gesture at the top of Home opens the stage in place. Scroll again to browse the catalog. Returning to the top closes the stage. Selecting **Open stage** or **Close stage** overrides automatic expansion until you revisit Home. Reduced motion keeps the manual controls and skips the animation and automatic opening.

In **Admin → Settings → Streaming banners**, choose a wide photo with the full subject on the right and space for text on the left. A roughly 2.4:1 frame works well. Set **Vertical crop** near the top if the artist's head is high in the image. By default the stage reveals more of that same image. If you enable [Runway video](runway-hero.md), the expanded stage also supports clips on desktop and mobile. Opening or closing the stage leaves music playback alone.

**Admin → Agent & Knowledge → AI Providers → Runway ML** stores an encrypted video API key. A blank key preserves the existing credential. Use **Remove stored key** to clear it. Saving does not verify the key with Runway or generate video.

## Announce a release

1. In **Admin → Music & Media → Releases**, choose **New release** or open a release. Enter its title, type and date. Choose **Scheduled** and enable **Show a public countdown**. The default time zone is America/Phoenix. The public page shows each visitor their local release time.
2. Set the time, artist name and message. Upload the cover and a profile image. The regular release cover is the fallback. Only upload promotional images intended for the public.
3. Use **Add song** for each title. Leave **Title only** selected or choose a listening file from Media Library or upload an MP3 or PCM WAV. Confirm the preview rights and save. The preview endpoint limits everyone to the first 60 seconds, including signed-in fans. Use a separate listening file for a protected master. Keep each original private.
4. Open **Open countdown** and copy the URL or use **Share**. Release interest appears in the existing CRM contact activity after an explicit newsletter opt-in. The site uses the configured newsletter welcome and unsubscribe flow. This does not schedule a release-day campaign.
5. At zero the page waits for publication. Add the public songs to the release track order, verify the release and choose **Publish** when ready. The same link then opens the published collection. Disabling the announcement, changing state or hiding the release revokes new requests for the clips. Previously received audio cannot be recalled.

To feature music on the homepage, expand **Live Streaming · Featured song and album** in Releases. Choose published music or select **Automatic**. Pins do not change publication status or listening order in the album.

## Listening and sharing

- **Favorites** holds songs and releases. Signed-in playlists start private. Use **Make public**, confirm and then choose **Share**. **Make private** revokes access through the link. Approved artist playlists are read-only. Use a song’s options menu to share the song. Albums and upcoming releases have their own Share button.
- Changes sync when opening or returning to the library. If an earlier version saved music locally under the same signed-in account, **Import device library** copies those lists and likes. Guest saves stay separate. A conflicting playlist edit is rejected so an older screen cannot overwrite changes on another device.
- Recently played, Listening History and Continue listening read the existing history and progress records. With history enabled, resume is available after at least 10 seconds of playback position with at least 10 seconds remaining. Clearing history also removes saved positions. The footer and lock screen control the same audio element.
- **Performance Intelligence → Song & album listening** shows starts, resumes, finishes, skips and measured listening time for the selected date range. Albums roll up their current songs. Songs on multiple releases contribute to each. Countdown excerpts are separate from catalog listening.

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

The analytics update initializes its additive tables and columns on first use with the normal listening schema. The database account needs permission to create tables and indexes and add columns. No separate upgrade step is required. To switch back, select the prior homepage template and save. Keep a backup of the previous release and site data. For physical iPhone acceptance, check lock-screen transport and uninterrupted long-track listening on the deployed host with previews off and on.

## Music reports in Admin → Performance Intelligence

The four tabs use the existing listening ledger. Live updates fetch only the active report. The dashboard keeps the original history and conversion panels below the new reports.

- **Live listeners** refreshes every ten seconds. It shows site players reporting active playback within 30 seconds, grouped by song, player and optional profile country. The newest active play wins per account or guest session. Older or history-disabled plays without a session identifier are counted separately. The report collects no GPS coordinates or IP addresses.
- **Listening parties** uses the existing Jukebox host heartbeat, current request and playback state. Remote activity uses the current song, transport generation, revocation rules and player expiry. Approved phones can be controllers. These counts overlap and cannot measure people sharing a speaker.
- **Song retention** uses the chosen date range. Select a song, a metric and a segment to inspect the individual seconds. Reach counts a play once in each segment where audio was measured. Replays require actual overlap within that play. A forward seek is marked where it left, a rewind where it landed. Inactivity of 30 minutes before the end suggests an exit. Interruptions and unreported progress can affect that estimate. The guest preview boundary is separate. Older reports use position and measured seconds to estimate heard ranges and lack seek endpoints.
- **Release comparisons** uses the first 7, 30 or 90 calendar days in UTC for each published release. The selected release takes precedence, followed by the catalog's primary release or a unique membership. Ambiguous starts stay out of the comparison. Future or undated releases are omitted. Partial windows include the elapsed portion of the current day. Older starts can lack measured time. A zero means no retained events for that window.
- **Listening to purchase** uses the selected outcome date range. Credit goes to one song per outcome after at least ten measured seconds in one play before registration, checkout or invoice creation. A guest signup or guest order can match a play in the same browser session within 30 minutes. An account purchase can match its last qualifying listen or signup referral within seven days. History clearing removes the affected links. Counts show associations and cannot establish why a listener converted.
- Registration counts use ordinary listener accounts. Paid subscriptions use the first positive recurring Stripe invoice per subscription with live mode recorded by the signed webhook. Older invoices without that evidence, trials without payment and renewals receive no credit. Store payments require the existing live order verification. Full refunds are excluded and partial refunds reduce the amount. Currencies stay separate. An incomplete order archive is flagged.

Run `python3 tests/music-analytics.py` with the same dependencies as the streaming tests. The suite creates an isolated SQLite installation, silent audio fixtures and synthetic payment records.
