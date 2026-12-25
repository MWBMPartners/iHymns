#!/usr/bin/env bash
#
# make-launch-screen.sh - draws the burgundy launch screen's two assets (D-051, D-057, #2298, #2275).
#
# ELI5: before the animated opening starts, iPhone, iPad and Apple Vision show a plain launch screen. This
# makes it brand burgundy with the board in the middle, so the hand-over to the opening has no white flash
# and no jump. It writes two things into the app's picture catalogue: the colour `LaunchBackground`
# (#7a1f3d, the same value as BrandBurgundy in IHDesign) and the picture `LaunchLogo`.
#
# DETAILED: the Xcode project points at them with INFOPLIST_KEY_UILaunchScreen_BackgroundColor and
# INFOPLIST_KEY_UILaunchScreen_ImageName (no storyboard, no deprecated launch-image sets). The picture is
# `Brand/HymnBoard/launch-logo.svg`: the board only, 400 x 400 points, drawn where the opening draws it on a
# screen 400 points across (an iPhone is about 390). Tools: rsvg-convert and ImageMagick (`magick`).
# Idempotent: it rewrites only the two sets it owns. It never touches the Xcode project file.
#
# Usage: appApple/Scripts/make-launch-screen.sh
set -euo pipefail
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
APP_DIR="$(cd "${SCRIPT_DIR}/.." && pwd)"
SRC="${APP_DIR}/Brand/HymnBoard/launch-logo.svg"
CAT="${APP_DIR}/Apps/iHymns/Resources/Assets.xcassets"
for tool in rsvg-convert magick; do
    command -v "$tool" >/dev/null 2>&1 || { echo "make-launch-screen: '$tool' is missing (brew install librsvg imagemagick)" >&2; exit 1; }
done
[ -f "$SRC" ] || { echo "make-launch-screen: $SRC not found" >&2; exit 1; }

COLOR="${CAT}/LaunchBackground.colorset"
IMG="${CAT}/LaunchLogo.imageset"
rm -rf "$COLOR" "$IMG"
mkdir -p "$COLOR" "$IMG"

cat > "${COLOR}/Contents.json" <<'J'
{
  "colors" : [
    {
      "color" : {
        "color-space" : "srgb",
        "components" : { "alpha" : "1.000", "blue" : "0x3D", "green" : "0x1F", "red" : "0x7A" }
      },
      "idiom" : "universal"
    }
  ],
  "info" : { "author" : "xcode", "version" : 1 }
}
J

for scale in 1 2 3; do
    px=$((400 * scale))
    rsvg-convert -w "$px" -h "$px" "$SRC" -o "${IMG}/LaunchLogo@${scale}x.png"
    magick "${IMG}/LaunchLogo@${scale}x.png" -strip "${IMG}/LaunchLogo@${scale}x.png"
done
cat > "${IMG}/Contents.json" <<'J'
{
  "images" : [
    { "filename" : "LaunchLogo@1x.png", "idiom" : "universal", "scale" : "1x" },
    { "filename" : "LaunchLogo@2x.png", "idiom" : "universal", "scale" : "2x" },
    { "filename" : "LaunchLogo@3x.png", "idiom" : "universal", "scale" : "3x" }
  ],
  "info" : { "author" : "xcode", "version" : 1 }
}
J
echo "make-launch-screen: wrote LaunchBackground.colorset and LaunchLogo.imageset in ${CAT}"
