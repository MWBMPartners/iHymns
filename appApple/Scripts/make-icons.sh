#!/usr/bin/env bash
#
# make-icons.sh - draws every app icon, for every Apple platform, from the Hymn Board artwork (#2298, #2275, D-057).
#
# ELI5: the brand picture is a burgundy hymn board with two cards, i and H. This script turns it into each
# form Apple asks for. iPhone, iPad, Mac and Apple Watch share one Icon Composer file (`AppIcon.icon`): separate
# layers that Apple's system lights and recolours itself (light, dark, clear, tinted). Apple Vision and Apple TV
# cannot use that file, so they get stacks of flat picture layers, plus the Top Shelf pictures. Run it again any
# time the artwork changes; the files it writes are then committed.
#
# DETAILED (#2274, docs/plans/apple-app-icon-2274.md): source of truth is appApple/Brand/HymnBoard/
# (icon-light.svg, mark.svg; see its README for where they came from and the Bitter font licence). The layer
# drawings are cut out of icon-light.svg unchanged in shape, size and place; the colours per appearance are the
# table below. It writes Brand/HymnBoard/AppIcon.icon (one copy, used by the app and the Watch targets),
# Apps/iHymns/.../AppIcon.solidimagestack (Vision) and the Apple TV brand assets. A change saved by hand in Icon
# Composer must be copied into this script, or the next run undoes it. Tools: python3, rsvg-convert
# (brew install librsvg) and ImageMagick 7 (`magick`). Apple's rules this follows:
#   - `.icon` artwork carries no shadow, highlight or blur: the system adds them.
#   - Vision: an opaque Back plus up to two layers, 1024, shown in a circle. Without this stack Vision builds
#     with NO icon and no error.
#   - Apple TV: two to five layers; Back opaque, the others keep transparency; text on the top layer.
# Idempotent: a second run changes nothing. It deletes ONLY the icon folders it writes, never a whole catalog
# (the launch screen's LaunchLogo and LaunchBackground live beside them and belong to make-launch-screen.sh).
# It never touches the Xcode project file.
# The animated opening is app code; the burgundy launch screen is drawn by make-launch-screen.sh (tvOS
# launch-image sets are deprecated and actool warns about them, so none is made).
#
# It also writes Brand/HymnBoard/AppIcon-HighContrast.icon, the black-and-white icon people can choose in Settings
# on iPhone and iPad (D-221).
#
# Usage: appApple/Scripts/make-icons.sh

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
APP_DIR="$(cd "${SCRIPT_DIR}/.." && pwd)"           # appApple/
SRC="${APP_DIR}/Brand/HymnBoard"

for tool in python3 rsvg-convert magick; do
    command -v "$tool" >/dev/null 2>&1 || { echo "make-icons: '$tool' is missing (brew install librsvg imagemagick)" >&2; exit 1; }
done
for f in icon-light.svg mark.svg; do
    [ -f "${SRC}/$f" ] || { echo "make-icons: ${SRC}/$f not found" >&2; exit 1; }
done

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT

CAT_APP="${APP_DIR}/Apps/iHymns/Resources/Assets.xcassets"
CAT_WATCH="${APP_DIR}/Apps/iHymnsWatch/Resources/Assets.xcassets"
CAT_TV="${APP_DIR}/Apps/iHymnsTV/Resources/Assets.xcassets"

INFO='"info" : { "author" : "xcode", "version" : 1 }'
ICON="${SRC}/AppIcon.icon"
ICON_HC="${SRC}/AppIcon-HighContrast.icon"   # the extra icon a person can pick (D-221)

# The finish of the board (#2274 question 1). This ONE number changes it: 0.35 = "soft glass" (the board fades
# slightly towards its foot, option A); 0 = solid burgundy with glass edges only (option B). It applies to the
# default and dark appearances; clear and tinted are always solid.
BOARD_FADE=0.35

