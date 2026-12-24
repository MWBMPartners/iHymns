# Keychain recovery for leftover iHymns test items

Earlier versions of the Apple tests stored temporary certificates, keys and
certificate records in the macOS login Keychain and failed to remove them.
This separate macOS utility starts in read-only mode. It never unlocks a
Keychain or asks macOS to display Keychain prompts.

## Inspect and save a plan

Use an unlocked disposable file Keychain in a disposable macOS environment
when validating the tool. Automated tests must never access a developer's
personal Keychain.

```bash
cd tools/keychain-recovery
swift run ihymns-keychain-recovery --keychain /path/to/disposable.keychain-db --save-plan ./keychain-plan.json
```

Omit `--save-plan` to view the report without creating a plan file. An explicit `--keychain` is mandatory. There is no personal Keychain default.
The report lists each proposed deletion in the order it would run, with a
local identifier derived from the item's persistent reference. It also reports
the long-lived identity's state and any uncertainty that blocks deletion.
The saved plan contains local item references and file details. Keep it
private. It contains no private key or password data and cannot restore
anything.

## Ownership checks

| Item | Required evidence |
|---|---|
| Temporary key | A private P-256 key and an optional matching public key. Each needs an exact temporary UUID tag and label. Its full public key must match the certificate in a record under that same temporary UUID. |
| Temporary certificate record | The LAN Remote certificate-record service, an exact temporary UUID account, iHymns' certificate format and a matching temporary private key. |
| Temporary certificate | The exact certificate bytes in a proven temporary record and the same public key. A different certificate using that key leaves the group untouched. |
| Pairing records | Never selected. Test-like names and hashes alone cannot prove ownership. |

The planner protects production records and matches their public keys to all
visible private and public P-256 keys, including keys with legacy tags and
temporary-looking labels. Certificates that match protected keys are left
alone. An unreadable or inconsistent identity record, an unreadable row or
ambiguous persistent references can block execution. Orphan keys with only
a temporary-looking tag and label are left alone. The tool also leaves
unrelated credentials, real pairings and sign-in entries alone.

## Disposable integration testing only

Standard builds refuse execution before opening a Keychain. Only an explicitly authorised disposable VM build with the compile condition `IHYMNS_DISPOSABLE_RECOVERY_TEST` can execute the following test protocol. The condition does not prove isolation. Verify the VM and a restore of disposable credentials independently first. No production execution is approved.

**The macOS execution path has not been verified in a disposable environment.
Use it only on disposable credentials for validation.** A certificate export
contains public certificate data. It cannot recover private keys, passwords
or Keychain access settings. Before any authorised recovery on real data,
verify that a complete backup can be restored in a separate environment.
The backup flag and typed confirmation record the operator's acknowledgment
and consent. The utility cannot establish whether a backup exists or works.

Review every listed item and keep other processes from using the target
Keychain. Open a terminal and use the exact plan file within one hour of creation.

```bash
ihymns-keychain-recovery --execute --plan ./keychain-plan.json --i-have-a-keychain-backup
```

Earlier plan formats and future-dated or expired plans are refused. The tool
checks the file's volume, device, inode and creation time as well as its path.
It compares the complete observed inventory and exact ordered deletion list
before prompting, then checks the file, inventory and plan again after you
type the displayed phrase. It checks each target by persistent reference and
compares its ownership attributes before deleting the resolved item. It then
looks up the reference to confirm its absence and checks that the inventory
has changed only by that deletion. If a check fails, the tool stops and
reports how many deletions were fully verified. The last attempt may already
have removed its target.

## Interruption and limits

- A batch can stop part way through. There is no rollback or automatic
  retry. Do a new read-only inspection and review a fresh plan. The deletion
  order keeps certificate records until after keys. If an interrupted run
  leaves a record without its matching private key, the new plan leaves it
  alone because the evidence is incomplete.
- macOS does not provide an atomic compare-and-delete for these checks.
  Another process can change an item between the last check and deletion,
  and separate inventory queries are not a single database snapshot. The
  open file descriptor helps detect replacement of the named file. Security
  uses its own handle, so the descriptor cannot make a Security operation
  atomic with a file check. Full inventory reads between deletions can also
  make large batches slow.
- The inventory covers the visible keys, certificates and generic-password
  attributes in one file Keychain. Password values are deliberately skipped
  except for public certificate records. A password change invisible in the
  returned attributes, or any item hidden by macOS access controls, cannot
  be detected by the snapshot. The utility is unsuitable if access to the
  target inventory is uncertain.
- The regression tests use invented inventories and a fake delete operation.
  They do not validate how macOS applies file scoping, access controls,
  persistent references or deletion. Verify those behaviours with disposable
  credentials in an isolated macOS environment before any real recovery.
