// DemoContent.swift
// IHFeatures / ScreenshotDemo
//
// ELI5: A tiny made-up library of old, public-domain hymns, used ONLY to
// take App Store screenshots. No real account, no personal data, no server.
//
// DETAILED: The whole `ScreenshotDemo` folder is wrapped in `#if DEBUG`, so
// a Release build (TestFlight / App Store) contains none of it: there is no
// hidden switch for App Review to find (issue #2275). Every text below is in
// the public domain (authors died long ago, or the text is from before 1930).
#if DEBUG
import Foundation

enum DemoContent {
    struct Book { let id: String; let name: String; let colour: String; let songs: [Song] }
    struct Song {
        let number: Int
        let title: String
        let writer: String
        let year: Int
        /// (type, number, lines). Type is "verse" or "chorus".
        let parts: [(String, Int, [String])]
    }

    static let books: [Book] = [
        Book(id: "HYM", name: "Classic Hymns", colour: "#3B5BA9", songs: hymns),
        Book(id: "CRL", name: "Carols and Seasonal", colour: "#B03A48", songs: carols),
        Book(id: "SPR", name: "Spirituals and Gospel", colour: "#2E7D6B", songs: spirituals)
    ]

    static func songID(_ book: Book, _ song: Song) -> String { "\(book.id)-" + String(format: "%04d", song.number) }

    /// A stable fake 10-character public id.
    static func publicID(_ id: String) -> String {
        let alphabet = Array("ABCDEFGHJKLMNPQRSTUVWXYZ23456789")
        var hash: UInt64 = 1469598103934665603
        for byte in id.utf8 { hash = (hash ^ UInt64(byte)) &* 1099511628211 }
        return String((0..<10).map { index in alphabet[Int((hash >> UInt64(index * 5)) & 31)] })
    }

    static let hymns: [Song] = [
        Song(number: 1, title: "Amazing Grace", writer: "John Newton", year: 1779, parts: [
            ("verse", 1, ["Amazing grace! How sweet the sound", "That saved a wretch like me!", "I once was lost, but now am found;", "Was blind, but now I see."]),
            ("verse", 2, ["’Twas grace that taught my heart to fear,", "And grace my fears relieved;", "How precious did that grace appear", "The hour I first believed."]),
            ("verse", 3, ["Through many dangers, toils and snares", "I have already come;", "’Tis grace hath brought me safe thus far,", "And grace will lead me home."])]),
        Song(number: 2, title: "Holy, Holy, Holy!", writer: "Reginald Heber", year: 1826, parts: [
            ("verse", 1, ["Holy, holy, holy! Lord God Almighty!", "Early in the morning our song shall rise to Thee;", "Holy, holy, holy! merciful and mighty,", "God in three Persons, blessèd Trinity!"]),
            ("verse", 2, ["Holy, holy, holy! All the saints adore Thee,", "Casting down their golden crowns around the glassy sea;", "Cherubim and seraphim falling down before Thee,", "Who wert, and art, and evermore shalt be."])]),
        Song(number: 3, title: "Nearer, My God, to Thee", writer: "Sarah Flower Adams", year: 1841, parts: [
            ("verse", 1, ["Nearer, my God, to Thee, nearer to Thee!", "E’en though it be a cross that raiseth me;", "Still all my song shall be,", "Nearer, my God, to Thee."]),
            ("verse", 2, ["Though like the wanderer, the sun gone down,", "Darkness be over me, my rest a stone;", "Yet in my dreams I’d be", "Nearer, my God, to Thee."])]),
        Song(number: 4, title: "It Is Well with My Soul", writer: "Horatio Spafford", year: 1873, parts: [
            ("verse", 1, ["When peace like a river attendeth my way,", "When sorrows like sea billows roll;", "Whatever my lot, Thou hast taught me to say,", "It is well, it is well with my soul."]),
            ("chorus", 1, ["It is well with my soul,", "It is well, it is well with my soul."]),
            ("verse", 2, ["Though Satan should buffet, though trials should come,", "Let this blest assurance control,", "That Christ hath regarded my helpless estate,", "And hath shed His own blood for my soul."])]),
        Song(number: 5, title: "Abide with Me", writer: "Henry Francis Lyte", year: 1847, parts: [
            ("verse", 1, ["Abide with me; fast falls the eventide;", "The darkness deepens; Lord, with me abide.", "When other helpers fail and comforts flee,", "Help of the helpless, O abide with me."]),
            ("verse", 2, ["Swift to its close ebbs out life’s little day;", "Earth’s joys grow dim, its glories pass away;", "Change and decay in all around I see;", "O Thou who changest not, abide with me."])]),
        Song(number: 6, title: "Come, Thou Fount of Every Blessing", writer: "Robert Robinson", year: 1758, parts: [
            ("verse", 1, ["Come, Thou Fount of every blessing,", "Tune my heart to sing Thy grace;", "Streams of mercy, never ceasing,", "Call for songs of loudest praise."]),
            ("verse", 2, ["Here I raise my Ebenezer;", "Hither by Thy help I’m come;", "And I hope, by Thy good pleasure,", "Safely to arrive at home."])]),
        Song(number: 7, title: "O God, Our Help in Ages Past", writer: "Isaac Watts", year: 1719, parts: [
            ("verse", 1, ["O God, our help in ages past,", "Our hope for years to come,", "Our shelter from the stormy blast,", "And our eternal home."]),
            ("verse", 2, ["Under the shadow of Thy throne", "Thy saints have dwelt secure;", "Sufficient is Thine arm alone,", "And our defence is sure."])]),
        Song(number: 8, title: "All Hail the Power of Jesus’ Name", writer: "Edward Perronet", year: 1779, parts: [
            ("verse", 1, ["All hail the power of Jesus’ name!", "Let angels prostrate fall;", "Bring forth the royal diadem,", "And crown Him Lord of all."])]),
        Song(number: 9, title: "Rock of Ages", writer: "Augustus Toplady", year: 1763, parts: [
            ("verse", 1, ["Rock of Ages, cleft for me,", "Let me hide myself in Thee;", "Let the water and the blood,", "From Thy wounded side which flowed,", "Be of sin the double cure;", "Save from wrath and make me pure."])]),
        Song(number: 10, title: "Now Thank We All Our God", writer: "Martin Rinkart", year: 1636, parts: [
            ("verse", 1, ["Now thank we all our God,", "With heart and hands and voices,", "Who wondrous things hath done,", "In whom His world rejoices."]),
            ("verse", 2, ["O may this bounteous God", "Through all our life be near us,", "With ever joyful hearts", "And blessèd peace to cheer us."])])
    ]