# ---------------------------------------------------------------------------
# 1. AppIcon.icon (iPhone, iPad, Mac, Watch): five layers in three glass groups, cut from icon-light.svg.
#    Also writes the two Apple TV layer drawings (middle and front) into $WORK, in mark.svg's frame.
# ---------------------------------------------------------------------------
rm -rf "$ICON" "$ICON_HC"
mkdir -p "$ICON/Assets" "$ICON_HC/Assets"
python3 - "$SRC/icon-light.svg" "$ICON" "$WORK" "$BOARD_FADE" "$ICON_HC" <<'PY'
import json, sys, xml.etree.ElementTree as ET
src, icon, work, fade, plain = sys.argv[1], sys.argv[2], sys.argv[3], float(sys.argv[4]), sys.argv[5]
NS = '{http://www.w3.org/2000/svg}'

# Sort every shape of the artwork into its layer by its colour. Letters are the shapes inside the ink group.
layers = {n: [] for n in ('1-board', '2-recess', '3-ledge', '4-cards', '5-letters')}
by_fill = {'#7a1f3d': '1-board', '#4d0a22': '2-recess', '#e3a99f': '3-ledge', '#fff6f0': '4-cards'}
def walk(el, ink=None):
    tag = el.tag.replace(NS, '')
    if tag == 'g':
        for child in el:
            walk(child, el.get('fill', ink))
    elif tag in ('path', 'rect'):
        if el.get('height') == '1024':      # the ground: it is set in icon.json, not drawn as a layer
            return
        layer = '5-letters' if ink else by_fill[el.get('fill')]
        layers[layer].append((tag, dict(el.attrib), el.get('fill') or ink))
    elif tag != 'title':
        sys.exit(f'make-icons: unexpected <{tag}> in {src}')
for child in ET.parse(src).getroot():
    walk(child)

def draw(tag, attrs, fill):
    order = ('transform', 'x', 'y', 'width', 'height', 'rx', 'd')
    return '<%s %s fill="%s"/>' % (tag, ' '.join('%s="%s"' % (k, attrs[k]) for k in order if k in attrs), fill)

def svg(path, view, size, place, names):
    body = ''.join(draw(*shape) for n in names for shape in layers[n])
    with open(path, 'w') as f:
        f.write('<svg xmlns="http://www.w3.org/2000/svg" viewBox="%s" width="%d" height="%d">'
                '<g transform="%s">%s</g></svg>' % (view, size, size, place, body))

for name, shapes in layers.items():
    if not shapes:
        sys.exit(f'make-icons: no shapes found for layer {name}')
    svg(f'{icon}/Assets/{name}.svg', '0 0 1024 1024', 1024, 'translate(512 512) scale(4.2) translate(0 6)', [name])
svg(f'{work}/mark-middle.svg', '-100 -100 200 200', 2048, 'translate(0 6)', ['1-board', '2-recess', '3-ledge'])
svg(f'{work}/mark-front.svg', '-100 -100 200 200', 2048, 'translate(0 6)', ['4-cards', '5-letters'])

# Colours per appearance. "tinted" is Apple's name for the greys used by BOTH the clear and the tinted styles.
def rgb(h):
    return {'solid': 'srgb:%.5f,%.5f,%.5f,1.00000' % tuple(int(h[i:i + 2], 16) / 255 for i in (1, 3, 5))}
def grey(v):
    return {'solid': 'extended-gray:%.5f,1.00000' % v}
def layer(name, glass, default, dark, mono):
    return {'image-name': f'{name}.svg', 'name': name, 'glass': glass, 'fill-specializations': [
        {'value': rgb(default)}, {'appearance': 'dark', 'value': rgb(dark)},
        {'appearance': 'tinted', 'value': grey(mono)}]}
