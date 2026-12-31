# Apple app icon in Apple's layered "Liquid Glass" format (#2274)

Written 2026-12-31 by an Opus planning agent. **Status (2026-12-31): steps 1 to 4 and step 6 are built** (D-220, D-221); step 5 is only partly done (unsigned builds and built-product checks), so this plan is not closed. The text below is the plan as written, when the app was unchanged. The trial icon beside this plan was compiled and drawn with Apple's own tools; nothing was run on a device or simulator.

**In short:** the app has the approved Hymn Board icon, but as flat pictures. Replace them on iPhone, iPad, Mac and Watch with one Icon Composer file (`AppIcon.icon`): separate layers that Apple's system lights, shades and recolours itself. Vision and Apple TV cannot use that file, so each gets a layered picture stack made from the same artwork. No new logo.

Decisions followed, not re-asked: D-031 (one identity), D-054 and D-057 (Hymn Board, colours adjustable), D-043 (store pictures come after the brand work).

Trial files: `docs/plans/apple-app-icon-2274/AppIcon.icon`, `preview-appearances.png`, `preview-colour-blind.png` (same folder).

## 1. What Apple supports (checked 2026-12-31)

Sources: Apple's "Creating your app icon using Icon Composer", "Configuring your app icon using an asset catalog", "Configuring your app to use alternate app icons" and Human Interface Guidelines "App icons" (change log to 28 October 2026).

| Platform | Format | Appearances |
|---|---|---|
| iPhone, iPad, Mac | `.icon`, square, 1024 | default, dark, clear light, clear dark, tinted light, tinted dark |
| Watch | the same `.icon`, masked to a circle, 1088 | one only; Apple says avoid a black background |
| Vision | picture stack in the asset catalog: a background plus one or two layers, 1024, masked to a circle | one only |
| Apple TV | picture stack, two to five layers, 400x240 and 1280x768, plus Top Shelf pictures; keep a safe margin, text on the top layer | one only |

- An `.icon` file has at most four groups. Clear and tinted share one set of greys, called "mono" in the app and `tinted` in the file.
- The system adds highlights, shadows and blur. The artwork must not contain any.
- **Older systems:** Xcode makes flat pictures from the `.icon` for systems before 26. Our minimum is 26.0 everywhere (`Config/Shared.xcconfig`), so this does not arise. Version 27 adds refraction, which 26 ignores; the trial does not use it.
- **App Store picture:** comes from the `.icon`, or from the stack on Vision and Apple TV. No separate upload picture.

