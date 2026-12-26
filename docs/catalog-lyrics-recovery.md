# Check a song transcription

In **Admin → Catalog**, open the song, find **Lyrics** and select **Transcribe lyrics**. This reads the original language from the published MP3 or PCM WAV listening copy. To translate the words into another language, use the separate language editor after checking the original.

A finished scan reopens its cached results for the same audio. Starting a first scan, resuming an unfinished one, or confirming a rescan can use the configured OpenAI allowance. These actions do not use Runway credits.

## When words are missing

1. In **Review transcription**, use the timestamps to check recognized words against the song. **No words** and **Few words** are review suggestions. An instrumental passage may need no correction.
2. Leave just the sections you want to retry selected. You can also mark a section that missed lyrics even if it has no warning. Choose **Rescan selected** and confirm the additional transcription cost. A selected minute becomes three overlapping requests. A section up to 24 seconds needs one. Previously successful sections outside your selection are copied without a new request.
3. If the result is incomplete, the editor retains your text. **Use available text** loads the partial draft for manual correction. **Undo load** restores the previous words before saving. An empty transcription cannot replace the original.
4. Check the complete text, including repeated choruses and the ending. Save when ready. Saving changes an already published Songbook. No scan publishes automatically.

## When lengths differ

Stoneward verifies the entire listening copy before processing it. A measured MP3 can correct an old bitrate estimate for transcription without changing the catalog. A previously edited duration can also belong to a recording that has since been replaced.

If the editor shows two conflicting times, check the selected audio against the original. In **Media Health**, choose **Full public stream** only for a complete recording intended for public listening. Keep private masters private. Correct an inaccurate catalog duration if necessary and reopen the song.

A scan cannot guarantee that every sung word will be recognized. When the provider outcome is unknown, verify usage before requesting more work.
