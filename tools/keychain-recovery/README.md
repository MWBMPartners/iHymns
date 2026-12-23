# Keychain recovery for leftover iHymns test items

Earlier versions of the Apple package's tests left certificates, private keys and
certificate records in the developer's login keychain on macOS. This tool finds
what is left. **It only reads, unless you use `--execute`.**

```bash
cd tools/keychain-recovery
swift run ihymns-keychain-recovery --save-plan ~/Desktop/keychain-plan.json
```

It reports counts: what it would delete, the app's one long-lived identity (never
deleted), items it cannot prove are iHymns leftovers (never deleted), and a count
of everything else. It prints no key, password or secret.

## Deleting

1. Copy your keychain file first. Deleting a private key cannot be undone.
2. Read the saved plan.
3. Within an hour of making it, run:

```bash
swift run ihymns-keychain-recovery --execute --plan ~/Desktop/keychain-plan.json --i-have-a-keychain-backup
```

It looks again, deletes only items that are still proven and were in the plan, one
at a time, and stops at the first unexpected answer. macOS may ask your permission.

## What counts as proof

| Item | Proof needed |
|---|---|
| Private or public key | Tag is exactly `app.ihymns.lanremote.<UUID>`, label equals the tag, P-256 |
| Certificate record | The record service, a `<UUID>` account, and iHymns' exact certificate shape |
| Certificate | Same bytes as such a record, or iHymns' shape AND the public key of such a key |
| Test pairing entry | Service is a `.test.<UUID>` pairing service |

## Limits

- With the certificates already removed, a key's tag and label are the only proof
  of ownership. It is strong (the tag is this app's own namespace plus a random
  UUID) but it is not a cryptographic proof.
- A certificate with the right name and shape but no matching key is left alone.
- macOS may refuse to delete an item another program created; the tool then stops.
- One keychain file per run (`--keychain PATH`; the default is the login keychain).
- Only the decision logic has automated tests. The Keychain reading and deleting
  code has **not** been run against any keychain.
