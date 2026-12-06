BUILDING MODELS FOR THE THREE-DIMENSIONAL VIEW
==============================================

Drop a .glb here — or through deploy.php, which will put it here for you — and
the viewer uses it instead of the shape it draws. Any type without a model keeps
the drawn silhouette, so they can arrive one at a time and the city never sits
half-finished while you work through them.

FORMAT
  glTF 2.0 binary (.glb). One file per building type. Not .gltf: a .glb is one
  self-contained file, which is the only kind this loads.

NAME
  Exactly the building type, lowercase:

    farm  ranch  pasture  garden  orchard  lumberyard  silo
    mill  restaurant  store  warehouse  house
    granary  exchange  hiring_post  notice_board

  Anything else is refused with a note saying so, rather than written somewhere
  nothing will ever read it.

SIZE AND ORIENTATION
  Y up, Z forward — the glTF default, and what Blender's exporter produces.
  Origin at the CENTRE OF THE FOOTPRINT, AT GROUND LEVEL, so the building rests
  where it is placed rather than hovering or sinking.

  One unit is one city block. Build to:

    whole-block types    within 0.79 x 0.79     farm, ranch, pasture, garden,
                                                orchard, lumberyard, silo
    corner-lot types     within 0.39 x 0.39     mill, restaurant, store,
                                                warehouse, house
    civic types          within 0.79 x 0.79     granary, exchange, hiring_post,
                                                notice_board

  The viewer measures and scales anything oversized down to fit its plot, so
  nothing will ever hang over the street — but a model built to size is not
  scaled at all, and looks better for it.

BUDGET
  300 to 800 triangles each is ideal; 1,500 is the ceiling. Buildings occupy
  roughly 40 to 120 pixels on screen, so detail past the silhouette is not
  visible and is paid for on every frame.

MATERIALS
  SET METALLIC TO 0 unless the thing really is metal. This is the single most
  common reason a model arrives looking like a dark grey lump.

  glTF materials are metallic BY DEFAULT — metallicFactor is 1 unless the file
  says otherwise — so a model exported without its materials being set arrives
  fully metallic. Metal shows only what it reflects. Stone, timber, plaster,
  paint and thatch are not metal: set metallicFactor to 0 and roughnessFactor to
  somewhere around 0.8 to 1.0.

  The viewer now gives the scene a sky and ground for metal to reflect, so a
  metallic model is no longer black — but it will still look wrong, because it
  will look like polished metal.

  BASE COLOUR IS LINEAR, NOT sRGB. If your tool shows a colour picker in sRGB,
  the number written to baseColorFactor is not the number you picked. Mid grey
  is about 0.21 in linear, not 0.5. Colours that look correct in the editor and
  too dark in the city usually mean sRGB values written into a linear field.

  Untextured is best: vertex colours, or a few plain materials. If you want
  texture, one shared atlas no larger than 512 x 512. Avoid 2K maps — they
  would dwarf the geometry in download size for no visible gain.

  No rigging, no animation, no cameras or lights in the file.

  deploy.php reads every model as it arrives and reports its materials, its
  triangle count, and anything about it that will render badly. If a model looks
  wrong, upload it again and read what the page says rather than guessing.

LAMPS AND ANYTHING ELSE THAT SHOULD GLOW
  Give the glowing part a material with EMISSION set — emissiveFactor in glTF,
  the Emission colour in Blender's Principled BSDF. That is the whole of it.

  The viewer finds every emitting material in a model and treats it as a lamp:
  dark through the day, coming up through the evening, burning through the
  night, and fading again at dawn. It follows the city's own clock, so lamps
  across the city light together.

  Each one also gets a soft glow around it. The few nearest the camera get a
  real light that pools on the ground; the rest do not, and this is deliberate.
  A lamp on every corner of four hundred blocks is hundreds of dynamic lights
  and no browser will carry it. The bright head and the glow are what read at
  this distance — the pooled light only reads when you are close, which is
  exactly when you get one.

  So: emission on the glass, not on the ironwork. One emitting material per
  model is plenty. deploy.php will tell you how many it found.

SURFACES MUST NOT SHARE A PLANE

  Two flat surfaces at exactly the same height, covering the same ground, cannot
  both be in front. The renderer picks one per pixel and picks differently as
  the camera moves, so the city shimmers while you move and freezes into stripes
  when you stop.

  Raise the upper surface by a millimetre or two (0.002 in these units), delete
  the face underneath, or merge the two into one mesh. The upload page reads the
  geometry and reports the height at which it found them stacked.

IF SOMETHING LOOKS WRONG
  Sunk or floating   the origin is not at the base
  Lying on its side  exported Z-up; re-export as Y-up
  Tiny or vast       not built at 1 unit = 1 city block
  Not there at all   the filename does not match a type, or it is .gltf not .glb
  Shimmering         two surfaces share a plane. If it swims while the camera
                     moves and freezes when it stops, it is that and not the
                     lighting.
