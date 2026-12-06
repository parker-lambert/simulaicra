Drop higher-poly-count .glb models here, named with a "ground-" prefix
in front of the same building type view/models/ already uses:

  view/models/house.glb        (the spectator view's own copy)
  view/models/ground/ground-house.glb    (this folder's own copy)

/ground-view/ pulls its own models from this folder specifically, not
from view/models/ — the two viewers can use different detail levels for
the same building type without one folder's own files ever colliding
with the other's, and the "ground-" prefix means the two folders could
even be merged one day without a filename collision.

A building type with no file here yet is drawn as a plain box instead —
correct, honest placeholder behavior, not a bug — and it already
collides correctly (a walker cannot pass through it) the moment it is
placed, before any model ever loads. Drop the real ground-<type>.glb in
later and it takes over automatically, the same way view/models/
already works.
