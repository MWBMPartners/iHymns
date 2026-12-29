# What's New in iHymns

Friendly, plain-language notes about recent updates — what changed for **you**,
with none of the behind-the-scenes technical detail.

> This file is the source for the in-app **What's New** page. Write every entry
> for an ordinary worshipper or worship leader: describe what they can now *do*,
> not how it was built. No file names, code, version internals, database tables,
> or issue numbers — those live in `CHANGELOG.md` for developers. Keep the same
> `## <version> — <date>` heading style and `- ` bullets so the app can display
> it. See `.claude/whats-new-style.md` for the full house style.

## 1.4.0 — 28 September 2026

- The previous version of the Song Editor has been retired. Old bookmarks open the current editor.
- Locked songs stay locked however you reach them, and if the site cannot check whether a song's words may be shown, it now keeps them hidden and asks you to try again.
- Song Editor fixes: restoring an old copy now tells you exactly what it does not include and shows its words; splitting or merging sections no longer moves names or languages onto the wrong lines; some chord saves that failed now work.
- For administrators: Scan Import is much better at telling the hymns in a scanned book apart and finding their numbers.
- In the Song Editor you can once more download the songs you tick as one file with every detail about them. The file is for keeping; it cannot be imported back.
- For song editors: after saving you are reminded if a song has no sections or an official song has no number.
- For song editors: Paste & Reflow can join a section onto the one above, or split one at the cursor.
- For song editors: the Preview now shows a song in the order it is sung, with choruses set in and the writers and copyright underneath.
- Locked songs no longer show a line of their words in search or Song of the Day.
- For song editors: a song can no longer be saved without a title.
- For song editors: the oldest entry in a song's history can now restore the version from before that change.
- For song editors: the history of a song now keeps the original from before its first change, so you can go back to it.
- Statistics services are now off until you accept them, and Decline switches all of them off. With Do Not Track on you are not asked, and limited statistics may load unless you decline. They never receive your search words or your favourites.
- Where some words are locked, search no longer looks inside them, and a restricted song shows no words in apps or exports either.
- A song whose words are locked no longer shows Chords, Present or Practice buttons that do nothing.
- Copying or saving a set list as text no longer names a song that is not available to you.
- A shared song link no longer shows the first lines of a song whose words are locked or not available.
- A printed set list no longer names a song that is not available to you.
- A song whose words are locked no longer offers a Show translation button.
- The analytics question now says plainly what the analytics services receive.
- On a phone with a notch, Present keeps the words and buttons clear of it.
- Joining a live session that has only just started now shows the first song straight away.
- ProPresenter files now name translators, and keep other details such as arrangers, tune and key in the presentation's notes. Importing such a file brings the people and the tune back.
- You can choose to have the songbook and song number put in ProPresenter's Album box.
- A song now gets the same ProPresenter file name however you export it.
- ProPresenter files made from any screen now receive the same song details.
- Importing a ProPresenter song no longer repeats the copyright year.
- ProPresenter files now include each song's copyright holder and year.
- Files made from the older song editor show writers' and artists' names properly.
- The privacy page now says plainly what is still recorded when your browser asks not to be tracked.
- Song requests are no longer marked as English when you have not said what language the song is in.
- Translations and romanised lines added under a song's lyrics now show on the song page.
- Tapping now feels more like an app: buttons dim as you press them, and pressing and holding a bar no longer highlights its text.
- Downloading songbooks for offline use shows truer counts and progress, and the Download All button no longer gets stuck when you are on mobile data with "Wi-Fi only" chosen.
- Tapping a button twice in a row no longer zooms the page on iPhone and iPad.
- On phones, tall menus and boxes no longer run underneath the browser's toolbar.
- On phones with a notch or a home bar, pop-ups, banners and on-screen buttons now stay clear of them.
- A downloaded songbook file is now named after the songbook, not just after the file type.
- In Present, a long verse is now split over two or more slides instead of running off the top and bottom of the screen, and the slide name no longer includes the language label.
- Joining a church’s live service on your phone no longer wrongly says the song is not available when the church is allowed to show it.
- If some songs cannot go into a file you are exporting, you are now told how many and why, before the file is saved.
- Importing from ProPresenter now keeps the artist.
- Slide notes now travel with ProPresenter files: imported notes are kept, and notes are included when an editor exports a song.
- Importing from ProPresenter now tells you when a part with no words (such as an interlude) was not kept, and shows fewer needless warnings.
- ProPresenter downloads can now start with a title slide (and an empty slide after it), and you can pick a look: large bold, coloured sections, words at the bottom, left aligned, or iHymns indigo. Your choice is remembered.
- After a ProPresenter download you are told how to open it, and if a background picture could not be added. Songbook bundles and playlists are marked "Experimental" for now.
- ProPresenter playlists from a set list now follow your own running order for each song, even when you sing one twice, and you can choose how many lines go on a slide.
- When importing with “skip existing” ticked, a song is now only skipped if the book already has that exact title (capitals and punctuation aside), not just a similar one.
- Importing from ProPresenter now puts a numbered song into the matching songbook when you already have it, and no longer creates odd songbooks from words in a file name.
- ProPresenter 7 downloads now keep your song's own running order, including a chorus that repeats.
- **More ways to get songs out of the Song Editor** — Editors can now download one song, or a whole songbook, as an iHymns file that can be imported again, and can export a whole songbook in one go with the new **Export songbook** button. Proclaim and EasyWorship exports are marked **Experimental**: please check them in that program before relying on them.
- **Clearer messages when an import file is too big** — The import page now shows the largest file it can really take, and says plainly why a file was refused.
- **Two church service extras, switched off for now** — Showing a song's words on the church's big screen, and running a service from one of your set lists, are built but stay off until your site's administrator turns them on. Nothing changes for anyone until then.
- **Church admins can manage their church's venues** — If you are an admin or owner of a church, you can now open **Venues** yourself to add, change or remove your own church's venues and service times, with no need to ask an iHymns administrator. You only ever see and change your own church. Service leaders still cannot open it, and looking up an address for a venue now works for church admins too.
- **A reminder on copyrighted songs** — Under the words of a song that is still under copyright, and beside its sheet music, the song page now says: please don't copy or share it without permission. It is only a reminder: nothing is blocked, and a song (or its sheet music) that is marked as public domain shows no reminder.
- **One set of names for going live** — Starting a quick session from a song is now always called **Go Live**, and a church's own service (with a code on the big screen) is called a **church service**. Everyone who follows has one button to look for: **Join live**, on the home page, on every song and on the big screen. The admin pages now sit under a menu group called **Live**. "Service mode" is now the name of the set-list screen only.
- **Volunteers can lead a church service** — A church admin can now mark a member as a **Service leader**. A Service leader can start, control and end their own church's services, and nothing else: they cannot change settings, manage people or run another church's service. Take the mark away and the access ends straight away.
- **Church services now run as long as they need to** — A church service without a set time runs for 2 hours (the leader can choose another length), and one set up early is no longer cut short. If the leader is still going when the planned end arrives, the service carries on and only closes after 30 quiet minutes. The leader sees when it ends and can tap **Add 30 minutes**; everyone following gets a warning shortly before the end instead of being dropped. A leader whose phone falls asleep no longer ends the service for everybody, and a poor connection no longer shuts the leader's controls — they say a change was not sent and try again.
- **Clearer help when a join code does not work** — Joining a live session or a church service now tells you exactly what went wrong: a code of the wrong length, a letter or number codes never use, a church service code typed into Go Live (or the other way round), a code that has expired, or a service that has already ended. A church service code typed into the Go Live box now takes you to the service instead of just failing. A whole congregation joining from one wifi network is no longer blocked part-way through.
- **Saving a songbook carries on where it stopped** — On the website, saving a whole songbook for offline use now remembers which songs are already saved. If your browser stops it part-way, or you close the page, it picks up from the next song the next time you open iHymns, instead of starting again. It also now says which songbook it is saving.
- **See and control a songbook download from any page** — While a songbook is being saved for offline use, a slim bar at the bottom of every page shows how far it has got, with **Pause**, **Resume** and **Cancel Download**. Cancelling keeps the songs already saved and tells you how many (for example "412 songs kept"), with a **Remove** button. A new setting, **Downloads on mobile data**, lets song words download on any connection while audio and sheet music wait for Wi-Fi (the usual choice), or lets everything download on mobile data, or keeps everything to Wi-Fi. Some browsers, such as Safari and Firefox, cannot tell iHymns which connection is in use, so there the choice cannot be applied.
- **Saving a songbook for offline use, and two new switches** — The bar tells you to keep iHymns open while a songbook downloads. If you close it part-way, the download carries on from where it stopped the next time you open iHymns (the website does not carry on by itself once closed). In Settings, under **Offline and this device**, there are two new switches, both off until you turn them on: **Tell me when a download finishes** (your browser asks permission only when you turn it on) and **Let iHymns update the download card on my phone's Lock Screen** (for the iPhone and iPad app; the website only remembers your choice for now).
- **Empty songbooks stay out of sight** — A songbook with no songs you can see is no longer listed in the apps, and a web link to one now says it is not available, the same as a songbook that does not exist.
- **The screen stays on while you read a song** — On iPhone, iPad and Mac the screen no longer dims while a song is open, and a new switch in Settings, **Keep Screen Awake on a Song**, lets you turn that off. On the Mac, the **View** menu has **Bigger Text**, **Smaller Text** and **Actual Size** for the words of a song. On Mac and iPad, Compare, Share and Save for Offline now sit in the song's button bar.
- **Show on TV is always there** — The **Show on TV** button is now on every song, even before you have paired a TV; tapping it explains what to do and takes you to pairing. Tap the little "now showing" bar at the bottom to open the full TV remote. If you have no Apple TV, switch the button off in Settings.
- **Buttons step aside while you read** — On iPhone and iPad the buttons under a song slide away as you scroll down through the words and come back when you scroll up or tap. Turn this off in Settings with **Hide Buttons While Reading**. They never hide while VoiceOver is on.
- **One "Aa" button for reading songs** — On iPhone, iPad, Mac and Apple Vision, tap **Aa** on a song to change the text size, the letter style (Plain, Book or Dyslexia-Friendly), the space between lines and whether chords show. You can also pinch the words to make them bigger or smaller. Words now start a little larger, follow your phone's own text size, and use plain letters unless you choose Book. The song buttons are now Aa, Favourite, Add to Set List and Show on TV, with Compare, Save for Offline and Share under the **...** menu.
- **Songs open with the words first** — On iPhone, iPad, Mac and Apple Vision a song now shows its title once, in full, with its number, songbook and writer on one line underneath. The words come next, with the copyright line right under them, and the other details wait at the end under **About this song**.
- **Clearer saving on iPhone, iPad, Mac and Apple Vision** — Favourites and set lists now follow your account more simply. Signing out always asks first if something has not reached your account yet. If you keep items only on the device, they stay there and are never sent anywhere; you can add them to your account later from Account. A set list that is too large for your account says **Not saved** and why, and the status line says **Connecting to your account** while the app signs in. If you share a device, your theme and reading settings are your own: where your settings are kept in your account, the next person to sign in sees theirs.
- **A short opening when iHymns starts** — On iPhone, iPad, Mac, Apple Vision, Apple TV and Apple Watch, iHymns now opens with a short animation of the hymn board: the i and H cards slide into place, the name appears, and the board lifts away to show the app. It plays once each time the app opens and lasts about two and a half seconds, and you can tap (or press Select or Play/Pause on Apple TV) to skip it. If you use Reduce Motion, you see a still picture that fades instead. In Settings you can switch **Show opening** off, or switch **Opening sound** on for a soft chime (it is off unless you turn it on, follows your silent switch, and never stops other audio).
- **Delete your account in 30 days, and change your mind** — In Settings, under Your data, **Delete my account** now lets you choose **Delete in 30 days** or **Delete now**. Choosing 30 days signs you out everywhere straight away and keeps your account for 30 days. If you sign in again before then, the deletion is cancelled and we tell you so. If we have your email address we send a reminder 3 days before. While the deletion is waiting, your public page and picture are hidden. A site's team can also cancel a waiting deletion for you if you ask them to.
- **Getting back in when you have no email address** — If your account has no email address, you can now say, once, that a church you belong to may help you back in if you forget your password. In Settings, under Security, **Who can help me back in** shows your answers, lets you change them, and lets you cancel a waiting link. An administrator you have said yes to can make you a link that works once, for one hour; they have to prove who they are first, and you get a notice when it is made and when it is used. Each link can be used once, and asking for a new one replaces the old one.
- **Report a public profile page, privately** — Every public profile page now has a **Report this page** link. It opens a short form where you pick a reason, and can add a note and an email address if you would like a reply. Your report goes only to the site administrators. It is not shown on the page, and the person whose page it is never hears about it.
- **An optional public page about you** — In Settings, under Account and Public profile, you can now switch on a small public page with your name, your picture and the shared set lists you choose to show. It is off until you switch it on, and you pick the name in its address (please don't use your sign-in name). Your email address is never shown, search engines are asked not to list it, and you can switch it off again at any time.
- **Your picture** — Your round picture is now your initials on a colour, drawn on your own device, so nothing about you is sent to anyone. In Settings, under Account and Picture, you can instead **upload a photo** (you crop it to a circle first; JPEG, PNG or WebP up to 5 MB), or choose Gravatar, Libravatar or DiceBear, each of which is told a scrambled form of your email address. If you never chose a picture, you now simply get your initials rather than a Gravatar. You can remove your photo at any time, and it is deleted when you delete your account.
- **Take charge of your viewing history** — In Settings, under Privacy and history, you can now **pause history**: while it is on, the songs you open are not added to your Recently Viewed list, and your name is not kept against them (a song still counts the visit in its totals). You can also **clear history** in one go, and on the home page each recent song has its own **remove** button. If you are offline when you clear or remove something, it is sent to your account as soon as you are back online, and signing out will warn you if it has not gone through yet.
- **Hear back about a song you asked for** — When you ask for a song, you can tick **Tell me when this changes** (it is off unless you tick it, and needs an email address). Each time the curators change the status of your request or leave you a message, we email you once; if you are signed in you also get a notice under the bell. In **Your requests** you now see the curators' message, a small **Updated** mark until you have looked at it, and an **Open song** link once the song is added, as long as you are allowed to see that song. The curators' own working notes stay private.
- **Settings is now one page, and every setting says where it applies** — Settings used to hide half its choices behind two tabs. Now it is a single page with a row of links at the top that jump to Account, Security and devices, Sync, Appearance, Reading, Search and home, Offline and this device, Notifications, Privacy and history and Your data. Next to every setting a small label says in words where it applies: **This device only**, **Follows your account**, or, while you are signed out, **Follows you when you sign in and sync is on**. Nothing about your settings has changed, and your old bookmarks to the Profile and App tabs still take you to the right place.
- **Make an account, or get back into one, from the app** — On iPhone, iPad, Mac and Apple Vision, the sign-in screen now has **Create an account** and **Forgot password?**. Creating an account says what you get and asks for an email address, so that we can email you a link if you ever forget your password. Forgot password asks for your username or email and tells you a link is on its way. The link opens a page on the iHymns website, in your web browser, where you choose a new password; then you come back to the app and sign in. Both screens read aloud with VoiceOver and follow your text size.
- **Change your name, email, password and picture from the app** — On iPhone, iPad, Mac and Apple Vision, Account now has **Edit Profile**, **Profile Picture** and **Change Password**. Changing your email asks you to prove it is you, and the new address shows as not confirmed until you open the link we email to it. Changing your password signs your other devices out, but this one stays signed in. For your picture you can use your initials, a photo you choose (the app never sees the rest of your photo library), or an outside picture service if you pick one. Everything reads aloud with VoiceOver and follows your text size.
- **Download your data, and follow your song requests, from the app** — On iPhone, iPad, Mac and Apple Vision, Account now has **Download My Data** and **My Requests**. Download My Data fetches one file with your account details, favourites, set lists, settings and history, then lets you share or save it (a save panel on the Mac). It never includes passwords, sign-in codes or keys, and the app deletes its own temporary copy as soon as you finish or cancel. If part of the file was too large to fit, the app says so. My Requests lists the songs you asked us to add, what happened to each, a dot on the ones with news, and an **Open Song** button once a song has been added. Both read aloud with VoiceOver and follow your text size.
- **A proper home screen on Apple TV** — The TV app now opens on Home, with rows of big tiles: the song you showed last, today's song, your songbooks in their own colours, and what was shown lately. Press a tile and the words go on the screen. Songs you are not allowed to see never appear. A switch in Settings, "This is my own TV", lets your own TV also show songs you opened on your other devices; it is off by default so a TV in a hall never shows your reading to the room.
- **Ask Siri to find a hymn by some of its words** — Say "Search iHymns" and then some words from the hymn, or find a song in iHymns. If one hymn matches it opens; if several match, the Search page opens with your words filled in so you can choose. It looks at titles and numbers first, then the words inside hymns. It also works with no signal, using the hymns saved on your device. A "Show on the TV" action is there too; for now it tells you no TV is connected.
- **Use your phone as the Apple TV's remote** — With your phone paired to the TV, the iHymns app on the phone can now list the sections of the song on screen, show a short preview of the words, let you type a song number, search by some of a song's words, and play through a set list in its order. It asks before it replaces what is on screen or skips a song.
- **The Apple TV rests quietly when no one is using it** — While a song, a blank screen or a logo is up, or while you follow a service, the TV is kept awake. After about five minutes with nothing chosen it shows a quiet iHymns screen with no song names, and any button brings it back. A song left up for four hours with nobody touching anything is let go, so the TV can rest.
- **VoiceOver, Larger Text and high contrast on the Apple TV** — Every Apple TV screen now speaks the current section and reads the words when asked, and the section strip appears by itself when VoiceOver is on. Larger Text makes the words bigger in steps, and high contrast follows your TV's Increase Contrast setting or a switch in Settings.
- **Sign in your TV from your phone with one tap** — When the Apple TV shows its sign-in screen, it now offers "Ask your iPhone" if that phone is already paired with the TV. Your phone shows "Sign in Church Hall TV as Ruth?" and the code to check against the TV. Tap Approve and the TV signs in a few seconds later, with no typing on the TV remote. Nothing is approved unless you tap, and "Not now" tells the TV no.
- **You decide whether the favourites and set lists on a device go into your account** — If you saved favourites or set lists before signing in, you are now asked when you sign in: "This device has 12 favourites and 2 set lists that aren't in your account. Add them?" Choose **Add to my account** to copy them in, or **Keep only on this device** to leave them out. Closing the box adds nothing. Nothing is sent until you answer. Items you keep only on the device are put aside while you are signed in and come back when you sign out. Your custom tags and recently viewed songs follow the same answer.
- **Undo when you delete a set list or a favourite, and a "Recently deleted" place for set lists** — Delete a set list or take a song out of your favourites and a message now says "Deleted … Undo" for ten seconds; press Undo (or Control-Z, Command-Z on a Mac) and it comes straight back. You are no longer asked "are you sure?" for a single set list or favourite (taking out *all* your favourites still asks). If you are signed in, deleted set lists are also kept for 30 days under **Recently deleted** on the Set Lists page. Tap **Restore** and the list comes back as a new set list with the people it was shared with, its schedule and its share links; a link you had switched off stays switched off. Set lists that reached their expiry date show there too, marked "Expired", and come back with no expiry. **Delete for good** removes one for ever. If you are not signed in you still get Undo, but Recently deleted needs an account because the copies are kept there.
- **When a set list is changed in two places, the newest change now wins — and nothing is lost** — Before, if you edited a set list on your phone while a change from somewhere else had already reached your account, your phone's edit was turned away. Now the newest change wins, and the copy it replaced is kept. You'll see: "This list was also changed on another device. The newest version was kept. See earlier versions." A new **Earlier versions** button on each of your set lists (next to Share) lists the kept copies — including copies saved before a collaborator or someone with an edit link changed your list — with a **Preview** and a **Use this version** button. Using a version saves what the list says now first, so you can always come back. Up to 20 copies are kept per list, each for 30 days. This needs an account; ordinary saves you make yourself don't create versions.
- **You can see whether your changes have reached your account** — When you are signed in, a short line in the account menu and in Settings now tells you where things stand: **Synced 2 min ago**, **3 changes waiting**, **Offline**, or **Couldn't sync** with a **Retry** button. If saving to accounts has been paused on the site, a notice says **Saving is paused. Your changes are kept on this device.** and goes away by itself when saving is back. Screen readers are told when the line changes, but not every minute.
- **A clearer way to sign in or join** — Signing in and making an account are now two separate steps. Making an account tells you what you get (your favourites and set lists on every device, sharing, and updates on song requests) and asks for an email address, with the reason beside it: so we can email you a link if you forget your password. **Forgot password?** is always there on the sign-in screen. Tap **Email me a link**, open the link, and choose a new password; there is no code to copy and paste any more. If your account has no email, ask your church admin. Accounts you already have are not changed.
- **An email when something important changes** — If your password, email address or username changes, we now email you. The email has a **This wasn't me** button. If the change was not you, press it: we sign you out everywhere, put your earlier email address back if that was what changed, and email you a link to choose a new password. If it was you, there is nothing to do. The button works once, for 7 days.
- **Page through your set list on iPhone and iPad** — In the iHymns app, open a song from a set list and a strip along the bottom shows "Song 3 of 7", what comes next, and big Previous, List and Next buttons. Swipe sideways to change song (you can switch this off in Settings), and the screen stays awake while you lead.
- **Follow a service from your own phone** — When your leader runs a set list as a service and you join their live session, a strip at the top tells you where they are, such as "Song 3 of 7 · Next: Amazing Grace". If your app may not show the next song's title, it says "Next: song 4 of 7" instead. When the leader is on a step that is not a song, such as Prayer, your screen shows the step's name in large letters with "Step 4 of 7". An **Order** button shows which steps are done and which is now; leaders can turn it off with **Show the order to people following** in their List.
- **Ready for Worship** — Before a service, tap **Ready for Worship** on your set list (or in the **List** during a service) to see whether every song is saved on your device, so it still works with no signal. Each song says **Saved** or **Not saved**, and one button saves the ones that are missing.
- **Whole service on one page** — While a service is running, tap **List** and then **Whole service on one page** to print or save every song, with its words, together with a heading for each step such as Prayer or Sermon, as one flowing page. You choose the layout first, the same as when you print a song. A song your account is not allowed to print is listed as not available.
- **Private notes on your songs** — Write a note against any song in your own set list (for example "Key of G, lead in on line two") with the note button on the song. During a service a **Notes** button appears for songs that have one. Only you can see your notes: they are never shown to people following along, in share links or to anyone else who edits the list. They go with your set list to your other devices and are included when you download your data.
- **Prayer, Sermon and other steps in your service** — If your set list came from a service plan, the steps that are not songs (Prayer, Scripture, Sermon, Offering…) now appear in your running service as their own screens, with the step's name in large letters. They count in "Step 3 of 9" and you move on with the same Previous and Next buttons, swipe or pedal. "Show on screen" puts the step's name on the projector. A song that is in your set list but in none of the plan's steps runs after the last step, and Start service tells you which ones.
- **Present carries on through your service** — While a service is running, pressing Next after the last part of a song in Present shows a short "Next song: …" title slide. Press Next once more and Present moves to that song and opens itself again, so the projector never has to be set up again between songs.
- **Service mode for set lists** — Tap **Start service** on a set list (or tap any song in it to start from there) and the screen is set up for leading: a strip across the top such as "Sunday Morning · Song 3 of 7 · Next: Amazing Grace", large Previous and Next buttons showing the song titles, and a **List** button that shows the whole running order so you can jump to any song. If you wander off to another page, a **Back to service** strip takes you straight back. **End service** asks you first, remembers your place, and lets you **Resume service** from the set list any time until the end of the day.
- **Pedal and keys that are safe in a service** — While a service is running, a foot pedal, a clicker, Page Down, Space and the arrow keys now scroll the song a screenful at a time. At the end of the song the first press shows "End of song. Next: … press again", and only the second press moves on, so a stray press can no longer take you off your words. The Previous and Next buttons and a swipe still change song straight away. You can go back to verse-by-verse jumping in Settings.
- **Your set list keeps up with changes, and tells you when it ends** — If the order of a set list is changed on another device while you are singing from it, you stay on your song and see a short note such as "Order changed: Next is now Amazing Grace". Pressing Next on the last song now shows an "End of the set list" screen instead of doing nothing. The Previous, Next and Leave buttons are bigger and easier to tap, a song's full title fits on two lines, and your screen stays awake for as long as you are following a set list, even on the set list page.
- **Swipe and arrow keys follow your set list** — While you are following a set list, swiping sideways or pressing the left and right arrow keys now moves to the previous or next song in your set (not the songbook's neighbouring song), and only one pair of Previous and Next buttons is shown. The arrow keys work for set lists even if keyboard shortcuts are switched off, and a song that appears twice keeps the right place.
- **Your changes wait until you press Save** — When you edit a song, tune, publisher or work, nothing is stored until you press Save (or Ctrl/Cmd+S). If you try to leave with unsaved changes you are asked first, and a copy is kept privately on your device in case your browser closes. A new song is only created when you first save it.
- **Undo a delete** — After you delete a musician, tune, publisher, link or credit, an Undo button stays on screen for 10 seconds.
- **Times in your own time zone** — Times are shown in your own time zone, with the zone name beside them.
- **One look for questions** — Questions such as "Are you sure?" now appear in the app's own tidy box instead of a plain browser pop-up.
- **Your place is kept on iPhone Duo** — The song you tapped stays on screen when you open or close the phone, and when you leave the app and come back (but not after you force-quit it). On a closed phone, Back takes you to the list and forgets the song; on an open phone, Back takes you to the songbook's songs and keeps your place.
- **Show words on a projector or TV** — On iPhone and iPad, tap More at the bottom of a song, then Show on Screen, to put the words on a projector, TV or AirPlay screen while your phone becomes the remote. Only confirmed public-domain songs can be shown this way.
- **Two windows on iPad and iPhone Duo** — Tap More, then Open in New Window, to read a different song or a set list beside the first.
- **Tidier Settings on a phone** — The four theme buttons now sit in a neat
  two-by-two grid, and each songbook in your offline list keeps its download
  and remove buttons side by side instead of the remove button dropping onto a
  line of its own.

- **Shared computers keep your songs private** — If someone else signs in on
  the same computer after you, your saved songs, set lists and history are no
  longer mixed into their account. They are put safely aside and come back if
  you sign in again.

- **Your language choice survives signing in** — If you picked a language
  before you had an account, signing in for the first time no longer throws
  that choice away.

- **Settings changes stick** — Changing a setting and then moving to another
  page, or changing two settings at nearly the same moment, no longer undoes
  one of them.

- **Searches are no longer linked to you** — When you search, iHymns no longer
  keeps a note of who searched. Clearing your history now also takes your name
  off your past views without changing how popular songs look.

- **Signing out of a browser no longer silences your phone** — Signing out of
  a web browser, or removing it from your list of devices, no longer stops
  notifications arriving on your iPhone.

- **Set lists made on the web stay put** — A set list you make on the web is no
  longer lost when an older version of the iPhone app syncs.

- **Language choices that respect writing systems** — If you choose a
  language in one particular script, such as Chinese in Simplified
  characters or Serbian in Latin letters, the song lists no longer show you
  songs written in the other script, which you may not be able to read.
  Song of the Day now follows your full language choices too, just like the
  rest of the app.

- **Translations in regional forms and scripts** — A song can now be linked
  to a translation in a particular form of a language, such as Brazilian
  Portuguese or Chinese written in Traditional characters. Before, those
  links could not be saved, and a song in one of those forms could quietly
  drop out of another song's "Also in" list.

- **Languages called by their full names** — Wherever a song's language is
  shown, it now says "Portuguese (Brazil)" or "Chinese (Traditional)" rather
  than a short code such as "PT" or "ZH", which could not tell the two kinds
  of Chinese apart. The language's own name still appears beside it, and the
  original version of a song is marked as the original.

- **Your languages first** — If you've told iHymns which languages you read,
  the "Also in" list on a song page now puts those first, in the order you
  chose, then the original, then everything else from A to Z. Your language
  choices also keep the order you set, and can now be as specific as
  "Brazilian Portuguese".

- **A song with no known language is no longer labelled English** — New
  songs whose language nobody has given are marked "not known" instead of
  being filed as English, and they still appear whichever languages you
  filter by.

- **Right-to-left text the right way round** — A song written in a
  right-to-left script now runs right to left even when its language
  usually uses another script, and romanised text in a normally
  right-to-left language runs left to right.

## 1.3.0 — 30 August 2026

- **Searching from a link shows each song once** — Opening a search link,
  such as one someone shared with you, listed every matching song twice. It
  now lists each song once, says "Searching…" while it works, and tells you
  plainly when search isn't working right now instead of blaming your
  connection.

- **Clearer messages when something goes wrong** — If a page can't load, you
  now see what happened in plain words, with a **Try again** button. A shared
  set list that can't load on a weak signal now offers to try again instead
  of saying the link is broken, and pages with nothing to show yet say so
  instead of sitting blank.

- **Shared links show the right name** — When you share a song, songbook,
  writer or tune, the preview now shows its proper name, apostrophes and all,
  instead of the app's general title.

- **Easier to read and tap on a phone** — Very long song titles now wrap
  instead of running off the edge of the screen, the menu and song buttons
  are bigger to tap, and buttons use the iHymns purple throughout.

- **Your set lists and favourites now open with no signal** — If you'd
  already saved a set list or your favourites to your device, the pages that
  show them still would not open when you were offline. The information was
  there; the page was not. Standing at the front of a hall with no signal is
  exactly when you need your set list, so both pages now open without a
  connection, like the rest of the app.

- **Blank the screen between songs, and count down to the start** — While
  you're presenting a song full-screen, press **B** (or tap **Blank**) to
  black the screen out between items, and press it again to bring the words
  back. You can also pick a time from the countdown menu to show a "Service
  begins in…" clock before you start. Both controls used to live on a second,
  older full-screen view that didn't have arrow-key navigation — so pressing
  **B** did nothing at all in the view the **Present** button opens, and that
  older view's own button was the only thing anywhere that mentioned the key.
  There is now just one presentation view, with everything in it.

- **The screen stays awake while a song is on display** — A phone, tablet or
  laptop showing the words to a room used to dim and lock itself after a
  minute or two of nobody touching it. It now asks the device to stay awake
  while you're presenting, while a set list is playing, and on the projector
  screen — and lets go again as soon as you finish. If you glance at a message
  and come back, it takes the screen-on request out again rather than quietly
  giving up for the rest of the service. Some devices and low-battery settings
  can refuse; when that happens everything else works exactly as before.

- **No white flash when you open the app in a dark theme** — If you use dark
  mode, high contrast, or the colour-blind-friendly palette, the app used to
  show a white flash for a moment on every cold start and every time you
  opened it from your home screen. Your choice is now applied before anything
  is drawn, so the first thing you see is the theme you actually picked.

- **Songs written in another alphabet now show their sing-along spelling** —
  Where someone has added a Greek or Korean song's words written out in Latin
  letters, so you can sing along without reading the original script, those
  now actually appear on the song page. They were being stored and fetched and
  then dropped just before being shown, so nobody ever saw them. They're also
  clearly marked as what they are: the same words respelled, not a translation
  into another language, because those two mean quite different things.

- **Chords stay with the right words when a song is edited** — When a curator
  reordered the lines of a song, its chords could end up over different words;
  adding or removing a single line could wipe a section's chords altogether.
  Chords now stay attached to the line they belong to, however the song is
  rearranged.

- **Songs where different groups sing different lines** — Hymns and worship songs
  often mark parts for different groups: the women sing two lines, then the men,
  then everyone together. Until now those markings were stored as if they were
  words of the song, so screen readers read them out as lyrics and projectors
  displayed them as though they were sung. They are now recorded properly as who
  sings what, shown as a clear label above each group's lines, and announced
  correctly to screen readers. Songs with an echo — a short phrase answered back
  by another group — are handled too, as are songs sung in a round, where groups
  sing the same words starting at different times. If you import a song from
  OpenLP or a similar program that already records these markings, they now come
  across instead of being quietly dropped.

- **Shuffle now respects your chosen languages** — If you've picked the
  languages you read in Settings, the Shuffle button now only offers you
  songs in those languages. Before, shuffling from "All songbooks" could
  hand you a song in a language you'd filtered out. Songs that aren't
  marked with a language still come up, just as they do everywhere else in
  the app. If nothing at all matches the languages you've chosen, iHymns
  now tells you that's the reason, rather than just saying nothing is
  available.

- **Clearer colours and better keyboard/screen-reader support** — A pass
  through the whole app to make it easier to use for people with low
  vision or who rely on a keyboard or screen reader. Some admin buttons
  and status badges now use easier-to-read colours; several pop-up panels
  (the keyboard-shortcuts guide, presentation mode, song comparison, and
  the quick song-number picker) now properly keep your keyboard focus
  inside them and hand it back to where you were once you close them;
  browser tabs and page titles for songs, songbooks, themes, people,
  publishers, tunes and works now show the actual name instead of a
  generic label; the "Emphasise Links" accessibility option now adds an
  underline as well as colour, so links stand out clearly for everyone
  who turns it on; and dozens of smaller wording and labelling gaps were
  filled in across the admin area and the classic song editor.
- **Choose which sites appear in search engines** — Admins can now control
  whether each copy of iHymns — the live site, the beta preview, and the
  dev site — shows up in search engines like Google. The live site is
  listed as before; the preview and dev sites are now kept out of search
  results by default, so an in-progress version of a song page can no
  longer turn up in a web search. Each can be switched on or off from the
  admin Settings page, and the site itself keeps working normally either
  way — this only changes whether it's listed.

- **A guided helper for switching content locking on** — Turning on the
  setting that limits copyrighted songs to the right membership level is
  now a short, step-by-step guide instead of a bare switch: it explains
  what will change, shows you the numbers first (how many songs, how much
  audio and sheet music), checks that a licence is actually in place, lets
  you try it out on one real song before committing, and gives you a
  one-click way to undo it afterwards. The plain switch is still there if
  you'd rather flip it yourself.
- **A guided setup helper for connected services** — Admins can now turn on
  three optional extras — QR codes, bot protection on sign-up/sign-in forms,
  and the connected-apps switchboard — with a short, step-by-step guide
  instead of a bare settings form: what you'll need, where to paste it, and
  a built-in "test the connection" check before you're done, so you know
  straight away whether it's actually working. The full settings screen is
  still there if you'd rather set it up yourself.
- **The guided set-up helper now also covers email, Apple sign-in and
  webhooks** — the same step-by-step "what you'll need, where to paste it,
  test the connection" guide above now also walks admins through setting up
  the app's email service, Sign in with Apple, and outbound webhooks for
  partner systems. Each one finishes with a real check — a genuine test
  email, a check that the saved Apple sign-in key is valid, or a look at
  whether webhook delivery is switched on — so you know straight away
  whether it's actually working, without needing to hunt through a long
  settings form.
- **A guided walkthrough for getting a brand-new install running** — Setting
  up iHymns for the first time is now a short, friendly, step-by-step guide
  instead of one long checklist: connect the database, bring it up to date,
  see what starter content is already included, optionally connect a few
  extra services, and finish with a plain "yes, everything's ready" check —
  each step explained in everyday language along the way. The detailed
  setup page is still there if you'd rather do it yourself.
- **Clearer, higher-contrast text and buttons in the admin area** — Several
  warning and info messages, outlined buttons, and a few links in the admin
  screens were hard to read against a light background — pale yellow or
  pale blue text, and links that all but disappeared. They're now easier to
  read in Light mode, without changing how anything looks in Dark mode.
- **The guided setup screens are clearer for keyboard and screen-reader
  users, and safer** — In the step-by-step guides for turning on content
  locking and setting up the database, a few buttons now clearly announce
  what just happened instead of staying silent, a broken "undo" button in
  one of the guides now actually works, and the database setup page's
  buttons are better protected against being triggered from outside the
  app.
- **More of the app works properly with a keyboard and screen reader** —
  the tag pills in the favourites tag editor can now be reached and turned
  on/off with the keyboard (they used to be mouse-only); the "add custom
  tag" box, the "add tag" button, and the compare-with search box now
  announce what they're for; the link editor used on songs, songbooks,
  credit people and works pages now properly names its type, URL, note and
  "Verified" fields; and a couple of small icon-labelling glitches were
  fixed on the musicians page and the favourites list.
- **See your own notes and highlights on a song** — When you're signed in,
  you can now mark up any song's words just for yourself: colour-highlight
  a line, or attach a short note to a line or to the whole song. It's a
  private layer only you can see — nobody else looking at the same song
  sees your marks or notes.
- **Turn pages hands-free while you play** — If you use a Bluetooth foot
  pedal, or a MIDI foot controller plugged into your device, you can now
  step forward and back through a song's verses and choruses without
  touching the screen — handy when your hands are busy with an instrument.
  Works on a song page and in Presentation mode.
- **More ways to display chords** — Chords can now be shown as Nashville
  numbers or as Do-Re-Mi (solfège) instead of plain letters, a capo
  setting shows you the exact shape to play while the chord name stays
  correct for however the song actually sounds, an octave marker for
  singers reading an octave up or down, and — on a wider screen — an
  optional two-column layout that fits more of a song's chords in view at
  once. All are personal preferences that stick between visits.
- **Imports now keep a hymn's exact singing order** — Some worship-software
  files record a very specific order to sing a song in — perhaps a chorus
  that repeats between verses, or a verse that's meant to be skipped.
  Importing a song like that now keeps its intended order instead of just
  listing its sections in file order.

## 1.1.0 — 28 August 2026

- **A guided helper for starting a new song** — Adding a new song to the
  catalogue can now be a short, friendly walkthrough: pick the songbook,
  check the number you want is actually free, add a title (and any other
  names the song is known by), and start it off with a verse/chorus shape —
  then it opens straight in the editor ready for the words. The plain "New"
  button is still there if you'd rather jump straight in.
- **A guided setup helper for new organisations** — Setting up a brand-new
  organisation is now a short, friendly, step-by-step walkthrough: give it a
  name, add its licence details, and invite its first members, all in one
  guided flow — with a summary at the end showing exactly what was created.
  The familiar form is still there if you'd rather fill everything in
  yourself.
- **A guided setup helper for live services** — Organisation admins can now
  set up a venue and its regular service time in a few friendly steps, with
  plain-language help explaining the two ways to go live: a quick, no-setup
  session you start from any song, or a full service with a join code your
  whole congregation can follow. The step-by-step forms you already know are
  still there if you'd rather fill them in yourself.
- **A friendlier start on empty lists** — Landing on an empty list of link
  types, songbooks, venues or organisations now shows a "Get started" card
  pointing you straight at the matching guided helper, instead of just a bare
  "nothing here yet" message.
- **Bring songs in from ProPresenter** — You can now import songs, bundles and
  service playlists straight from ProPresenter 7, keeping their verses,
  choruses, arrangements and copyright details. A ProPresenter service playlist
  arrives as a ready-made set list.
- **Chords travel with ProPresenter files** — Importing a song from ProPresenter
  now brings its chords across, and exporting a song that has chords sends them
  along too — ready to show on a stage display, while the words stay clean for
  the congregation.
- **Your background video travels with a ProPresenter export** — When you send a
  song that has a background video or image to ProPresenter, that media now goes
  inside the file, so it's ready to play on the other machine instead of turning
  up missing.
- **Name your signed-in devices** — The Signed-in devices list now gives each
  device a friendly name on its own — like "Chrome on Windows" instead of
  "Unnamed device" — and you can rename any of them, so it's easy to spot and
  sign out one you don't recognise.
- **Record more than one licence for your church** — An organisation can now hold
  several licences side by side — for example one for the words and a separate
  one for the music — each with its own number and expiry date, all managed in
  one place.
- **Easier to use with a screen reader or keyboard** — A round of accessibility
  work makes the app and the admin area clearer for people who use a screen
  reader or navigate by keyboard: buttons and form fields now announce what they
  do, collapsible sections open from the keyboard, a "skip to main content" link
  jumps past the menus, admin tables read out their column headings, decorative
  icons no longer clutter the reading order, and text and badges have stronger
  colour contrast so they're easier to read.
- **Make links stand out** — A new accessibility setting under Settings →
  Appearance lets you turn on stronger, higher-contrast colouring for the links
  in song details and descriptions, so they're easier to pick out from the words
  around them. It's off by default and remembered on your device.
- **Add a new link provider yourself** — Curators managing Link Types can now
  add a brand-new provider (not just edit the existing ones) with a guided,
  step-by-step helper that suggests a matching web-address pattern and tests it
  live against real examples before you save — or fill in the same details
  yourself with a plain form if you'd rather skip the guided steps.
- **A guided helper for adding a songbook** — Curators can now add a new
  songbook with a step-by-step helper that checks the short code as you type
  and warns you if it's already taken, includes a digit, or would clash with
  an internal code — so it's right the first time. It also explains, in plain
  language, that the code becomes part of every song's web address in that
  book and is best treated as permanent, while the separate display label
  shown to everyone can be changed any time. The original one-page form is
  still there too, for anyone who'd rather fill everything in at once.

## 1.0.0 — 24 August 2026

- **Search suggestions as you type** — Start typing in the search box and a short
  list of matching song titles now drops down; tap one to jump straight to that
  song. The full results list is still right below it, and you can press the down
  arrow to step through the results with the keyboard.
- **Full songbook names everywhere** — The home page's popular and recently-viewed
  songs, and a musician's list of songs, now show each songbook's full name (like
  "Seventh-day Adventist Hymnal") instead of just a short code — matching the rest
  of the app.
- **Browse every theme** — A new Themes page lists every theme from A to Z with a
  quick filter box and letter jumps, so you can find a thematic collection without
  scrolling a wall of tags. Each theme's song count now always matches what you see
  when you open it.
- **Add songs to a shared set list** — When someone shares a set list you're allowed
  to help edit, you can now add songs to it directly, and everyone's changes stay in
  step more reliably even when a few people edit at once.
- **Your church's logo in more places** — Beyond printed song sheets, a church's logo
  can now appear in the app header for signed-in members, as a subtle mark in the
  corner of the live projection screen, and — with a chosen brand colour — on the
  preview picture of a shared set list.
- **Big exports check with you first** — Exporting a very large songbook now asks
  before it starts and shows progress while it builds, so a huge download never looks
  frozen.
- **Imports keep their details** — Bringing songs in from other worship software now
  keeps the copyright line, song number and public-domain markings the file came
  with, instead of leaving them blank.
- **Faster and safer behind the scenes** — The catalogue refreshes more efficiently
  on repeat visits, and signing in has extra protection against repeated wrong-guess
  attempts.

## 0.5300.0 — 18 August 2026

- **See your own church's CCLI report** — Organisation admins can now pull their
  own church's printed-copy usage report straight from the admin area, without
  needing full system-wide report access.
- **Less form-filling in the Song Editor** — Copyright lines, public-domain
  status, and audio/sheet-music indicators now fill themselves in from what the
  catalogue already knows, instead of asking a curator to type or tick them by
  hand.
- **Fewer duplicate entries** — When adding a song, songbook, publisher, tune,
  or person, you now pick from a live search list instead of typing a name —
  so two curators typing the same thing slightly differently no longer creates
  two separate entries for the same thing.
- **Search that shrugs off accents and apostrophes** — Searching for songs,
  songwriters, tunes or places now looks past accents and curly quotes, so
  "Cafe" finds "Café" and "dont" finds "don't". It works the same whether
  you're online or using songs you've saved for offline.
- **Shared set lists stop sharing when they expire** — If you put an end date
  on a set list you've shared, the link now stops showing it once that date
  passes, however it's opened — so an out-of-date set list won't keep going
  round.
- **Reliability and security touch-ups** — Signed-in members no longer see a
  stray "sign in to sync" prompt in Settings, and a round of behind-the-scenes
  security work keeps the app safe without changing anything you'll notice.
- **Name your own song sections** — A curator can give any part of a song its
  own name — "Kyrie", or its language ("isiZulu") in a multilingual song — in
  place of the usual "Verse 1 / Chorus". It's just a label: the app still knows
  it's a verse or a chorus underneath.
- **Medleys** — A song that stitches several hymns together can now be recorded
  as a medley — an ordered list of the songs it's made from — and its page shows
  a "Medley of: …" line so everyone can see what it's built from.
- **Alternative titles now survive export and re-import** — If you export a
  song and bring it back in later, any alternative titles it had travel with
  it instead of being quietly dropped.
- **Keyboard-friendly search results** — On the search page, press the down
  arrow from the search box to move into the results list, keep arrowing to
  step between them, and press Enter to open the one you've landed on.
- **See what changed before you restore an old version** — The Song Editor's
  history list now shows exactly what each past edit changed, so you can tell
  what you're restoring before you commit to it.
- **Handle several songs at once** — In the Song Editor you can now select a
  batch of songs and move, delete, or export them together in one go.
- **Preview a bulk import before it saves anything** — When importing a ZIP
  of songs, tick "preview only" first to see what would be added or skipped
  without actually saving it — useful for checking an unfamiliar bundle before
  committing to it.
- **More than one copyright holder** — A song can now list several copyright
  holders in order, for the cases where credit is genuinely shared.

## 0.5160.0 — 12 August 2026

- **A more inspiring Song of the Day** — The little lyric taster on the home
  page now shows a fuller opening phrase instead of just the first line (which
  is often the same as the song's title), so the daily quote reads as a complete
  thought. On smaller screens it trims neatly with a "…" rather than wrapping.

## 0.5150.0 — 12 August 2026

- **Your church's logo on printed song sheets** — Organisations can now upload
  their logo in several shapes (a main version, wide and stacked layouts, a
  symbol on its own, and more) and add it to a print template, so your printed
  song sheets and PDFs can carry your own branding.
- **Missing Numbers now highlights hidden songs** — When you check a songbook
  for gaps, any number whose only song has been deleted is now flagged, with a
  quick link to review it — so a number isn't quietly held by a hidden song.
- **Clearer, safer help** — The in-app Help &amp; Guides have been rewritten in
  plain, everyday language, with less behind-the-scenes technical detail.

## 0.5100.0 — 12 August 2026

- **A clearer admin area** — If you help look after songs, songbooks or live
  services, the Manage menu and its pages now use plain, everyday language
  instead of technical terms, and related tools are grouped together so they're
  easier to find.
- **Plain-language What's New** — This very page now describes updates in simple
  terms, focused on what you can do rather than how it works behind the scenes.
- **Reliability fixes** — A round of behind-the-scenes fixes so updates install
  cleanly and the site keeps running smoothly.

## 0.5050.0 — 11 August 2026

- **Print and PDF** — Print a single song or a whole set list with a clean,
  easy-to-read layout, or save it as a PDF to email, keep or hand out.
- **Share a set list with a link** — Send your team one link to a set list.
  They can open it, tap straight to any song, and — if you choose to allow it —
  help edit the list too. No account or sign-up needed to follow along.
- **Sort your lists your way** — A new **Sort** button lets you reorder
  songbooks, favourites, search results and more — by name, number, date added
  and other options. Your choice is remembered on your device and your account.
- **Clearer songbooks** — Official and community songbooks now appear together
  with clear labels, and each book shows richer publisher and edition details.
  You can also explore the publishers behind them.
- **Better live services** — When a service is running live, your congregation
  can follow along on their own phones and stay in step with the current song.
- **Smoother export to worship software** — Sending songs to ProPresenter and
  other presentation apps is more reliable.

## Earlier updates — 2026

- **Set lists** — Build a running order, drag songs to reorder it, present it on
  screen, and share it with your team.
- **Works offline** — Save songs and whole songbooks to your device so they're
  there even with no signal.
- **Fast search and favourites** — Search the full text of every song, and tap
  the heart to keep favourites that sync to your account.
- **Comfortable to read anywhere** — Dark mode, a high-contrast option, and
  colour-blind-friendly modes.
- **Sign in your way** — Including Sign in with Apple.