**Colour-blind users: what Apple does and does not offer.** The six appearances above are the full list; none is a colour-blind one. We found no way for an app to supply a different icon when Colour Filters, Grayscale or Differentiate Without Colour is on (Apple's own forum has that question, unanswered). Those settings recolour the screen, including our icon. An app may offer another icon that the person picks inside the app; Apple shows a notice when it changes, so it cannot quietly follow a setting.

## 2. The design

Five drawings taken from `Brand/HymnBoard/icon-light.svg`, unchanged in shape, size and place, in three groups (front to back):

| Group | Layer | Default | Dark | Clear and tinted (grey level) | Glass |
|---|---|---|---|---|---|
| Cards | `5-letters` | `#7a1f3d` | `#7a1f3d` | 0 | no |
| Cards | `4-cards` | `#fff6f0` | `#fff6f0` | 1.00 | yes |
| Ledge | `3-ledge` | `#e3a99f` | `#f0b7ae` | 0.95 | yes |
| Board | `2-recess` (slot and two lines) | `#4d0a22` | `#7a1f3d` | 0 | no |
| Board | `1-board` | `#7a1f3d` | `#f0b7ae` | 0.75 | yes |
| Background | (set in the file) | `#fff6f0` | `#1a0d12` | the system's own | |

Default and dark colours are exactly those the current icons use. Letters and recess have glass off so they stay crisp. The Board group is 35% see-through in default and dark (the soft fade towards its foot) and solid in clear and tinted, where the fade cost too much contrast. Shadow: neutral, 50%.

**Vision:** Back = cream; Middle = board, recess, ledge; Front = cards and letters.
**Apple TV:** the same three layers, replacing today's two, so cards float above the board. Top Shelf pictures stay as they are.

### Does it work without colour?

The design is read by shape (a gabled board, two cards, the letters i and H) and by light against dark. Brightness contrast measured on the trial renders (3:1 is the usual minimum for graphics):

| Appearance | Board / background | Card / slot | Letter / card |
|---|---|---|---|
| Default | 9.5 (4.8 at the faded foot) | 12.2 | 9.7 |
| Dark | 10.8 (6.2) | 10.9 | 9.7 |
| Clear light | 2.9 | 4.1 | 3.9 |
| Clear dark | 7.8 | 13.2 | 12.5 |
| Tinted light | 2.9 | 4.2 | 4.0 |
| Tinted dark | 3.0 | 4.6 | 4.6 |

Default and dark were also drawn as seen with the three main kinds of colour blindness and in grey: every pair stayed at 4.6 or higher. **Limits:** 2.9 in the two light "mono" looks is just under 3:1; the board also has a bright edge and shadow there, and the cards and letters carry the icon. The tint test used one tint colour, and the drawing tool has no wallpaper, so clear and tinted results on a real Home Screen will vary.

The app already has a colour-blind setting (`IHCVDMode`) for its screens. It does not and cannot change the icon by itself.

## 3. What was proved without the Icon Composer window

- Icon Composer is installed inside Xcode 27.3. An `.icon` is a folder: `icon.json` plus `Assets/*.svg`. It was written by script.
- The drawing tool is `/Applications/Xcode.app/Contents/Applications/Icon Composer.app/Contents/Executables/ictool` (`--export-image --output-file F --platform iOS|macOS|watchOS --rendition Default|Dark|ClearLight|ClearDark|TintedLight|TintedDark --width --height --scale [--tint-color --tint-strength] [--design-generation 26|27]`). **`xcrun ictool` is a different tool without this option.**
- Asset compiler, trial `.icon`: iPhone/iPad, Mac and Watch all compile without errors.
- **Vision with only the `.icon` compiles to no icon at all, with no error.** So the stack is required.
- A throwaway project with one target for iPhone, Mac and Vision, holding both `AppIcon.icon` and an `AppIcon.solidimagestack`, built for all three. iPhone and Mac took the `.icon`; Vision took the stack.
- The three-layer Apple TV stack and an extra pickable icon also compile.

## 4. Build steps

Each step is one commit. Steps 1 to 4: Sonnet, medium effort. Step 5: Opus, high effort. Use a worktree; `iHymns.xcodeproj` may hold someone else's changes, so check `git status` before step 2 and stop if it does.

**Step 1: artwork and script.**
- Copy the trial to `appApple/Brand/HymnBoard/AppIcon.icon`. One copy, used by both the app and the Watch.
- In `Scripts/make-icons.sh`: generate that `.icon` from `icon-light.svg` (same fills as section 2); generate `AppIcon.solidimagestack` (Vision, 1024, idiom `vision`, scale `2x`) in the iHymns catalog; make the Apple TV stacks three layers; stop making `AppIcon.appiconset` and the Mac sizes.
- **Fix the wipe:** the script starts with `rm -rf` on whole catalogs, and would delete `LaunchLogo.imageset` and `LaunchBackground.colorset`, which `make-launch-screen.sh` owns. Delete only the icon folders it writes.
- Remove the two old `AppIcon.appiconset` folders in this commit (they are generated, and stay in git history).

**Step 2: Xcode project.** Add one file reference (`lastKnownFileType = folder.iconcomposer.icon`, path to the Brand copy) and put it in the Resources step of `iHymns` and `iHymnsWatch`. Keep `ASSETCATALOG_COMPILER_APPICON_NAME = AppIcon`. No change to `iHymnsTV`. If the Watch catalog is left empty, keep it (harmless) rather than unpicking the project.

**Step 3: guard `tests/test-apple-app-icon.js`** (list found from the tree; break each rule once to prove it can fail):
- every target that names `AppIcon` has the `.icon` in its Resources, and every target that lists Vision also has a `solidimagestack` of that name;
- no `AppIcon.appiconset` remains;
- every `image-name` exists, no unused SVG, no more than four groups, each layer has default, dark and tinted fills;
- SVGs contain only paths and rectangles (no text, filter, gradient or shadow), and the shapes equal those in `icon-light.svg`;
- letters against cards, and board against background, are at least 4.5:1 in the default and dark fills;
- `make-icons.sh` never deletes a whole catalog.

**Step 4: documents.** `Brand/HymnBoard/README.md`, `CHANGELOG.md`, `appApple/WHATS-NEW.md` ("The app icon now follows your light, dark, clear and tinted icon style"), the stale "no app icon" passages in `Provisioning-Runbook.md` and `Local-Builds.md`, `docs/HANDOFF.md`, a decision record for the owner's request and answers, and comments on #2274 and #2100. #2100 ("no app icon") can close once step 5 passes.

**Step 5: check.**
1. Run `make-icons.sh` twice; the second run must change nothing, and the launch pictures must survive.
2. Unsigned builds for iPhone (with Watch), Mac, Vision and Apple TV: no icon warnings.
3. On each built app run `assetutil --info Assets.car`: `IconImageStack` for iPhone, Mac and Watch; `SolidImageStack` for Vision; `ImageStack` for Apple TV.
4. Export all six appearances for iPhone and Mac plus the Watch, at 1024, 60, 40 and 29 pixels, for both design generations (26 and 27); look at every one, and repeat the contrast table and colour-blind simulation.
5. If a throwaway simulator is allowed: Home Screen pictures in each style with a light, dark and busy wallpaper. Never use a personal simulator or device (Keychain rules, D-040).
6. All Apple guards pass. Package tests are not affected.

**Step 6, only if the owner says yes to question 2:** `AppIcon-HighContrast.icon` (same shapes, near-black on white, and white on black in dark), `ASSETCATALOG_COMPILER_ALTERNATE_APPICON_NAMES = AppIcon-HighContrast`, and an "App icon" row in Settings, Appearance, on iPhone and iPad calling `setAlternateIconName`. The choice stays on the device and is not synced. Apple TV, Mac, Watch and Vision keep the standard icon.

## 5. What cannot be checked without devices, and what only the owner can do

- The live effects: highlights moving with the phone, glass over a real wallpaper, the Apple TV tilt, the Vision depth, the Watch face grid.
- How the icon looks with Colour Filters, Increase Contrast or Reduce Transparency on.
- That App Store Connect accepts the upload and shows the right store picture (first TestFlight build).
- By hand, optional: open `AppIcon.icon` in Icon Composer (Xcode menu, Open Developer Tool) and adjust. The settings here are my starting point; a change saved there must be copied into `make-icons.sh`, or the script will undo it.

## 6. Questions for the owner

1. **Finish of the board.** (A) Soft glass: the board fades slightly towards its foot. (B) Solid burgundy: exactly the brand colour everywhere, with glass edges only. **Recommended: A**, because it is closest to the Icon Composer look asked for, and still reads clearly. Does not block; A is built unless told otherwise, and changing it is one number.
2. **Extra high-contrast icon.** Apple has no colour-blind icon style. The standard icon already reads clearly without colour. (A) Also offer a black-and-white icon people can pick in Settings on iPhone and iPad. (B) Standard icon only. **Recommended: A**, as a small later step, because the request names a colour-blind mode and this is the only way Apple allows one. Does not block steps 1 to 5.
