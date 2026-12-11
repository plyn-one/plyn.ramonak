# Experimental state format (not production backup)

An application state is an explicit mapping of portable logical names to coherent bytes. This
slice does not capture databases or walk a filesystem. It takes already prepared bytes, and
returns exactly those bytes on recovery. Existing Restic service is unchanged.

## Format experiment-1

One independent random 32-byte master key per repository. HKDF-SHA-256 (empty salt, info
`ramonak-state/experiment-1/{pack,state,block-id}`) derives three 32-byte keys. Block and
entry identities are hex HMAC-SHA-256 over uncompressed bytes with block-id key. The fixed
block size is 256 KiB; the final block can be shorter. Identical blocks within the new state
and in its chosen parent manifest share storage.

New blocks concatenate in packs of at most 4 MiB uncompressed. Each pack is zlib compressed.
Each object is AES-256-GCM encrypted with the corresponding pack/state key, random 12-byte
nonce, full 16-byte tag, and AAD `ramonak-state/experiment-1/{pack,state}`. Object bytes are
nonce || tag || ciphertext. Object name is pack- or state- followed by the lowercase
SHA-256 of those exact encrypted bytes. Verify address and authenticate before using contents;
decompression has a 4 MiB limit. No password-derived keys, custom cipher or deterministic
nonce scheme. This experimental format is not independently security reviewed.

A state is an encrypted JSON manifest with format, optional parent ID, entries (logical name,
size, keyed whole-entry digest, ordered block IDs), and blocks (block ID -> pack ID, offset
and length within uncompressed pack). Each manifest contains every referenced block location;
the parent is a provenance hint, not a recovery dependency. Publish packs first and manifest
last. Return its ID only after successful put. An identical state returns the existing ID
without writing. Deleting a logical entry affects only the next manifest. No remote deletion.

The parent manifest is a compact authenticated catalog. For the experiment it is loaded once
per save, not persisted in a local cache; no per-block GET, HEAD or LIST. Deduplication is
limited to the chosen parent's reachable blocks and within the current save. Data that
disappeared from the parent and reappears may be stored again. Restore needs only a known
state ID and master key, and reads each referenced pack once. The receiver verifies object
identity, AEAD authentication, every referenced block, size and whole-entry digest; it returns
nothing on failure. ObjectStore provides only immutable put and get. DirectoryStore is a
private local test adapter using a staged write, fsync and atomic non-overwriting hard link.
Directory-entry durability across abrupt OS/power failure is not established by this adapter.

## Bounds and measurements

64 MiB total logical state, up to 4096 entries and 8192 block references, object maximum
8 MiB + 28 bytes. Portable ASCII logical names are not materialized as filesystem paths.
Input and output are in memory; peak memory is higher than state size. Streaming and safe
filesystem materialization, consistent database capture, cloud adapters and provider
transaction metering are next separate experiments. No mutable head, auto-discovery, GC,
key escrow, recovery-point history, concurrent maintenance, cross-frame sharing or
ransomware protection is implemented. An authenticated parent can still point to missing
packs: save deliberately does not re-download unchanged data; independent verification is
needed. The caller must retain the returned state ID outside the original host and maintain
keys independently. A failed manifest commit may leave unreferenced packs.

Synthetic tests count logical object calls, not actual B2 transactions:
- 3 block references (2 unique) on first save: 0 GET, 2 PUT (one pack and manifest).
- Change one block: 1 GET, 2 PUT (one pack and manifest).
- Identical state: 1 GET, 0 PUT; existing state ID reused.
- 20 distinct 256 KiB blocks: 0 GET, 3 PUT (two packs and manifest); restore 3 GET.
- Reproduce state after deleting parent manifest; detect wrong key, corrupted or missing pack,
  invalid logical names; failure before manifest publication leaves old state restorable.
- Removed entry: 1 GET, 1 PUT (manifest only); both old and new states remain readable.

These are falsifiable operation-count expectations, not measured provider cost or a Restic
performance comparison. No live data or cloud credentials belong in this experiment.

## Reproducible workload

`vendor/bin/phpunit tests/StateWorkloadTest.php` runs thirty synthetic states, including an online SQLite backup, ordered SQL export (not a MariaDB server dump), media and configuration. It checks every restored database independently and prints STATE_WORKLOAD counters, bytes, timings and process peak memory. Alternative fixed-size and rolling-gear chunk layouts use the same parent-only dedup and pack compression in a local accounting model; they are not implemented recovery formats, timings or cloud billing measurements. Both database representations are intentionally included to compare their behavior in a single repeatable stress workload. The production Restic service is unchanged.


## Format experiment-2: streaming files

The same Repository implements saveFiles and restoreFiles. A source is an explicit portable
logical name -> {path, block_size?} descriptor. The source must be a prepared immutable
regular file, not a live database. lstat/fstat checks detect ordinary replacement, growth,
short reads and metadata changes, but cannot prove transactional consistency or detect
all same-size writes within one timestamp tick; capture is the caller's responsibility.
Block size per entry is 16, 64, 256 or 1024 KiB (default 256). Pack limit remains 4 MiB.
The v2 manifest discriminator is ramonak-state/experiment-2 and each entry adds block_size;
all other fields and block IDs remain as in experiment-1. HKDF and AAD deliberately retain
the experiment-1 envelope labels so new and old manifests may share packs. Old readers
reject v2; new readers can recover v1 and v2, including from a v1 parent. The bytes API
keeps v1 and its 64 MiB limit; restore() refuses larger states. File API bounds: 512 MiB
logical bytes, 4096 entries, 24000 block references, same 8 MiB + 28 byte object limit.
The reference limit can bind before the byte limit (especially with 16 KiB blocks).

