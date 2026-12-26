// ProfilePictureView.swift
// IHFeatures
//
// ELI5: The "Profile picture" screen. Pick how your round picture is made: your initials, a photo you upload
// (chosen with the system's own picker, so the app never asks to see your whole photo library), or an outside
// service. You can remove your photo.
//
// DETAILED: #2300 phase A3 (mirrors web W11 and `avatar_upload`, `avatar_delete`,
// `auth_update_avatar_service`). iPhone, iPad, Mac and Vision only.
//  - The choices come from `AvatarServiceList`, the app's copy of `userAvatarServices()` in `includes/avatar.php`
//    (rule #61); a guard fails if they differ. Nothing is typed here.
//  - A photo is picked with `PhotosPicker` (the system shows the library out of process, so no permission
//    request and no usage text are needed) or `fileImporter` (the system file dialog). The bytes are checked by
//    `AvatarPhotoPreparer` (JPEG, PNG or WebP up to 5 MB; anything else is turned into a small JPEG) and sent
//    through `AppRootViewModel.uploadAvatarPhoto`.
//  - An "upload" choice with no photo address means the photo was taken down (an administrator may have removed
//    it): the person is told, shows as initials, and may upload another one.
//  - The privacy sentences are the privacy page's own (`AccountProfileMessages`, checked by a guard).
//  - Refusals are worded from `AccountRefusal` (rule #35); nothing here touches a sign-in or the Keychain.
#if os(iOS) || os(macOS) || os(visionOS)
import IHAPI
import IHModels
import PhotosUI
import SwiftUI
import UniformTypeIdentifiers

struct ProfilePictureView: View {
    let rootViewModel: AppRootViewModel

    @Environment(\.dismiss) private var dismiss

    @State private var pickedItem: PhotosPickerItem?
    @State private var isChoosingFile = false
    @State private var isBusy = false
    @State private var problem: String?
    @State private var notice: String?

    private var user: AuthUser? { rootViewModel.currentUser }
    private var selectedKey: String { AvatarServiceList.effectiveKey(user?.avatarService) }
    private var photoURL: URL? { user.flatMap { rootViewModel.avatarPhotoURL(for: $0) } }
    private var photoTakenDown: Bool { selectedKey == "upload" && photoURL == nil }

    var body: some View {
        NavigationStack {
            Form {
                if rootViewModel.savingToAccountsIsPaused {
                    Section { Text(AccountProfileMessages.pausedHere).foregroundStyle(.secondary) }
                }

                Section {
                    Text(AccountProfileMessages.pictureIntro)
                    if let photoURL {
                        AsyncImage(url: photoURL) { image in
                            image.resizable().scaledToFill()
                        } placeholder: {
                            ProgressView()
                        }
                        .frame(width: 96, height: 96)
                        .clipShape(Circle())
                        .accessibilityLabel("Your current photo")
                    }
                    if photoTakenDown {
                        Text(AccountProfileMessages.photoTakenDown).foregroundStyle(.secondary)
                    }
                }

                Section {
                    ForEach(AvatarServiceList.selectable) { choice in
                        Button {
                            Task { await choose(choice) }
                        } label: {
                            HStack(alignment: .firstTextBaseline) {
                                VStack(alignment: .leading, spacing: 2) {
                                    Text(choice.label)
                                    Text(choice.note).font(.footnote).foregroundStyle(.secondary)
                                }
                                Spacer()
                                if selectedKey == choice.key {
                                    Image(systemName: "checkmark").accessibilityHidden(true)
                                }
                            }
                        }
                        .buttonStyle(.plain)
                        .disabled(isBusy || (choice.key == "upload" && photoURL == nil))
                        .accessibilityElement(children: .ignore)
                        .accessibilityLabel(choice.label)
                        .accessibilityValue(selectedKey == choice.key ? "Selected" : "Not selected")
                        .accessibilityHint(choice.key == "upload" && photoURL == nil
                            ? "Choose a photo below first."
                            : choice.note)
                        .accessibilityAddTraits(selectedKey == choice.key ? [.isButton, .isSelected] : .isButton)
                    }
                } header: {
                    Text("Picture")
                } footer: {
                    Text("Nothing is sent to an outside service unless you pick it here. Gravatar, Libravatar and DiceBear are each sent a scrambled form of your email address, never the address itself.")
                }

                Section {
                    PhotosPicker(selection: $pickedItem, matching: .images, photoLibrary: .shared()) {
                        Text("Choose from Photos")
                    }
                    .disabled(isBusy)
                    .accessibilityHint("Opens the system photo picker. The app does not see the rest of your library.")
                    Button("Choose from Files") { isChoosingFile = true }
                        .disabled(isBusy)
                        .accessibilityHint("Opens the system file picker for a JPEG, PNG or WebP picture up to 5 MB.")
                    if photoURL != nil {
                        Button("Remove My Photo", role: .destructive) { Task { await removePhoto() } }
                            .disabled(isBusy)
                            .accessibilityHint("Erases your uploaded photo. You then show as your initials.")
                    }
                } header: {
                    Text("Your photo")
                } footer: {
                    Text(AccountProfileMessages.photoExplanation)
                }

                ProfileResultSection(problem: problem, notice: notice)
            }
            .ihAnnounce(problem ?? notice)
            .navigationTitle("Profile Picture")
            .toolbar {
                ToolbarItem(placement: .cancellationAction) {
                    Button("Done") { dismiss() }
                }
            }
            .overlay { if isBusy { ProgressView().accessibilityLabel("Working") } }
            .task { await rootViewModel.refreshCurrentUser() }
            .onChange(of: pickedItem) { _, item in
                guard let item else { return }
                Task { await load(item) }
            }
            .fileImporter(isPresented: $isChoosingFile, allowedContentTypes: [.jpeg, .png, .webP, .image]) { result in
                Task { await loadFile(result) }
            }
        }
        .ihProfileSheetSize()
    }

