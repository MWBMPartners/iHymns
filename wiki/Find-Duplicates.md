# Find Duplicates

For curators: `/manage/duplicate-songs`. It reviews songs that might be the same hymn. The rules are in
`docs/plans/title-and-words-matching-2441.md` in the repository.

## The rule

A shared title is a question, not an answer. The **words** are compared. A shared writer or tune helps
explain and order a result, but never outweighs different words. A song without words is never "the same"
and never "different": it cannot be told. Nothing is linked, merged or ticked for you.

## The three lists

| List | Holds | Actions |
|---|---|---|
| Words agree | Words the same, or partly the same | Link, Merge, Dismiss |
| Cannot tell | Words not comparable, or a shared code with different words | Link, Merge, Dismiss |
| Same title, different words | One group for each set of words. Not counted as duplicates | Dismiss |

- Two songs of one songbook can be merged or dismissed, never linked.
- **Merge** cannot be undone. It asks again when the two songs' words are different, and if words cannot be
  compared nothing is merged. Songs of one official songbook also need the kept song's ID typed.
- **Dismiss** on a card with several groups separates the groups only, so songs whose words agree stay together.
- **Auto-link by shared ID** lists groups first and links only the ones you tick. A group with different words
  cannot be linked there.

## Keeping the list current

Saving a song updates its entry. Press **Rebuild suggestions** after a bulk import, or when the page says the
index has not been built or uses older matching rules. A new installation needs the "Linked song details" card
on `/manage/setup-database` first.

## Elsewhere

- [[Linked Songs]] compares the details of songs already linked. This page links to it, and offers
  **Compare details** after **Link**.
- The song editor's **Links** tab offers possible matches in other songbooks, with the reasons.
- A file import with **Skip songs already there** compares words as well as titles, and names what it left out.
- Book import suggests a correction only when the words say so.