Saving reads one block at a time and builds at most one 4 MiB raw pack at a time; the
manifest is still held in memory. restoreFiles requires an existing exclusively controlled
private directory on a case-sensitive filesystem. Logical paths are validated; file vs
directory conflicts rejected. A fresh private stage is allocated, verified blocks are
scattered to their logical offsets, each pack read once; final sizes and whole-file HMACs
are verified and files synced. Successful output appears as a fresh restored-* directory
and is returned only after verification; prior outputs are never intentionally overwritten.
Failed stages are removed, abrupt process/power loss can leave a private .pending-* stage.
This does not prove directory-entry crash durability; it is not live activation or
permission/ownership/symlink restoration. Trust the staging root's exclusive control.
Metadata memory grows with reference count; no claim of constant total memory.
No production change or cloud adapter.

The 30-state workload now runs both formats against the same bytes and prints actual v2 counters and timings (16 KiB database blocks, 256 KiB for other entries). StateStreamingTest also writes 80 MiB of synthetic high-entropy files incrementally, modifies one 16 KiB block and restores the complete state, reporting logical object calls and incremental PHP memory peaks. The larger byte fixture is not a live database. These are local tests, not cloud billing or production recovery evidence.


## Stable-region experiment (not a third format)

StateRegionModel is a test-only executable representation. Split each named entry into stable
1 or 4 MiB regions, each using either a full zlib-compressed basis or a basis plus one
cumulative patch. Store basis 16 KiB block hashes in the JSON manifest, compare the current
local bytes with those hashes; a patch is sorted index (2-byte big endian), length (4-byte
big endian), bytes. The patch represents the difference from the basis, not the previous
version. Reversion to basis drops the patch; length changes create a new basis. Choose a
new basis when compressed patch + modeled 28-byte envelope exceeds 25% or 50% of compressed
full region + envelope. An optional stable small-file bundle concatenates non-db entries of
at most 256 KiB (sorted by name, explicit offsets/lengths). It deliberately tests the effect
of packing small files together, including shifts when lengths change. No global
cross-region deduplication. No prior data reads on save; a manifest read and publication last.
Restore reconstructs actual bytes using only the selected manifest and at most two objects
per region, verifies region hashes, and compares all reconstructed bytes in the workload.
The objects are actual compressed bytes plus random 28-byte size overhead, NOT encrypted
or a proposed production format. The experiment uses synthetic data only, with one automatically closed temporary object file per model. The manifest and active recovery bytes are held in memory.

StateWorkloadTest compares the models on the same 30 actual SQLite / ordered SQL / media
states as v2, then on 180 synthetic page-like states (hot and scattered changes, truncation,
regrowth and reversion). The latter uses actual v2 in-memory object storage as control.
Both count object operations, not billed B2 transactions. Region report includes all history
bytes and reachability for the illustrative sample of last 7 states, ages 7/14/21/28 and
30/60/90; not calendar-based retention or deletion. The sample has no equivalent v2
reachability calculation. No production changes, crypto review or performance claim.


## Format experiment-3: bounded regional recovery

Opt-in Repository::saveRegionFiles(files, parent=null, threshold=25) consumes the same
prepared-file descriptors as v2, with optional group (portable logical name). Only files
<=256 KiB may have a group. Files without a group each have stream f:<name>; explicitly
grouped files concatenate in lexical name order in stream g:<group>. No implicit mixing of
data types. Stream boundaries are fixed 4 MiB regions; changes use 16 KiB blocks.
Empty entries are retained. Changing group membership/size can shift following entries.
No global cross-region deduplication. No prior data GET on save; only parent manifest.
Parent v1/v2 is accepted as provenance, but creates fresh v3 bases. V1/v2 readers in this
Repository remain available; old software cannot read v3.

Manifest JSON format ramonak-state/experiment-3, parent, entries (name -> size, keyed
whole-file digest, stream, byte offset), streams (name -> size, ordered regions). Region
fields: size, keyed digest of current bytes, basis (encrypted pack ID), base_hashes
(ordered HMAC-SHA-256 of basis 16 KiB blocks), patch (null or encrypted pack ID).
Basis plaintext is zlib compressed region bytes. Patch plaintext is zlib compressed
sorted index (unsigned big-endian 2 bytes), length (unsigned big-endian 4 bytes), bytes.
Patch describes current bytes relative to the original basis. Bounds checked before
applying it. All data objects use existing authenticated pack envelope and manifest uses
existing state envelope; HMAC/HKDF/AES-GCM labels unchanged. A whole state is verified
with region and whole-file digests. No chain traversal, no metadata index needed.
A region always uses at most two objects, read once each. If equal to parent region,
reuse both; if equal to original basis, drop patch. Otherwise choose cumulative delta
if its compressed bytes plus envelope <= threshold percent of compressed new basis
plus envelope (integer 0..100); length changes or higher cost create fresh basis.
Manifest committed last. Identical state returns previous ID. All history remains intact.

Limits: 512 MiB logical, 4096 entries/streams, 40000 basis block hashes, 8 MiB + 28
byte encrypted object limit. Metadata memory is bounded but grows with entries and
regions. File recovery reuses existing isolated private staging and whole-file checks.
Memory API remains bounded at 64 MiB. No GC, cloud calls, consistent live database
capture, recovery key escrow, or production deployment. Still experimental, not audited.
