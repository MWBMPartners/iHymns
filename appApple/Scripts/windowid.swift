// Prints the window number of the first on-screen window owned by the named app (used by screenshots-mac.sh).
import CoreGraphics
let owner = CommandLine.arguments.dropFirst().first ?? "iHymns"
let list = CGWindowListCopyWindowInfo(.optionOnScreenOnly, kCGNullWindowID) as? [[String: Any]] ?? []
for w in list where (w["kCGWindowOwnerName"] as? String) == owner && (w["kCGWindowLayer"] as? Int) == 0 {
    print(w["kCGWindowNumber"] ?? ""); break
}
