-- READ-ONLY check of the 17 demo hymns (D-017/D-018). Paste into /manage/diagnostics (the read-only SQL box).
-- Shows whether each hymn exists in the database and what the public-domain flags say.
-- A person should look at every row: the flags are not proof (the seed set them from a text match).
SELECT s.SongId, s.Title, s.SongbookAbbr, s.LyricsPublicDomain, s.MusicPublicDomain,
       s.LyricsPdFromYear, s.MusicPdFromYear, s.Copyright
FROM `tblSongs` s
WHERE s.`Title` IN (
    'Amazing Grace',
    'Holy, Holy, Holy!',
    'Nearer, My God, to Thee',
    'It Is Well with My Soul',
    'Abide with Me',
    'Come, Thou Fount of Every Blessing',
    'O God, Our Help in Ages Past',
    'All Hail the Power of Jesus'' Name',
    'Rock of Ages',
    'Now Thank We All Our God',
    'Silent Night',
    'O Come, All Ye Faithful',
    'Joy to the World',
    'Away in a Manger',
    'Hark! The Herald Angels Sing',
    'Swing Low, Sweet Chariot',
    'Steal Away to Jesus'
)
ORDER BY s.`Title`, s.`SongbookAbbr`;

-- Titles in the demo list that have NO match above can be searched by a shorter word with:
-- SELECT SongId, Title, SongbookAbbr, LyricsPublicDomain, MusicPublicDomain FROM `tblSongs` WHERE `Title` LIKE '%Grace%' LIMIT 20;