def group(name, lighting, members, see_through=None):
    g = {'name': name, 'layers': members, 'lighting': lighting, 'specular': True}
    shadow = {'kind': 'neutral', 'opacity': 0.5}
    off = {'enabled': False, 'value': 0}
    if see_through is None:
        g.update(translucency=off, shadow=shadow)
    else:
        on = {'enabled': True, 'value': see_through} if see_through > 0 else off
        g.update({'shadow': shadow, 'translucency-specializations': [
            {'value': on}, {'appearance': 'tinted', 'value': off}]})
    return g

#                  layer        glass   default    dark       clear/tinted grey
document = {
    'fill-specializations': [{'value': rgb('#fff6f0')}, {'appearance': 'dark', 'value': rgb('#1a0d12')}],
    'groups': [       # front to back; Apple allows at most four
        group('Cards', 'individual', [
            layer('5-letters', False, '#7a1f3d', '#7a1f3d', 0),
            layer('4-cards',   True,  '#fff6f0', '#fff6f0', 1.00)]),
        group('Ledge', 'combined', [
            layer('3-ledge',   True,  '#e3a99f', '#f0b7ae', 0.95)]),
        group('Board', 'combined', [
            layer('2-recess',  False, '#4d0a22', '#7a1f3d', 0),
            layer('1-board',   True,  '#7a1f3d', '#f0b7ae', 0.75)], see_through=fade),
    ],
    'supported-platforms': {'circles': ['watchOS'], 'squares': 'shared'},
}

# The high-contrast icon (D-221): the same five drawings in black, white and one grey, with no glass, fade or
# shadow, so every edge is hard. The grey ledge keeps the white cards' lower edge visible.
def flat(name, members):
    return {'name': name, 'layers': members, 'lighting': 'combined', 'specular': False,
            'translucency': {'enabled': False, 'value': 0}, 'shadow': {'kind': 'none', 'opacity': 0.5}}
contrast = {
    'fill-specializations': [{'value': rgb('#ffffff')}, {'appearance': 'dark', 'value': rgb('#000000')}],
    'groups': [       #  layer        glass   default    dark       clear/tinted grey
        flat('Cards', [layer('5-letters', False, '#000000', '#000000', 0),
                       layer('4-cards',   False, '#ffffff', '#ffffff', 1.00)]),
        flat('Ledge', [layer('3-ledge',   False, '#b3b3b3', '#999999', 0.60)]),
        flat('Board', [layer('2-recess',  False, '#000000', '#1a1a1a', 0),
                       layer('1-board',   False, '#1a1a1a', '#ffffff', 0.85)]),
    ],
    'supported-platforms': {'squares': 'shared'},
}
for name in layers:
    svg(f'{plain}/Assets/{name}.svg', '0 0 1024 1024', 1024, 'translate(512 512) scale(4.2) translate(0 6)', [name])
for folder, doc in ((icon, document), (plain, contrast)):
    with open(f'{folder}/icon.json', 'w') as f:
        json.dump(doc, f, indent=2)
        f.write('\n')
PY

# art_on <background-spec> <width> <height> <fraction-of-the-shorter-side> <out.png>
# Paints the board in the middle of a background. Background spec examples: "xc:#fff6f0".
art_on() {
    local bg="$1" w="$2" h="$3" frac="$4" out="$5"
    local short=$(( w < h ? w : h ))
    local target=$(( short * frac / 100 ))
    magick -size "${w}x${h}" "$bg" \( "$WORK/mark.png" -resize "x${target}" \) \
        -gravity center -compose over -composite -alpha off "$out"
}

# art_only <art.png> <width> <height> <fraction> <out.png>: the same on a transparent canvas (Apple TV layers).
art_only() {
    local art="$1" w="$2" h="$3" frac="$4" out="$5"
    local short=$(( w < h ? w : h ))
    local target=$(( short * frac / 100 ))
    magick -size "${w}x${h}" xc:none \( "$art" -resize "x${target}" \) \
        -gravity center -compose over -composite "$out"
}

GROUND="xc:#fff6f0"                      # cream: the Vision and Apple TV back layer