    // MARK: Actions

    private func choose(_ choice: AvatarServiceChoice) async {
        guard selectedKey != choice.key else { return }
        problem = nil
        notice = nil
        isBusy = true
        defer { isBusy = false }
        do {
            try await rootViewModel.chooseAvatarService(choice.key)
            notice = AccountProfileMessages.choiceSaved
        } catch {
            problem = AccountProfileMessages.picture(AccountRefusal(error))
        }
    }

    private func load(_ item: PhotosPickerItem) async {
        defer { pickedItem = nil }
        problem = nil
        notice = nil
        guard let data = try? await item.loadTransferable(type: Data.self) else {
            problem = AccountProfileMessages.pictureLoadFailed
            return
        }
        await upload(data)
    }

    private func loadFile(_ result: Result<URL, Error>) async {
        problem = nil
        notice = nil
        guard case .success(let url) = result else {
            // Cancelling the dialog is not a problem worth saying.
            if case .failure(let error) = result, (error as? CocoaError)?.code != .userCancelled { problem = AccountProfileMessages.pictureLoadFailed }
            return
        }
        // A file chosen in the system dialog is opened only for as long as it is read.
        let scoped = url.startAccessingSecurityScopedResource()
        defer { if scoped { url.stopAccessingSecurityScopedResource() } }
        guard let data = try? Data(contentsOf: url) else {
            problem = AccountProfileMessages.pictureLoadFailed
            return
        }
        await upload(data)
    }

    private func upload(_ data: Data) async {
        switch AvatarPhotoPreparer.prepare(data) {
        case .failure(let failure):
            problem = AccountProfileMessages.pictureNotUsable(failure)
        case .success(let prepared):
            isBusy = true
            defer { isBusy = false }
            do {
                try await rootViewModel.uploadAvatarPhoto(data: prepared.data, mimeType: prepared.mimeType)
                notice = AccountProfileMessages.photoUploaded
            } catch {
                problem = AccountProfileMessages.picture(AccountRefusal(error))
            }
        }
    }

    private func removePhoto() async {
        problem = nil
        notice = nil
        isBusy = true
        defer { isBusy = false }
        do {
            try await rootViewModel.removeAvatarPhoto()
            notice = AccountProfileMessages.photoRemoved
        } catch {
            problem = AccountProfileMessages.picture(AccountRefusal(error))
        }
    }
}
#endif
