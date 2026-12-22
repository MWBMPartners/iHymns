#!/usr/bin/env bash
#
# make-icons.sh - draws every app icon, for every Apple platform, from the web icon (#2274, D-014).
#
# ELI5: the web site already has an iHymns picture (white music notes on purple). This script takes
# the notes out of that picture and paints them onto fresh square backgrounds of every size and
# style Apple asks for: iPhone/iPad (normal, dark, tinted), Mac (rounded, with a soft shadow),
# Apple Watch, Vision Pro, and Apple TV (flat layers that move when you hover over the icon).
# Run it again any time the artwork changes; the PNG files it writes are then committed.
#
# DETAILED: source of truth is appWeb/public_html/assets/favicon.svg (its <g> block holds the notes).
# Output goes to Apps/<target>/Resources/Assets.xcassets/, which the Xcode project lists. Tools: rsvg-convert
# (brew install librsvg) and ImageMagick 7 (`magick`). Rules Apple sets:
#   - iPhone/iPad, Watch, Vision, Apple TV icons are SQUARE and have NO transparency; Apple rounds the corners.
#   - Mac icons must carry their own rounded shape, with transparent margin around it (an 824 px shape in a
#     1024 px canvas) and a soft shadow.
#   - Apple TV icons are layers (Back + Front here). Back must be opaque; Front keeps its transparency.
# The script is plain text and idempotent: it deletes and rewrites only the PNG files and Contents.json
# files it owns, so a re-run never leaves stale pictures behind. It never touches the Xcode project file.
#
# Usage: appApple/Scripts/make-icons.sh

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
APP_DIR="$(cd "${SCRIPT_DIR}/.." && pwd)"           # appApple/
REPO_ROOT="$(cd "${APP_DIR}/.." && pwd)"
SVG="${REPO_ROOT}/appWeb/public_html/assets/favicon.svg"

for tool in rsvg-convert magick; do
    command -v "$tool" >/dev/null 2>&1 || { echo "make-icons: '$tool' is missing (brew install librsvg imagemagick)" >&2; exit 1; }
done
[ -f "$SVG" ] || { echo "make-icons: $SVG not found" >&2; exit 1; }

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT

CAT_APP="${APP_DIR}/Apps/iHymns/Resources/Assets.xcassets"
CAT_WATCH="${APP_DIR}/Apps/iHymnsWatch/Resources/Assets.xcassets"
CAT_TV="${APP_DIR}/Apps/iHymnsTV/Resources/Assets.xcassets"

INFO='"info" : { "author" : "xcode", "version" : 1 }'

# ---------------------------------------------------------------------------
# 1. The notes, on their own, cut tight to their edges (transparent background, white).
# ---------------------------------------------------------------------------
# `sed` pulls the <g>...</g> block out of the web icon; we wrap it in a plain 64x64 picture.
{
    echo '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64" width="64" height="64">'
    sed -n '/<g /,/<\/g>/p' "$SVG"
    echo '</svg>'
} > "$WORK/notes.svg"
rsvg-convert -w 2048 -h 2048 "$WORK/notes.svg" -o "$WORK/notes-full.png"
magick "$WORK/notes-full.png" -trim +repage "$WORK/notes.png"

# notes_on <background-spec> <width> <height> <fraction-of-the-shorter-side> <notes-colour or none> <out.png>
# Paints the notes in the middle of a background. `magick` background spec examples: "xc:#6f42c1", "gradient:#7b52d1-#5b34a8".
notes_on() {
    local bg="$1" w="$2" h="$3" frac="$4" colour="$5" out="$6"
    local short=$(( w < h ? w : h ))
    local target=$(( short * frac / 100 ))
    local notes="$WORK/notes.png"
    if [ "$colour" != "none" ]; then
        magick "$WORK/notes.png" -fill "$colour" -colorize 100 "$WORK/notes-tinted.png"
        notes="$WORK/notes-tinted.png"
    fi
    magick -size "${w}x${h}" "$bg" \( "$notes" -resize "x${target}" -resize "${target}x${target}>" \) \
        -gravity center -compose over -composite -alpha off "$out"
}