    static let carols: [Song] = [
        Song(number: 1, title: "Silent Night", writer: "Joseph Mohr", year: 1818, parts: [
            ("verse", 1, ["Silent night, holy night!", "All is calm, all is bright", "Round yon virgin mother and child.", "Holy infant so tender and mild,", "Sleep in heavenly peace,", "Sleep in heavenly peace."]),
            ("verse", 2, ["Silent night, holy night!", "Shepherds quake at the sight;", "Glories stream from heaven afar,", "Heavenly hosts sing Alleluia;", "Christ, the Saviour, is born!", "Christ, the Saviour, is born!"])]),
        Song(number: 2, title: "O Come, All Ye Faithful", writer: "John Francis Wade", year: 1751, parts: [
            ("verse", 1, ["O come, all ye faithful, joyful and triumphant,", "O come ye, O come ye to Bethlehem;", "Come and behold Him, born the King of angels;"]),
            ("chorus", 1, ["O come, let us adore Him,", "O come, let us adore Him,", "O come, let us adore Him,", "Christ the Lord."])]),
        Song(number: 3, title: "Joy to the World", writer: "Isaac Watts", year: 1719, parts: [
            ("verse", 1, ["Joy to the world! the Lord is come;", "Let earth receive her King;", "Let every heart prepare Him room,", "And heaven and nature sing."])]),
        Song(number: 4, title: "Away in a Manger", writer: "Anonymous", year: 1885, parts: [
            ("verse", 1, ["Away in a manger, no crib for a bed,", "The little Lord Jesus laid down His sweet head.", "The stars in the bright sky looked down where He lay,", "The little Lord Jesus asleep on the hay."])]),
        Song(number: 5, title: "Hark! The Herald Angels Sing", writer: "Charles Wesley", year: 1739, parts: [
            ("verse", 1, ["Hark! the herald angels sing", "“Glory to the newborn King;", "Peace on earth, and mercy mild,", "God and sinners reconciled!”"])])
    ]

    static let spirituals: [Song] = [
        Song(number: 1, title: "Swing Low, Sweet Chariot", writer: "Wallace Willis", year: 1865, parts: [
            ("chorus", 1, ["Swing low, sweet chariot,", "Coming for to carry me home;", "Swing low, sweet chariot,", "Coming for to carry me home."]),
            ("verse", 1, ["I looked over Jordan, and what did I see,", "Coming for to carry me home?", "A band of angels coming after me,", "Coming for to carry me home."])]),
        Song(number: 2, title: "Steal Away to Jesus", writer: "Wallace Willis", year: 1862, parts: [
            ("chorus", 1, ["Steal away, steal away, steal away to Jesus!", "Steal away, steal away home,", "I ain’t got long to stay here."]),
            ("verse", 1, ["My Lord, He calls me,", "He calls me by the thunder;", "The trumpet sounds within-a my soul,", "I ain’t got long to stay here."])])
    ]
}
#endif
