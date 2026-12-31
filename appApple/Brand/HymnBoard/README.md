# Hymn Board artwork (source for the Apple icons)

The approved iHymns mark (decisions D-050 to D-057, issues #2298 and #2275). `Scripts/make-icons.sh` draws every Apple icon from `icon-light.svg` and `mark.svg`. Edit the artwork here, run the script, commit what it writes (#2274, plan `docs/plans/apple-app-icon-2274.md`).

| File | What it is |
|---|---|
| `icon-light.svg` | The 1024 app icon: board and two cards on cream. The layer drawings are cut out of it, unchanged in shape and place |
| `AppIcon.icon/` | Written by `make-icons.sh`: the Icon Composer icon for iPhone, iPad, Mac and Watch (one copy for all), five layers in three glass groups, with colours for default, dark, and clear/tinted |
| `AppIcon-HighContrast.icon/` | Written by `make-icons.sh`: the black-and-white icon people can choose in Settings on iPhone and iPad (D-221). Same drawings, no glass or shadow |
| `mark.svg` | The board alone on a clear background (Apple TV and Top Shelf) |
| `launch-still.svg` | The opening's first still (brand burgundy cover `#7a1f3d`, board with a cream rim, name), 16:9. Reference picture of the opening's first still |
| `launch-logo.svg` | The board alone (400 x 400 points, clear background), placed where the opening draws it. `Scripts/make-launch-screen.sh` turns it into `LaunchLogo.imageset`, and writes the `LaunchBackground` colour set (`#7a1f3d`), for the burgundy launch screen of iPhone, iPad and Vision |
| `OFL-Bitter.txt` | Licence of the Bitter typeface the letters were drawn from |

**Where each platform's icon comes from:** iPhone, iPad, Mac, Watch: `AppIcon.icon`. Apple Vision: `AppIcon.solidimagestack` (Back, Middle, Front) in the app's asset catalog; without it Vision builds with no icon and no error. Apple TV: three-layer stacks and Top Shelf pictures in the TV catalog.

**Changing the look:** the colours per appearance are in `make-icons.sh`. `BOARD_FADE` there is the one number for the board's finish (0.35 soft glass; 0 solid). A change saved by hand in Icon Composer (Xcode, Open Developer Tool) must be copied into the script, or the next run undoes it. `tests/test-apple-app-icon.js` checks the result.

**Where it came from:** the brand kit made outside the repository at `Build Infrastructure/Cache/ihymns-brand-drafts/final-candidate-hymn-board/` (copy in `Releases/ihymns-brand-drafts/`): `icon/app-icon-candidate.svg`, `static/mark-static.svg`, `static/reveal-static.svg`. The scripts that make those SVGs are in that folder's `_source/`.

**Letters:** every letter is an outline path. No font file is bundled or needed. The outlines come from Bitter SemiBold (copyright 2011 The Bitter Project Authors, SIL Open Font Licence 1.1, `OFL-Bitter.txt`). The licence notice is also in `LICENSING.md` (Apple app table).

**Colours** (adjustable later): board `#7a1f3d`, slot `#4d0a22`, cards `#fff6f0`, ledge `#e3a99f`, icon ground `#fff6f0`.

The animated opening is drawn in code by `IHOpeningView` (IHDesign). Its shapes are `IHOpeningArtwork.swift`, made by `Scripts/make-opening-shapes.py` from the kit's `svg/reveal-animated.svg`; the sound is `IHDesign/Resources/Audio/startup-sound.m4a`.

Not here: store pictures (made after the brand work, D-043).
