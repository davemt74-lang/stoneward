# Check a song transcription

In **Admin → Catalog**, open the song, find **Lyrics** and select **Transcribe lyrics**. This reads the original language from the published MP3 or PCM WAV listening copy. To translate the words into another language, use the separate language editor after checking the original.

A finished scan reopens its cached results for the same audio. Starting a first scan, resuming an unfinished one, or confirming a rescan can use the configured OpenAI allowance. These actions do not use Runway credits.

## When words are missing

1. Select **Transcribe lyrics** to reopen a completed scan. The progress meter counts processed audio. The review separately counts sections with recognized words. A completed request can contain no text. Sections averaging fewer than 15 words per minute over at least eight seconds get a review flag. Instrumental breaks and languages without spaces can also trigger this flag.
2. Select **Listen** next to a timestamp to hear that part of the published recording. Check that it contains the vocals you expect. **Preview vocal focus** plays up to ten seconds from the middle through the local filter for free. Select **Listen** again to return to the original mix. Each row identifies the mix and any language hint used for that request.
3. Set **Language sung** to the performance language if you know it. Keep automatic detection for multilingual songs. Choose **Vocal focus** to attenuate bass, emphasize consonants and control peaks. Choose **Original mix** to bypass filtering, particularly if the vocals are panned hard left or right. Settings affect upcoming requests. Reopening a completed scan does not send audio again.
4. Select only the sections to retry. **Standard** uses clips up to 24 seconds long. **Deep** splits them further into clips up to 13 seconds. For example, a selected 60-second section costs three standard requests or six deep requests. The count and estimated audio duration include two seconds of overlap at each boundary. Confirm **Rescan selected** only after checking this estimate. A short clip already within the limit stays one request.
5. Unselected sections keep their text. **Compare previous text** retrieves the previous draft without a provider call. An empty scan cannot replace any lyrics. A partial scan keeps existing words until you choose **Use available text**. If the editor was empty, a draft with words in every section may appear automatically with review warnings. **Undo load** restores the previous words before saving.
6. Check repeated choruses and the ending, then save. Saving updates an already published Songbook. A scan never publishes automatically. No model is asked to invent missing lines.

### Audio processing on the host

Only the verified, published listening copy is eligible. Filtering happens on temporary clips, leaving the original audio unchanged. PCM WAV works in PHP without external tools. For MP3, the host needs permission to run FFmpeg at `/usr/bin/ffmpeg` or `/usr/local/bin/ffmpeg`. If the host cannot filter a clip or preserve its duration, **Original mix (fallback)** identifies that request. The fallback uses a single request, with any selected language hint. Shorter scans and language hints also work without FFmpeg. A PCM WAV intended for public listening can use the filter on restricted hosts. Keep private masters private.

## When lengths differ

Stoneward verifies the entire listening copy before processing it. A measured MP3 can correct an old bitrate estimate for transcription without changing the catalog. A previously edited duration can also belong to a recording that has since been replaced.

If the editor shows two conflicting times, check the selected audio against the original. In **Media Health**, choose **Full public stream** only for a complete recording intended for public listening. Keep private masters private. Correct an inaccurate catalog duration if necessary and reopen the song.

A scan cannot guarantee that every sung word will be recognized. When the provider outcome is unknown, verify usage before requesting more work.
