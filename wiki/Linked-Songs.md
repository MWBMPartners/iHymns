# Linked songs

For curators: `/manage/linked-songs`, in the Songs menu after Find Duplicates.

The same hymn can be in several songbooks. Once the copies are linked, each still keeps its own details. This
page shows where they differ and lets you copy details across. To find songs that are not yet linked, use
[[Find Duplicates]].

## Who can do what

| Task | Permission needed (who has it by default) |
|---|---|
| Compare, answer the words and music questions, mark a difference as correct, join two sets | Edit songs (editors and above) |
| Preview, copy, undo | Bulk edit songs (editors and above) |
| Confirm a copy as out of copyright | Confirm public domain (admins and above) |

The permissions can be changed at `/manage/entitlements`.

## The list

It shows linked songs whose details are out of step. It checks a part at a time and says how many sets it has
checked; **Check more** carries on. **All linked songs** shows the matching ones too. Differences marked as
correct do not count. **Compare** opens a set.

## One set

- **Copy from** is the copy the others are compared with. The one with the most details filled in is suggested.
  Changing it clears your choices; if you have changed any from what was suggested, you are asked first.
- **This difference is correct** marks a difference that is meant to be there. It can be taken back, and it
  returns to the open list if either copy's value changes.
- **Are the words the same? Is the music the same?** records your answer for two copies. An answer stops
  counting when the words, or the tune, change. **Look at the words** shows both side by side.
- A set of more than 51 songs asks you to choose up to 50 copies to compare at once.

## Copying and undo

Choose **Fill in**, **Add what is missing**, **Replace** or **Leave as it is** for each difference, or use
**Choose for all copies**. **Preview** shows before and after, and warns when a copy is confirmed as out of
copyright. Nothing is written until you press **Copy**, and then every chosen detail is written or none is.
If the songs changed since the preview, nothing is copied.

**History** lists the latest 50 copies, each with **Undo**. Undo puts back only what has not been changed
since, and says what it left alone. If a set was split, the same copy appears in the history of both halves.

## Out of copyright

Each copy's words and music show as not marked, marked but not confirmed, or confirmed. Only a copy already
marked in the editor can be ticked, and nothing is ticked for you. **Confirm words** and **Confirm music** are
separate. **Undo** appears straight afterwards when something was confirmed. A confirmed copy also has a
**Take back** button, which takes the confirmation away later, whoever made it, after asking. Copying details
never confirms anything and never removes a confirmation.

## Joining two sets

**Join with another song** shows both sets, with removed songs marked, before anything changes. Joining cannot
be undone in one step; songs can be unlinked one at a time. Two sets that each hold a song from the same
songbook cannot be joined. A song linked to nothing can be added with **Link**.

## In the song editor

After a save, a quiet line says how many other songbooks hold the song and how many of those copies have
different details, with a **Compare** link. It shows nothing if the song is not linked. The **Links** tab has
**Compare details**.

## Set up

The site needs the "Linked song details" card on `/manage/setup-database`. The screen uses the same API actions any client can call (`admin_linked_details*`,
`admin_song_link_join`, `admin_pd_confirm`): see `/manage/api-docs`.