# The board alone, cut tight, for Apple TV and Top Shelf. Middle and front are cut with the SAME box as the
# whole board, so the three stay lined up when they are resized.
rsvg-convert -w 2048 -h 2048 "${SRC}/mark.svg" -o "$WORK/mark-full.png"
BOX="$(magick "$WORK/mark-full.png" -format '%@' info:)"
magick "$WORK/mark-full.png" -crop "$BOX" +repage "$WORK/mark.png"
for part in middle front; do
    rsvg-convert -w 2048 -h 2048 "$WORK/mark-${part}.svg" -o "$WORK/mark-${part}-full.png"
    magick "$WORK/mark-${part}-full.png" -crop "$BOX" +repage "$WORK/mark-${part}.png"
done

# ---------------------------------------------------------------------------
# 2. Only the icon folders this script writes are removed (and the flat icon sets it used to write).
# ---------------------------------------------------------------------------
VISION="$CAT_APP/AppIcon.solidimagestack"
BA="$CAT_TV/App Icon & Top Shelf Image.brandassets"
rm -rf "$CAT_APP/AppIcon.appiconset" "$CAT_WATCH/AppIcon.appiconset" "$VISION" "$BA"
mkdir -p "$CAT_APP" "$CAT_WATCH" "$CAT_TV"

# ---------------------------------------------------------------------------
# 3. Apple Vision: a stack of three 1024 pictures made from the same layer drawings.
#    Back = cream; Middle = board, recess, ledge; Front = cards and letters.
# ---------------------------------------------------------------------------
vision_layer() {                         # vision_layer <Back|Middle|Front> [layer drawings, bottom first]
    local name="$1"; shift
    local set="$VISION/${name}.solidimagestacklayer/Content.imageset" drawing
    mkdir -p "$set"
    if [ "$name" = "Back" ]; then
        magick -size 1024x1024 "$GROUND" -alpha off "$set/${name}.png"
    else
        # PNG32 keeps it in colour: an empty canvas would otherwise be saved as grey, and everything
        # painted on it afterwards would turn grey too.
        magick -size 1024x1024 xc:none "PNG32:$set/${name}.png"
        for drawing in "$@"; do
            rsvg-convert -w 1024 -h 1024 "$ICON/Assets/${drawing}.svg" -o "$WORK/drawing.png"
            magick "$set/${name}.png" "$WORK/drawing.png" -compose over -composite "PNG32:$set/${name}.png"
        done
    fi
    cat > "$set/Contents.json" <<EOF
{
  "images" : [
    { "filename" : "${name}.png", "idiom" : "vision", "scale" : "2x" }
  ],
  ${INFO}
}
EOF
    cat > "$VISION/${name}.solidimagestacklayer/Contents.json" <<EOF
{ ${INFO} }
EOF
}
vision_layer Back
vision_layer Middle 1-board 2-recess 3-ledge
vision_layer Front 4-cards 5-letters
cat > "$VISION/Contents.json" <<EOF
{
  ${INFO},
  "layers" : [
    { "filename" : "Front.solidimagestacklayer" },
    { "filename" : "Middle.solidimagestacklayer" },
    { "filename" : "Back.solidimagestacklayer" }
  ]
}
EOF

# ---------------------------------------------------------------------------
# 4. Apple TV: brand assets (Large + Small icons as Back/Middle/Front layers, plus the Top Shelf pictures).
# ---------------------------------------------------------------------------
mkdir -p "$BA"

