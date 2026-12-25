# Hymn Board artwork (source for the Apple icons)

The approved iHymns mark (decisions D-050 to D-057, issues #2298 and #2275). `Scripts/make-icons.sh` draws every Apple icon from `icon-light.svg` and `mark.svg`. Edit the artwork here, run the script, commit the PNGs.

| File | What it is |
|---|---|
| `icon-light.svg` | The 1024 app icon: board and two cards on cream. The dark and tinted icons are made from it by swapping colours inside `make-icons.sh` |
| `mark.svg` | The board alone on a clear background (Apple TV front layer and Top Shelf) |
| `launch-still.svg` | The opening's first still (brand burgundy cover `#7a1f3d`, board with a cream rim, name), 16:9. Reference picture of the opening's first still |
| `launch-logo.svg` | The board alone (400 x 400 points, clear background), placed where the opening draws it. `Scripts/make-launch-screen.sh` turns it into `LaunchLogo.imageset`, and writes the `LaunchBackground` colour set (`#7a1f3d`), for the burgundy launch screen of iPhone, iPad and Vision |
| `OFL-Bitter.txt` | Licence of the Bitter typeface the letters were drawn from |

**Where it came from:** the brand kit made outside the repository at `Build Infrastructure/Cache/ihymns-brand-drafts/final-candidate-hymn-board/` (copy in `Releases/ihymns-brand-drafts/`): `icon/app-icon-candidate.svg`, `static/mark-static.svg`, `static/reveal-static.svg`. The scripts that make those SVGs are in that folder's `_source/`.

**Letters:** every letter is an outline path. No font file is bundled or needed. The outlines come from Bitter SemiBold (copyright 2011 The Bitter Project Authors, SIL Open Font Licence 1.1, `OFL-Bitter.txt`). The licence notice is also in `LICENSING.md` (Apple app table).

**Colours** (adjustable later): board `#7a1f3d`, slot `#4d0a22`, cards `#fff6f0`, ledge `#e3a99f`, icon ground `#fff6f0`.

The animated opening is drawn in code by `IHOpeningView` (IHDesign). Its shapes are `IHOpeningArtwork.swift`, made by `Scripts/make-opening-shapes.py` from the kit's `svg/reveal-animated.svg`; the sound is `IHDesign/Resources/Audio/startup-sound.m4a`.

Not here: store pictures (made after the brand work, D-043).
