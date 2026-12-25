#!/usr/bin/env bash
#
# make-icons.sh - draws every app icon, for every Apple platform, from the Hymn Board artwork (#2298, #2275, D-057).
#
# ELI5: the brand picture is a burgundy hymn board with two cards, i and H. This script paints it onto
# fresh square backgrounds of every size and style Apple asks for: iPhone/iPad/Vision (normal, dark, tinted),
# Mac (rounded, with a soft shadow), Apple Watch, and Apple TV (flat layers that move when you hover over
# the icon, plus the Top Shelf pictures). Run it again any time the artwork
# changes; the PNG files it writes are then committed.
#
# DETAILED: source of truth is appApple/Brand/HymnBoard/ (icon-light.svg, mark.svg; see its
# README for where they came from and the Bitter font licence). The dark and tinted icons are the light one
# with colours swapped (sed, below). Output goes to Apps/<target>/Resources/Assets.xcassets/, which the Xcode
# project lists. Tools: rsvg-convert (brew install librsvg) and ImageMagick 7 (`magick`). Rules Apple sets:
#   - iPhone/iPad, Watch, Vision, Apple TV icons are SQUARE and have NO transparency; Apple rounds the corners.
#   - Mac icons must carry their own rounded shape, with transparent margin around it (an 824 px shape in a
#     1024 px canvas) and a soft shadow.
#   - Apple TV icons are layers (Back + Front here). Back must be opaque; Front keeps its transparency.
# The script is plain text and idempotent: it deletes and rewrites only the PNG files and Contents.json
# files it owns, so a re-run never leaves stale pictures behind. It never touches the Xcode project file.
# The animated opening is app code; the burgundy launch screen is drawn by make-launch-screen.sh (tvOS
# launch-image sets are deprecated and actool warns about them, so none is made).
#
# Usage: appApple/Scripts/make-icons.sh

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
APP_DIR="$(cd "${SCRIPT_DIR}/.." && pwd)"           # appApple/
SRC="${APP_DIR}/Brand/HymnBoard"

for tool in rsvg-convert magick; do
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

# ---------------------------------------------------------------------------
# 1. The three 1024 icons (light, dark, tinted) and the board on its own.
# ---------------------------------------------------------------------------
cp "${SRC}/icon-light.svg" "$WORK/icon-light.svg"
# Dark: night ground, pink board (the brand's "reversed" colours). The ink placeholder keeps the letters burgundy.
sed -e 's|height="1024" fill="#fff6f0"|height="1024" fill="#1a0d12"|' \
    -e 's|<g fill="#7a1f3d">|<g fill="@INK@">|g' \
    -e 's|<path fill="#7a1f3d" d="M-54|<path fill="#f0b7ae" d="M-54|' \
    -e 's|#4d0a22|#7a1f3d|g' -e 's|#e3a99f|#f0b7ae|g' -e 's|@INK@|#7a1f3d|g' \
    "$WORK/icon-light.svg" > "$WORK/icon-dark.svg"
# Tinted: greys on black. The system colours it.
sed -e 's|height="1024" fill="#fff6f0"|height="1024" fill="#000000"|' \
    -e 's|<g fill="#7a1f3d">|<g fill="#3a3a3a">|g' \
    -e 's|<path fill="#7a1f3d" d="M-54|<path fill="#e6e6e6" d="M-54|' \
    -e 's|#4d0a22|#3a3a3a|g' -e 's|#e3a99f|#9a9a9a|g' -e 's|#fff6f0|#ffffff|g' \
    "$WORK/icon-light.svg" > "$WORK/icon-tinted.svg"
# The board alone, cut tight (transparent ground) for the Apple TV front layer and Top Shelf.
rsvg-convert -w 2048 -h 2048 "${SRC}/mark.svg" -o "$WORK/mark-full.png"
magick "$WORK/mark-full.png" -trim +repage "$WORK/mark.png"

# art_on <background-spec> <width> <height> <fraction-of-the-shorter-side> <out.png>
# Paints the board in the middle of a background. Background spec examples: "xc:#fff6f0".
art_on() {
    local bg="$1" w="$2" h="$3" frac="$4" out="$5"
    local short=$(( w < h ? w : h ))
    local target=$(( short * frac / 100 ))
    magick -size "${w}x${h}" "$bg" \( "$WORK/mark.png" -resize "x${target}" \) \
        -gravity center -compose over -composite -alpha off "$out"
}

# Same, but the board only, on a transparent canvas (Apple TV front layer).
art_only() {
    local w="$1" h="$2" frac="$3" out="$4"
    local short=$(( w < h ? w : h ))
    local target=$(( short * frac / 100 ))
    magick -size "${w}x${h}" xc:none \( "$WORK/mark.png" -resize "x${target}" \) \
        -gravity center -compose over -composite "$out"
}

GROUND="xc:#fff6f0"                      # cream: the icon ground and the Apple TV back layer

# ---------------------------------------------------------------------------
# 2. iPhone / iPad / Vision: 1024 square, light + dark + tinted. Also the Watch.
# ---------------------------------------------------------------------------
rm -rf "$CAT_APP" "$CAT_WATCH" "$CAT_TV"
mkdir -p "$CAT_APP/AppIcon.appiconset" "$CAT_WATCH/AppIcon.appiconset"

AI="$CAT_APP/AppIcon.appiconset"
for v in light:AppIcon-1024 dark:AppIcon-1024-dark tinted:AppIcon-1024-tinted; do
    rsvg-convert -w 1024 -h 1024 "$WORK/icon-${v%%:*}.svg" -o "$WORK/icon-${v%%:*}.png"
    magick "$WORK/icon-${v%%:*}.png" -alpha off "$AI/${v##*:}.png"
done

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
            magick -size "${w}x${h}" "$GROUND" -alpha off "$set/${layer}-1x.png"
            magick -size "${w2}x${h2}" "$GROUND" -alpha off "$set/${layer}-2x.png"
        else
            art_only "$w"  "$h"  70 "$set/${layer}-1x.png"
            art_only "$w2" "$h2" 70 "$set/${layer}-2x.png"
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