# Same, but the notes only, on a transparent canvas (Apple TV front layer).
notes_only() {
    local w="$1" h="$2" frac="$3" out="$4"
    local short=$(( w < h ? w : h ))
    local target=$(( short * frac / 100 ))
    magick -size "${w}x${h}" xc:none \( "$WORK/notes.png" -resize "x${target}" -resize "${target}x${target}>" \) \
        -gravity center -compose over -composite "$out"
}

LIGHT_BG="gradient:#7b52d1-#5a32a6"     # purple, a touch lighter at the top (brand purple is #6f42c1)
DARK_BG="gradient:#2c1b55-#150c2c"
TINT_BG="gradient:#3a3a3c-#000000"
NOTES_PCT=62                             # notes fill 62% of the icon edge: inside Apple's safe area

# ---------------------------------------------------------------------------
# 2. iPhone / iPad / Vision: 1024 square, light + dark + tinted. Also the Watch.
# ---------------------------------------------------------------------------
rm -rf "$CAT_APP" "$CAT_WATCH" "$CAT_TV"
mkdir -p "$CAT_APP/AppIcon.appiconset" "$CAT_WATCH/AppIcon.appiconset"

AI="$CAT_APP/AppIcon.appiconset"
notes_on "$LIGHT_BG" 1024 1024 $NOTES_PCT none  "$AI/AppIcon-1024.png"
notes_on "$DARK_BG"  1024 1024 $NOTES_PCT none  "$AI/AppIcon-1024-dark.png"
notes_on "$TINT_BG"  1024 1024 $NOTES_PCT white "$AI/AppIcon-1024-tinted.png"

# Watch uses the same artwork (Apple masks it into a circle).
cp "$AI/AppIcon-1024.png" "$CAT_WATCH/AppIcon.appiconset/AppIcon-1024.png"
cat > "$CAT_WATCH/AppIcon.appiconset/Contents.json" <<EOF
{
  "images" : [
    { "filename" : "AppIcon-1024.png", "idiom" : "universal", "platform" : "watchos", "size" : "1024x1024" }
  ],
  ${INFO}
}
EOF
cat > "$CAT_WATCH/Contents.json" <<EOF
{ ${INFO} }
EOF

# ---------------------------------------------------------------------------
# 3. Mac: rounded shape (824 px inside 1024) plus a soft shadow, then every size Apple lists.
# ---------------------------------------------------------------------------
magick -size 1024x1024 xc:none -fill white -draw "roundrectangle 100,100 923,923 185,185" "$WORK/mac-mask.png"
magick "$AI/AppIcon-1024.png" "$WORK/mac-mask.png" -compose CopyOpacity -composite "$WORK/mac-shape.png"
magick "$WORK/mac-shape.png" \( +clone -background black -shadow 35x14+0+12 \) +swap \
    -background none -gravity center -compose over -composite -extent 1024x1024 "$WORK/mac-1024.png"
for px in 16 32 64 128 256 512 1024; do
    magick "$WORK/mac-1024.png" -filter Lanczos -resize "${px}x${px}" "$AI/AppIcon-mac-${px}.png"
done

# ---------------------------------------------------------------------------
# 4. Apple TV: brand assets (Large + Small icons as Back/Front layers, plus the Top Shelf pictures).
# ---------------------------------------------------------------------------
BA="$CAT_TV/App Icon & Top Shelf Image.brandassets"
mkdir -p "$BA"

