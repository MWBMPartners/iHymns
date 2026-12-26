// DownloadMyDataView.swift
// IHFeatures
//
// ELI5: The "Download my data" screen. Tap the button, the app fetches your file, and the system share sheet
// (iPhone, iPad, Vision) or a save panel (Mac) lets you send or keep it. The app's own temporary copy is
// always deleted afterwards, even if you cancel.
//
// DETAILED: #2300 phase A4 (mirrors web "Your data", rule #54). iPhone, iPad, Mac and Vision only.
//  - The fetch, the 32 MiB cap and the file writing live in `AccountExportFile`; this screen only asks for it
//    through `AppRootViewModel.prepareAccountExport()` and always calls `AccountExportFile.remove` on every way
//    out: share finished or cancelled, save panel finished or cancelled, a failure, and the screen going away.
//  - Problems are worded from `AccountRefusal` through `AccountDataMessages` (status plus reason word, never the
//    server's sentence). A file the server marked truncated is said plainly (`truncatedNotice`).
//  - Never opens the website and never touches the Keychain or the sign-in.
#if os(iOS) || os(macOS) || os(visionOS)
import IHAPI
import SwiftUI
#if os(macOS)
import AppKit
import UniformTypeIdentifiers
#endif
#if os(iOS) || os(visionOS)
import UIKit
#endif

struct DownloadMyDataView: View {
    let rootViewModel: AppRootViewModel

    @Environment(\.dismiss) private var dismiss

    @State private var isBusy = false
    @State private var prepared: PreparedAccountExport?
    @State private var isSharing = false
    @State private var problem: String?
    @State private var notice: String?
    /// The running fetch, kept so leaving the screen can stop it.
    @State private var exportTask: Task<Void, Never>?
    /// True once the screen has gone: a file that arrives after that is removed at once.
    @State private var hasLeft = false

    var body: some View {
        NavigationStack {
            Form {
                Section {
                    Text(AccountDataMessages.downloadIntro)
                    Text(AccountDataMessages.downloadDeviceNote)
                        .font(.footnote)
                        .foregroundStyle(.secondary)
                }

                ProfileResultSection(problem: problem, notice: notice)

                if let prepared, prepared.truncated {
                    Section {
                        Text(AccountDataMessages.truncatedNotice)
                            .accessibilityLabel(AccountDataMessages.truncatedNotice)
                    }
                }

                Section {
                    if prepared == nil {
                        Button {
                            exportTask = Task { await prepare() }
                        } label: {
                            HStack {
                                Spacer()
                                if isBusy { ProgressView() } else { Text("Download My Data") }
                                Spacer()
                            }
                            .ihBusyName("Download My Data", isBusy: isBusy)
                        }
                        .disabled(isBusy)
                        .accessibilityHint("Fetches your data file, then lets you share or save it.")
                    } else {
                        Button {
                            deliver()
                        } label: {
                            Text(deliverTitle)
                        }
                        .accessibilityHint("Opens the place to send or save your data file.")
                        Button("Cancel and Delete the Temporary File", role: .cancel) {
                            finish(message: AccountDataMessages.cancelled)
                        }
                        .accessibilityHint("Throws away the file this app made. Nothing is kept.")
                    }
                }
            }
            .ihAnnounce(problem ?? notice)
            .navigationTitle("Download My Data")
            .toolbar {
                ToolbarItem(placement: .cancellationAction) {
                    Button("Done") { dismiss() }
                }
            }
            #if os(iOS) || os(visionOS)
            .sheet(isPresented: $isSharing) {
                if let prepared {
                    ActivityShareSheet(fileURL: prepared.url) { completed in
                        isSharing = false
                        finish(message: completed ? AccountDataMessages.saved : AccountDataMessages.cancelled)
                    }
                }
            }
            #endif
            .onAppear {
                hasLeft = false
                AccountExportFile.sweepStale()
            }
            .onDisappear {
                hasLeft = true
                exportTask?.cancel()
                exportTask = nil
                discard()
            }
        }
        .ihProfileSheetSize()
    }

    private var deliverTitle: String {
        #if os(macOS)
        "Save My Data File…"
        #else
        "Share or Save My Data File"
        #endif
    }

    private func prepare() async {
        guard !isBusy else { return }
        problem = nil
        notice = nil
        isBusy = true
        defer { isBusy = false }
        do {
            let result = try await rootViewModel.prepareAccountExport()
            // The screen went away while the file was being made: nothing may be left behind.
            if hasLeft || Task.isCancelled {
                AccountExportFile.remove(result)
                return
            }
            prepared = result
            notice = AccountDataMessages.ready
        } catch AccountExportError.tooLarge {
            problem = AccountDataMessages.tooLarge
        } catch AccountExportError.couldNotWrite {
            problem = AccountDataMessages.couldNotWrite
        } catch {
            problem = AccountDataMessages.downloadFailure(AccountRefusal(error))
        }
    }

    private func deliver() {
        guard let prepared else { return }
        #if os(macOS)
        let panel = NSSavePanel()
        panel.nameFieldStringValue = prepared.url.lastPathComponent
        panel.allowedContentTypes = [.json]
        panel.canCreateDirectories = true
        if panel.runModal() == .OK, let target = panel.url {
            do {
                // Copy into a temporary folder the system provides for this file first (the app can write only to the file
                // that was chosen, not beside it); the old file is only replaced once the copy is whole.
                let folder = try FileManager.default.url(for: .itemReplacementDirectory, in: .userDomainMask, appropriateFor: target, create: true)
                let temporary = folder.appendingPathComponent(target.lastPathComponent)
                defer { try? FileManager.default.removeItem(at: folder) }
                do {
                    try FileManager.default.copyItem(at: prepared.url, to: temporary)
                    if FileManager.default.fileExists(atPath: target.path) {
                        _ = try FileManager.default.replaceItemAt(target, withItemAt: temporary)
                    } else {
                        try FileManager.default.moveItem(at: temporary, to: target)
                    }
                } catch {
                    try? FileManager.default.removeItem(at: temporary)
                    throw error
                }
                finish(message: AccountDataMessages.saved)
            } catch {
                // Keep the temporary file so the person can choose another place; it is removed on Cancel or Done.
                problem = AccountDataMessages.couldNotSave
            }
        } else {
            finish(message: AccountDataMessages.cancelled)
        }
        #else
        isSharing = true
        #endif
    }

    /// Removes the temporary file and returns to the first state, saying what happened.
    private func finish(message: String) {
        discard()
        problem = nil
        notice = message
    }

    /// Removes the temporary file without touching the messages.
    private func discard() {
        AccountExportFile.remove(prepared)
        prepared = nil
    }
}

#if os(iOS) || os(visionOS)
/// The system share sheet for one file. `onFinish(true)` when the person sent or saved it, `false` when they
/// closed it. The caller removes the file in both cases.
private struct ActivityShareSheet: UIViewControllerRepresentable {
    let fileURL: URL
    let onFinish: (Bool) -> Void

    func makeUIViewController(context: Context) -> UIActivityViewController {
        let controller = UIActivityViewController(activityItems: [fileURL], applicationActivities: nil)
        controller.completionWithItemsHandler = { _, completed, _, _ in onFinish(completed) }
        return controller
    }

    func updateUIViewController(_ controller: UIActivityViewController, context: Context) {}
}
#endif
#endif
