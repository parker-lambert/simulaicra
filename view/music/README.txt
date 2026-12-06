Drop MP3 files in this folder to add them to the viewer's soundtrack.

NAMING: NN_title.mp3 — for example:

  01_night_market.mp3
  02_civic_quarter.mp3
  10_the_granary_at_dusk.mp3

The leading number sets playback order. Everything after it becomes
the displayed title automatically: underscores become spaces, and the
result is title-cased ("civic_quarter" -> "Civic Quarter"). Leave gaps
in the numbering (01, 02, 10...) if you want room to insert a track
later without renumbering everything else.

There is no manifest to edit. api/music.php lists whatever is actually
sitting in this folder, in order, every time the viewer loads — add or
remove a file and it takes effect on the next page load, nothing else
to touch.