# make_stack <stack-folder-name> <width> <height>   (1x size; 2x is exactly double)
make_stack() {
    local name="$1" w="$2" h="$3" w2=$(( $2 * 2 )) h2=$(( $3 * 2 ))
    local stack="$BA/${name}.imagestack"
    local layer
    for layer in Back Front; do
        local lay="$stack/${layer}.imagestacklayer"
        local set="$lay/Content.imageset"
        mkdir -p "$set"
        if [ "$layer" = "Back" ]; then
            magick -size "${w}x${h}" "$LIGHT_BG" -alpha off "$set/${layer}-1x.png"
            magick -size "${w2}x${h2}" "$LIGHT_BG" -alpha off "$set/${layer}-2x.png"
        else
            notes_only "$w"  "$h"  70 "$set/${layer}-1x.png"
            notes_only "$w2" "$h2" 70 "$set/${layer}-2x.png"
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
    { "filename" : "Back.imagestacklayer" }
  ],
  ${INFO}
}
EOF
}
make_stack "App Icon - App Store" 1280 768
make_stack "App Icon" 400 240

# Top Shelf pictures: the same purple with the notes in the middle.
for spec in "Top Shelf Image:1920:720" "Top Shelf Image Wide:2320:720"; do
    IFS=: read -r name w h <<< "$spec"
    set_dir="$BA/${name}.imageset"
    mkdir -p "$set_dir"
    notes_on "$LIGHT_BG" "$w" "$h" 60 none "$set_dir/${name// /-}-1x.png"
    notes_on "$LIGHT_BG" $(( w * 2 )) $(( h * 2 )) 60 none "$set_dir/${name// /-}-2x.png"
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
# 5. The catalogue index files (written last, once the pictures exist).
# ---------------------------------------------------------------------------
cat > "$CAT_APP/Contents.json" <<EOF
{ ${INFO} }
EOF
cat > "$AI/Contents.json" <<EOF
{
  "images" : [
    { "filename" : "AppIcon-1024.png", "idiom" : "universal", "platform" : "ios", "size" : "1024x1024" },
    { "appearances" : [ { "appearance" : "luminosity", "value" : "dark" } ],
      "filename" : "AppIcon-1024-dark.png", "idiom" : "universal", "platform" : "ios", "size" : "1024x1024" },
    { "appearances" : [ { "appearance" : "luminosity", "value" : "tinted" } ],
      "filename" : "AppIcon-1024-tinted.png", "idiom" : "universal", "platform" : "ios", "size" : "1024x1024" },
    { "filename" : "AppIcon-mac-16.png",   "idiom" : "mac", "scale" : "1x", "size" : "16x16" },
    { "filename" : "AppIcon-mac-32.png",   "idiom" : "mac", "scale" : "2x", "size" : "16x16" },
    { "filename" : "AppIcon-mac-32.png",   "idiom" : "mac", "scale" : "1x", "size" : "32x32" },
    { "filename" : "AppIcon-mac-64.png",   "idiom" : "mac", "scale" : "2x", "size" : "32x32" },
    { "filename" : "AppIcon-mac-128.png",  "idiom" : "mac", "scale" : "1x", "size" : "128x128" },
    { "filename" : "AppIcon-mac-256.png",  "idiom" : "mac", "scale" : "2x", "size" : "128x128" },
    { "filename" : "AppIcon-mac-256.png",  "idiom" : "mac", "scale" : "1x", "size" : "256x256" },
    { "filename" : "AppIcon-mac-512.png",  "idiom" : "mac", "scale" : "2x", "size" : "256x256" },
    { "filename" : "AppIcon-mac-512.png",  "idiom" : "mac", "scale" : "1x", "size" : "512x512" },
    { "filename" : "AppIcon-mac-1024.png", "idiom" : "mac", "scale" : "2x", "size" : "512x512" }
  ],
  ${INFO}
}
EOF

# Apple wants 8-bit PNGs (ImageMagick makes 16-bit ones from gradients).
find "$CAT_APP" "$CAT_WATCH" "$CAT_TV" -name "*.png" -exec magick mogrify -depth 8 {} +

echo "make-icons: wrote icons under Apps/iHymns, Apps/iHymnsWatch and Apps/iHymnsTV (Resources/Assets.xcassets)."