# make_stack <stack-folder-name> <width> <height>   (1x size; 2x is exactly double)
make_stack() {
    local name="$1" w="$2" h="$3" w2=$(( $2 * 2 )) h2=$(( $3 * 2 ))
    local stack="$BA/${name}.imagestack"
    local layer
    for layer in Back Middle Front; do
        local lay="$stack/${layer}.imagestacklayer"
        local set="$lay/Content.imageset"
        mkdir -p "$set"
        if [ "$layer" = "Back" ]; then
            magick -size "${w}x${h}" "$GROUND" -alpha off "$set/${layer}-1x.png"
            magick -size "${w2}x${h2}" "$GROUND" -alpha off "$set/${layer}-2x.png"
        else
            local art="$WORK/mark-middle.png"
            [ "$layer" = "Front" ] && art="$WORK/mark-front.png"
            art_only "$art" "$w"  "$h"  70 "$set/${layer}-1x.png"
            art_only "$art" "$w2" "$h2" 70 "$set/${layer}-2x.png"
        fi
        cat > "$set/Contents.json" <<EOF
{
  "images" : [
    { "filename" : "${layer}-1x.png", "idiom" : "tv", "scale" : "1x" },
    { "filename" : "${layer}-2x.png", "idiom" : "tv", "scale" : "2x" }
  ],
  ${INFO}
}
EOF
        cat > "$lay/Contents.json" <<EOF
{ ${INFO} }
EOF
    done
    cat > "$stack/Contents.json" <<EOF
{
  "layers" : [
    { "filename" : "Front.imagestacklayer" },
    { "filename" : "Middle.imagestacklayer" },
    { "filename" : "Back.imagestacklayer" }
  ],
  ${INFO}
}
EOF
}
make_stack "App Icon - App Store" 1280 768
make_stack "App Icon" 400 240

# Top Shelf pictures: cream with the board in the middle.
for spec in "Top Shelf Image:1920:720" "Top Shelf Image Wide:2320:720"; do
    IFS=: read -r name w h <<< "$spec"
    set_dir="$BA/${name}.imageset"
    mkdir -p "$set_dir"
    art_on "$GROUND" "$w" "$h" 60 "$set_dir/${name// /-}-1x.png"
    art_on "$GROUND" $(( w * 2 )) $(( h * 2 )) 60 "$set_dir/${name// /-}-2x.png"
    cat > "$set_dir/Contents.json" <<EOF
{
  "images" : [
    { "filename" : "${name// /-}-1x.png", "idiom" : "tv", "scale" : "1x" },
    { "filename" : "${name// /-}-2x.png", "idiom" : "tv", "scale" : "2x" }
  ],
  ${INFO}
}
EOF
done

cat > "$BA/Contents.json" <<EOF
{
  "assets" : [
    { "filename" : "App Icon - App Store.imagestack", "idiom" : "tv", "role" : "primary-app-icon", "size" : "1280x768" },
    { "filename" : "App Icon.imagestack", "idiom" : "tv", "role" : "primary-app-icon", "size" : "400x240" },
    { "filename" : "Top Shelf Image Wide.imageset", "idiom" : "tv", "role" : "top-shelf-image-wide", "size" : "2320x720" },
    { "filename" : "Top Shelf Image.imageset", "idiom" : "tv", "role" : "top-shelf-image", "size" : "1920x720" }
  ],
  ${INFO}
}
EOF
cat > "$CAT_TV/Contents.json" <<EOF
{ ${INFO} }
EOF

# ---------------------------------------------------------------------------
# 5. The catalogue index files (written last, once the pictures exist). The Watch catalog holds nothing else:
#    its icon is AppIcon.icon.
# ---------------------------------------------------------------------------
for cat in "$CAT_APP" "$CAT_WATCH"; do
    cat > "$cat/Contents.json" <<EOF
{ ${INFO} }
EOF
done

# Apple wants 8-bit PNGs (ImageMagick makes 16-bit ones from gradients). Date stamps are left out so that a
# second run writes byte-identical files.
find "$VISION" "$BA" -name "*.png" -exec magick mogrify -strip -depth 8 -define png:exclude-chunks=date,time {} +

echo "make-icons: wrote Brand/HymnBoard/AppIcon.icon and AppIcon-HighContrast.icon, the Vision stack and the Apple TV brand assets."
